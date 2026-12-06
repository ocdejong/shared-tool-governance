<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Ocdejong\SharedToolGovernance\Approvals\ApprovalDecision;
use Ocdejong\SharedToolGovernance\Approvals\Approvals;
use Ocdejong\SharedToolGovernance\Approvals\ApprovalSetupError;
use Ocdejong\SharedToolGovernance\Authorization\Authorizer;
use Ocdejong\SharedToolGovernance\Authorization\CallPolicy;
use Ocdejong\SharedToolGovernance\Contracts\ApprovalDeadline;
use Ocdejong\SharedToolGovernance\Data\Invocation;
use Ocdejong\SharedToolGovernance\Data\Scope;
use Ocdejong\SharedToolGovernance\Data\VerifiedReply;
use Ocdejong\SharedToolGovernance\Jobs\ResumeApproval;
use Ocdejong\SharedToolGovernance\Models\GovernanceApproval;
use Ocdejong\SharedToolGovernance\Models\GovernanceAuditEvent;
use Ocdejong\SharedToolGovernance\Models\GovernanceGrant;
use Ocdejong\SharedToolGovernance\Models\GovernanceInvocation;
use Ocdejong\SharedToolGovernance\Models\GovernanceOutboxMessage;
use Ocdejong\SharedToolGovernance\Outbox\ApprovalWork;
use Ocdejong\SharedToolGovernance\Tests\Approvals\ApprovalHost;
use Ocdejong\SharedToolGovernance\Tests\Authorization\Fixture;

final class HostApprovalDeadline implements ApprovalDeadline
{
    /** @var list<array{Scope, string}> */
    public array $requests = [];

    public function __construct(public ?DateTimeInterface $deadline) {}

    public function for(Scope $scope, string $invocationId): ?DateTimeInterface
    {
        $this->requests[] = [$scope, $invocationId];

        return $this->deadline;
    }
}

beforeEach(function (): void {
    expect(Artisan::call('migrate'))->toBe(0, Artisan::output());
    $this->beforeApplicationDestroyed(static function (): void {
        expect(Artisan::call('db:wipe', ['--force' => true]))->toBe(0, Artisan::output());
    });
    Queue::fake();
    $this->travelTo(now()->startOfSecond());
});

it('keeps a two-day deadline through card delivery, replay and worker recovery', function (): void {
    $host = new ApprovalHost;
    $host->bind();
    $issuedAt = now()->toImmutable();
    $deadline = $issuedAt->utc()->addHours(48)->setTimezone('Asia/Kathmandu');
    $resolver = new HostApprovalDeadline(DateTimeImmutable::createFromInterface($deadline));
    app()->instance(ApprovalDeadline::class, $resolver);

    $call = $host->call();
    $authorizer = app(Authorizer::class);
    expect($authorizer->authorize($call)->status)->toBe('pending_approval')
        ->and($resolver->requests)->toBe([[$call->context->scope, $call->id]]);

    $row = GovernanceInvocation::query()->sole();
    expect($row->getAttribute('approval_expires_at')->getTimestamp())->toBe($deadline->getTimestamp())
        ->and(GovernanceApproval::query()->sole()->getAttribute('expires_at')->getTimestamp())->toBe($deadline->getTimestamp());

    $this->travelTo($issuedAt->addMinutes(16));
    $resolver->deadline = $issuedAt->addMinute();
    expect($authorizer->authorize($call)->status)->toBe('pending_approval');
    app(ApprovalWork::class)->recover();
    Queue::assertNotPushed(ResumeApproval::class);
    ApprovalHost::deliverCards();
    $card = $host->inbox->cards($call->context->scope, 'alice')[0];
    $expiresLine = explode("\n", $card->message)[4];
    expect($expiresLine)->toStartWith('Expires: ')
        ->and((new DateTimeImmutable(substr($expiresLine, strlen('Expires: '))))->getTimestamp())->toBe($deadline->getTimestamp());

    expect($host->decideFromInbox('alice'))->toBeTrue();
    Queue::fake();
    $worker = new ApprovalHost($host->inbox);
    $worker->workerOnly = true;
    $worker->bind();
    app(ApprovalWork::class)->recover();
    Queue::assertPushed(ResumeApproval::class, 1);
    ApprovalHost::runResumeJobs();
    ApprovalHost::runResumeJobs();

    expect($worker->executions)->toHaveCount(1)
        ->and($host->executions)->toBe([])
        ->and($row->refresh()->getAttribute('approval_expires_at')->getTimestamp())->toBe($deadline->getTimestamp())
        ->and($resolver->requests)->toBe([[$call->context->scope, $call->id]]);
});

