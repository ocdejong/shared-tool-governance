<?php

declare(strict_types=1);

use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Ocdejong\SharedToolGovernance\Approvals\Approvals;
use Ocdejong\SharedToolGovernance\Authorization\Authorizer;
use Ocdejong\SharedToolGovernance\Contracts\ApprovalDeadline;
use Ocdejong\SharedToolGovernance\Contracts\ApprovalNotifier;
use Ocdejong\SharedToolGovernance\Data\Scope;
use Ocdejong\SharedToolGovernance\Outbox\ApprovalWork;
use Ocdejong\SharedToolGovernance\Tests\Approvals\ApprovalHost;

use function Orchestra\Testbench\default_migration_path;

const APPROVAL_CRASH_RETRY_AFTER = 90;

beforeEach(function (): void {
    $this->beforeApplicationDestroyed(static function (): void {
        expect(Artisan::call('db:wipe', ['--force' => true]))->toBe(0, Artisan::output());
    });
    expect(Artisan::call('migrate', [
        '--realpath' => true,
        '--path' => [default_migration_path(), dirname(__DIR__, 2).'/database/migrations'],
    ]))->toBe(0, Artisan::output());

    config([
        'cache.default' => 'database',
        'cache.stores.database.connection' => 'testing',
        'cache.stores.database.table' => 'cache',
        'queue.default' => 'database',
        'queue.connections.database' => [
            'driver' => 'database',
            'connection' => 'testing',
            'table' => 'jobs',
            'queue' => 'default',
            'retry_after' => APPROVAL_CRASH_RETRY_AFTER,
        ],
    ]);
    Event::fake([JobFailed::class]);
    $this->freezeSecond();
});

function pickUpApprovalCrashJob(): void
{
    Cache::forgetDriver('database');
    /** @var Worker $worker */
    $worker = app('queue.worker');
    $worker->setCache(Cache::store('database'))
        ->runNextJob('database', 'default', new WorkerOptions(sleep: 0));
}

function reserveApprovalCrashJob(): Job
{
    $job = Queue::connection('database')->pop();
    expect($job)->not->toBeNull();
    assert($job !== null);

    return $job;
}

function leaveApprovalCrashMarker(Job $job): void
{
    Cache::store('database')->put('job-processing:'.$job->uuid(), true, now()->addDay());
}

function queueApprovedCrashTestCall(): ApprovalHost
{
    $host = new ApprovalHost;
    $host->bind();
    expect(app(Authorizer::class)->authorize($host->call())->status)->toBe('pending_approval');
    pickUpApprovalCrashJob();
    expect($host->decideFromInbox('alice'))->toBeTrue();

    return $host;
}

it('fails a two-day delivery on redelivery after four notifier exceptions and a crash', function (): void {
    $host = new ApprovalHost;
    $host->bind();
    app()->instance(ApprovalDeadline::class, new class implements ApprovalDeadline
    {
        public function for(Scope $scope, string $invocationId): DateTimeInterface
        {
            return now()->addDays(2);
        }
    });
    $notifications = 0;
    $notifier = Mockery::mock(ApprovalNotifier::class);
    $notifier->shouldReceive('deliver')->andReturnUsing(function (Scope $scope, string $deliveryId, string $recipientId, string $message) use ($host, &$notifications): string {
        if (++$notifications <= 4) {
            throw new RuntimeException('Notifier unavailable');
        }

        return $host->inbox->deliver($scope, $deliveryId, $recipientId, $message);
    });
    app()->instance(ApprovalNotifier::class, $notifier);

    expect(app(Authorizer::class)->authorize($host->call())->status)->toBe('pending_approval');
    $deadline = now()->addDays(2);
    foreach ([10, 30, 60, 120] as $delay) {
        pickUpApprovalCrashJob();
        $this->travel($delay)->seconds();
    }
    Event::assertNotDispatched(JobFailed::class);
    expect($notifications)->toBe(4);

    $job = reserveApprovalCrashJob();
    leaveApprovalCrashMarker($job);
    $this->travel(APPROVAL_CRASH_RETRY_AFTER + 1)->seconds();
    pickUpApprovalCrashJob();

    expect($notifications)->toBe(4)
        ->and($host->inbox->cards($host->context->scope, 'alice'))->toBe([])
        ->and($job->payload())->toMatchArray([
            'countCrashesAsExceptions' => true,
            'retryUntil' => $deadline->getTimestamp(),
            'backoff' => '10,30,60,120',
            'maxExceptions' => 5,
            'timeout' => 60,
        ])
        ->and(now()->lessThan($deadline))->toBeTrue();
    Event::assertDispatched(JobFailed::class, fn (JobFailed $failure): bool => $failure->job->uuid() === $job->uuid()
        && $failure->exception instanceof MaxAttemptsExceededException);

    app(ApprovalWork::class)->recover();
    pickUpApprovalCrashJob();
    expect($notifications)->toBe(5)
        ->and($host->inbox->cards($host->context->scope, 'alice'))->toHaveCount(1)
        ->and($host->executions)->toBe([]);
    Event::assertDispatchedOnce(JobFailed::class);
});

it('executes a redelivered resume when its crash is the fourth exception', function (): void {
    $host = queueApprovedCrashTestCall();
    $job = reserveApprovalCrashJob();
    leaveApprovalCrashMarker($job);
    Cache::store('database')->put('job-exceptions:'.$job->uuid(), 3, now()->addDay());

    $this->travel(APPROVAL_CRASH_RETRY_AFTER + 1)->seconds();
    pickUpApprovalCrashJob();

    expect($host->executions)->toHaveCount(1)
        ->and(Cache::store('database')->get('job-exceptions:'.$job->uuid()))->toBe(4);
    Event::assertNotDispatched(JobFailed::class);
});

it('fails a redelivered resume before executing when its crash is the fifth exception', function (): void {
    $host = queueApprovedCrashTestCall();
    $job = reserveApprovalCrashJob();
    leaveApprovalCrashMarker($job);
    Cache::store('database')->put('job-exceptions:'.$job->uuid(), 4, now()->addDay());

    $this->travel(APPROVAL_CRASH_RETRY_AFTER + 1)->seconds();
    pickUpApprovalCrashJob();

    expect($host->executions)->toBe([])
        ->and($job->payload())->toMatchArray(['countCrashesAsExceptions' => true]);
    Event::assertDispatched(JobFailed::class, fn (JobFailed $failure): bool => $failure->job->uuid() === $job->uuid()
        && $failure->exception instanceof MaxAttemptsExceededException);

    app(ApprovalWork::class)->recover();
    pickUpApprovalCrashJob();
    expect($host->executions)->toHaveCount(1)
        ->and(app(Approvals::class)->receipt('visit'))->toBe(['status' => 'granted', 'outcome' => 'success']);
    Event::assertDispatchedOnce(JobFailed::class);
});

it('executes a legacy resume payload without crash counting despite a leftover marker', function (): void {
    $host = queueApprovedCrashTestCall();
    $original = reserveApprovalCrashJob();
    $legacy = $original->payload();
    unset($legacy['countCrashesAsExceptions']);
    $original->delete();
    Queue::connection('database')->pushRaw(json_encode($legacy, JSON_THROW_ON_ERROR));

    $job = reserveApprovalCrashJob();
    leaveApprovalCrashMarker($job);
    Cache::store('database')->put('job-exceptions:'.$job->uuid(), 4, now()->addDay());
    $this->travel(APPROVAL_CRASH_RETRY_AFTER + 1)->seconds();
    pickUpApprovalCrashJob();

    expect($host->executions)->toHaveCount(1);
    Event::assertNotDispatched(JobFailed::class);
});
