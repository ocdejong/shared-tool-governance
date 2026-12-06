<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Ocdejong\SharedToolGovernance\Approvals\Approvals;
use Ocdejong\SharedToolGovernance\Authorization\Authorizer;
use Ocdejong\SharedToolGovernance\Contracts\ApprovalNotifier;
use Ocdejong\SharedToolGovernance\Models\GovernanceInvocation;
use Ocdejong\SharedToolGovernance\Outbox\ApprovalWork;
use Ocdejong\SharedToolGovernance\Tests\Approvals\ApprovalHost;

use function Orchestra\Testbench\default_migration_path;

beforeEach(function (): void {
    $this->beforeApplicationDestroyed(function (): void {
        expect(Artisan::call('db:wipe', ['--force' => true]))->toBe(0, Artisan::output());
    });
    expect(Artisan::call('migrate', [
        '--realpath' => true,
        '--path' => [default_migration_path(), dirname(__DIR__, 2).'/database/migrations'],
    ]))->toBe(0, Artisan::output());
    config([
        'cache.default' => 'array',
        'queue.default' => 'database',
        'queue.connections.database' => [
            'driver' => 'database',
            'connection' => 'testing',
            'table' => 'jobs',
            'queue' => 'default',
            'retry_after' => 90,
        ],
        'queue.failed' => [
            'driver' => 'database-uuids',
            'database' => 'testing',
            'table' => 'failed_jobs',
        ],
    ]);
    $this->freezeSecond();
});

function runApprovalWorker(): void
{
    expect(Artisan::call('queue:work', ['--once' => true, '--sleep' => 0, '--tries' => 1]))
        ->toBe(0, Artisan::output());
}

it('retries a transient approval delivery failure before the approval deadline', function (): void {
    $host = new ApprovalHost;
    $host->bind();
    $notifier = Mockery::mock(ApprovalNotifier::class);
    $notifier->shouldReceive('deliver')->once()->ordered()->andThrow(new RuntimeException('Provider unavailable'));
    $notifier->shouldReceive('deliver')->once()->ordered()->andReturnUsing($host->inbox->deliver(...));
    app()->instance(ApprovalNotifier::class, $notifier);

    expect(app(Authorizer::class)->authorize($host->call())->status)->toBe('pending_approval');
    $job = json_decode(DB::table('jobs')->sole()->payload, true, flags: JSON_THROW_ON_ERROR);
    expect($job)->toMatchArray([
        'retryUntil' => now()->addMinutes(15)->getTimestamp(),
        'timeout' => 60,
    ]);

    runApprovalWorker();
    expect($host->inbox->cards($host->context->scope, 'alice'))->toBe([])
        ->and(DB::table('failed_jobs')->count())->toBe(0);

    $this->travel(10)->seconds();
    runApprovalWorker();
    expect($host->inbox->cards($host->context->scope, 'alice'))->toHaveCount(1)
        ->and($host->decideFromInbox('alice'))->toBeTrue();
});

it('stops retrying a notifier after five exceptions', function (): void {
    $host = new ApprovalHost;
    $host->bind();
    $notifier = Mockery::mock(ApprovalNotifier::class);
    $notifier->shouldReceive('deliver')->times(5)->andThrow(new RuntimeException('Provider unavailable'));
    app()->instance(ApprovalNotifier::class, $notifier);

    expect(app(Authorizer::class)->authorize($host->call())->status)->toBe('pending_approval');
    runApprovalWorker();
    foreach ([10, 30, 60, 120] as $delay) {
        expect(DB::table('failed_jobs')->count())->toBe(0)
            ->and(DB::table('jobs')->value('available_at'))->toEqual(now()->getTimestamp() + $delay);
        $this->travel($delay)->seconds();
        runApprovalWorker();
    }

    expect(DB::table('failed_jobs')->count())->toBe(1)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and($host->inbox->cards($host->context->scope, 'alice'))->toBe([]);
});

it('skips the notifier when a retry lands after the approval deadline', function (): void {
    config(['shared-tool-governance.approval_lifetime_minutes' => 1]);
    $host = new ApprovalHost;
    $host->bind();
    $notifier = Mockery::mock(ApprovalNotifier::class);
    $notifier->shouldReceive('deliver')->once()->andThrow(new RuntimeException('Provider unavailable'));
    app()->instance(ApprovalNotifier::class, $notifier);

    expect(app(Authorizer::class)->authorize($host->call())->status)->toBe('pending_approval');
    runApprovalWorker();
    $this->travel(1)->minute();
    runApprovalWorker();

    expect($host->inbox->cards($host->context->scope, 'alice'))->toBe([])
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('redelivers an abandoned resume and executes the frozen call only once', function (): void {
    $host = new ApprovalHost;
    $host->bind();
    expect(app(Authorizer::class)->authorize($host->call())->status)->toBe('pending_approval');
    runApprovalWorker();
    expect($host->decideFromInbox('alice'))->toBeTrue();

    $queue = Queue::connection('database');
    $reserved = $queue->pop();
    expect($reserved)->not->toBeNull();
    assert($reserved !== null);
    expect($reserved->attempts())->toBe(1)
        ->and($reserved->payload())->toMatchArray([
            'retryUntil' => now()->addMinutes(15)->getTimestamp(),
            'backoff' => '10,30,60,120',
            'maxExceptions' => 5,
            'timeout' => 60,
        ]);
    $this->travel(89)->seconds();
    runApprovalWorker();
    expect($host->executions)->toBe([]);

    $this->travel(1)->second();
    runApprovalWorker();
    expect($host->executions)->toHaveCount(1)
        ->and($host->executions[0]->arguments)->toBe($host->call()->arguments + ['timezone' => 'Europe/Amsterdam'])
        ->and(app(Approvals::class)->receipt('visit'))->toBe(['status' => 'granted', 'outcome' => 'success']);

    $queue->pushRaw($reserved->getRawBody());
    runApprovalWorker();
    $legacy = array_replace($reserved->payload(), [
        'retryUntil' => null,
        'backoff' => null,
        'maxExceptions' => null,
        'timeout' => null,
    ]);
    unset($legacy['countCrashesAsExceptions']);
    $queue->pushRaw(json_encode($legacy, JSON_THROW_ON_ERROR));
    runApprovalWorker();
    expect($host->executions)->toHaveCount(1)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('records expiry when the worker receives an overdue approval from recovery', function (): void {
    $host = new ApprovalHost;
    $host->bind();
    expect(app(Authorizer::class)->authorize($host->call())->status)->toBe('pending_approval');
    runApprovalWorker();

    $this->travel(1)->hour();
    app(ApprovalWork::class)->recover();
    $job = json_decode(DB::table('jobs')->sole()->payload, true, flags: JSON_THROW_ON_ERROR);
    expect($job['retryUntil'])->toBe(now()->addMinutes(10)->getTimestamp());

    runApprovalWorker();
    expect(GovernanceInvocation::query()->sole()->getAttribute('status'))->toBe('expired')
        ->and($host->executions)->toBe([])
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(DB::table('jobs')->count())->toBe(0);
});