it('refuses late replies and records expiry through the worker', function (bool $approved): void {
    $host = new ApprovalHost;
    $host->bind();
    $deadline = now()->toImmutable()->utc()->addHours(48);
    app()->instance(ApprovalDeadline::class, new HostApprovalDeadline($deadline));

    $call = $host->call();
    expect(app(Authorizer::class)->authorize($call)->status)->toBe('pending_approval');
    ApprovalHost::deliverCards();
    $card = $host->inbox->cards($call->context->scope, 'alice')[0];
    if ($approved) {
        $this->travelTo($deadline->subSecond());
        expect($host->decideFromInbox('alice'))->toBeTrue();
    }

    $this->travelTo($deadline);
    $reply = new VerifiedReply($call->context->scope, 'alice', $card->cardId, 'late-reply');
    $approvals = app(Approvals::class);
    expect($approvals->respond($card->approvalId, ApprovalDecision::APPROVE, $reply)->accepted)->toBeFalse()
        ->and($approvals->receipt($call->id))->toBe(['status' => 'expired']);

    if (! $approved) {
        app(ApprovalWork::class)->recover();
    }
    Queue::assertPushed(ResumeApproval::class, 1);
    ApprovalHost::runResumeJobs();
    expect(GovernanceInvocation::query()->sole()->getAttribute('status'))->toBe('expired')
        ->and($host->executions)->toBe([]);
})->with([
    'recover an unanswered card' => false,
    'resume a previously approved call' => true,
]);

it('uses the default for an unbound or null deadline and ignores a tool deadline argument', function (bool $bound): void {
    $host = new ApprovalHost;
    $host->bind();
    $resolver = new HostApprovalDeadline(null);
    if ($bound) {
        app()->instance(ApprovalDeadline::class, $resolver);
    }

    $call = $host->call();
    $proposal = new Invocation(
        $call->id, $call->toolName, $call->toolVersion, $call->arguments + ['deadline' => now()->addDays(2)->toIso8601String()],
        $call->reason, $call->context, $call->executorId,
    );

    expect(app(Authorizer::class)->authorize($proposal)->status)->toBe('pending_approval')
        ->and(GovernanceInvocation::query()->sole()->getAttribute('approval_expires_at')->getTimestamp())
        ->toBe(now()->addMinutes(15)->getTimestamp())
        ->and($resolver->requests)->toBe($bound ? [[$call->context->scope, $call->id]] : []);
})->with(['unbound' => false, 'returns null' => true]);

it('rejects a deadline outside the allowed window before writing approval work', function (int $offsetSeconds, int $maxMinutes): void {
    $host = new ApprovalHost;
    $host->bind();
    config(['shared-tool-governance.approval_deadline_max_minutes' => $maxMinutes]);
    $resolver = new HostApprovalDeadline(now()->addSeconds($offsetSeconds));
    app()->instance(ApprovalDeadline::class, $resolver);

    $call = $host->call();
    expect(fn () => app(Authorizer::class)->authorize($call))->toThrow(
        fn (ApprovalSetupError $error) => expect($error->invocationId)->toBe($call->id),
    );
    expect(GovernanceInvocation::query()->count())->toBe(0)
        ->and(GovernanceApproval::query()->count())->toBe(0)
        ->and(GovernanceOutboxMessage::query()->count())->toBe(0)
        ->and(GovernanceAuditEvent::query()->count())->toBe(0)
        ->and(GovernanceGrant::query()->count())->toBe(0);
    Queue::assertNothingPushed();
})->with([
    'before issue time' => [-1, 2880],
    'at issue time' => [0, 2880],
    'after two days' => [172801, 2880],
    'above a lower configured cap' => [601, 10],
    'after two days with a higher configured cap' => [172801, 3000],
]);

it('skips the resolver for grants and denials', function (): void {
    $fixture = new Fixture;
    $resolver = new HostApprovalDeadline(now()->subDay());
    app()->instance(ApprovalDeadline::class, $resolver);

    expect($fixture->authorizer->authorize($fixture->call())->status)->toBe('granted');
    app()->forgetInstance(CallPolicy::class);
    $host = new ApprovalHost;
    $host->deny = true;
    $host->bind();
    expect(app(Authorizer::class)->authorize($host->call())->status)->toBe('denied')
        ->and($resolver->requests)->toBe([])
        ->and(GovernanceInvocation::query()->whereNotNull('approval_expires_at')->count())->toBe(0);
});

it('rejects a deadline that would round-trip to a different instant on SQLite', function (): void {
    $originalZone = date_default_timezone_get();
    date_default_timezone_set('Europe/Amsterdam');
    $this->beforeApplicationDestroyed(static function () use ($originalZone): void {
        date_default_timezone_set($originalZone);
    });
    $this->travelTo(new DateTimeImmutable('2026-10-24T12:00:00+02:00'));

    $host = new ApprovalHost;
    $host->bind();
    $deadline = new DateTimeImmutable('2026-10-25T02:30:00+02:00');
    app()->instance(ApprovalDeadline::class, new HostApprovalDeadline($deadline));

    $authorize = fn () => app(Authorizer::class)->authorize($host->call());
    if (DB::connection()->getDriverName() === 'sqlite') {
        expect($authorize)->toThrow(ApprovalSetupError::class)
            ->and(GovernanceInvocation::query()->count())->toBe(0);
        Queue::assertNothingPushed();

        return;
    }

    expect($authorize()->status)->toBe('pending_approval')
        ->and(GovernanceInvocation::query()->sole()->getAttribute('approval_expires_at')->getTimestamp())
        ->toBe($deadline->getTimestamp());
});
