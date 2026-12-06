<?php

declare(strict_types=1);

use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Ocdejong\SharedToolGovernance\Activity\Activity;
use Ocdejong\SharedToolGovernance\Approvals\ApprovalDecision;
use Ocdejong\SharedToolGovernance\Approvals\Approvals;
use Ocdejong\SharedToolGovernance\Approvals\ApprovalUndeliverable;
use Ocdejong\SharedToolGovernance\Authorization\Authorizer;
use Ocdejong\SharedToolGovernance\Contracts\ApprovalNotifier;
use Ocdejong\SharedToolGovernance\Contracts\ApproverPolicy;
use Ocdejong\SharedToolGovernance\Contracts\AtMostOnceApprovalChannel;
use Ocdejong\SharedToolGovernance\Contracts\GroupApprovalChannel;
use Ocdejong\SharedToolGovernance\Data\ApprovalMode;
use Ocdejong\SharedToolGovernance\Data\ApprovalRule;
use Ocdejong\SharedToolGovernance\Data\GroupApprovalPrompt;
use Ocdejong\SharedToolGovernance\Data\InvocationContext;
use Ocdejong\SharedToolGovernance\Data\Scope;
use Ocdejong\SharedToolGovernance\Data\VerifiedReply;
use Ocdejong\SharedToolGovernance\Jobs\DeliverApproval;
use Ocdejong\SharedToolGovernance\Jobs\ResumeApproval;
use Ocdejong\SharedToolGovernance\Models\GovernanceApproval;
use Ocdejong\SharedToolGovernance\Models\GovernanceAuditEvent;
use Ocdejong\SharedToolGovernance\Models\GovernanceInvocation;
use Ocdejong\SharedToolGovernance\Models\GovernanceOutboxMessage;
use Ocdejong\SharedToolGovernance\Outbox\ApprovalDelivery;
use Ocdejong\SharedToolGovernance\Outbox\ApprovalWork;
use Ocdejong\SharedToolGovernance\Tests\Approvals\ApprovalHost;

beforeEach(function (): void {
    expect(Artisan::call('migrate'))->toBe(0, Artisan::output());
    $this->beforeApplicationDestroyed(function (): void {
        expect(Artisan::call('db:wipe', ['--force' => true]))->toBe(0, Artisan::output());
    });
    Queue::fake();
    $this->freezeSecond();
});

it('recovers an interrupted delivery claim once without posting again', function (bool $postBeforeInterrupt, bool $acrossFallback = false): void {
    if ($acrossFallback) {
        $originalTimezone = date_default_timezone_get();
        config([
            'app.timezone' => 'Europe/Amsterdam',
            'shared-tool-governance.approval_lifetime_minutes' => 120,
        ]);
        date_default_timezone_set('Europe/Amsterdam');
        $this->beforeApplicationDestroyed(static function () use ($originalTimezone): void {
            date_default_timezone_set($originalTimezone);
        });
        $this->travelTo(Date::parse('2026-10-25T01:57:10+02:00'));
    }

    $host = new ApprovalHost;
    $host->bind();
    $notifier = Mockery::mock(ApprovalNotifier::class.', '.AtMostOnceApprovalChannel::class);
    if ($postBeforeInterrupt) {
        $notifier->shouldReceive('deliver')->once()->andReturnUsing(
            function (Scope $scope, string $deliveryId, string $recipientId, string $message) use ($host): never {
                $host->inbox->deliver($scope, $deliveryId, $recipientId, $message);

                throw new RuntimeException('deadlock detected after provider accepted the card');
            },
        );
    } else {
        $notifier->shouldReceive('deliver')->never();
    }

    app()->instance(ApprovalNotifier::class, $notifier);
    expect(app(Authorizer::class)->authorize($host->call())->status)->toBe('pending_approval');
    if ($acrossFallback) {
        $this->travelTo(Date::parse('2026-10-25T02:00:10+01:00'));
        expect(now()->format('c'))->toBe('2026-10-25T02:00:10+01:00');
    } else {
        $this->travel(3)->minutes();
    }
    if (! $postBeforeInterrupt) {
        Event::listen(TransactionCommitted::class, static function (): never {
            throw new RuntimeException('Worker interrupted.');
        });
    }

    $job = Queue::pushed(DeliverApproval::class)->sole();
    $deliver = static fn () => $job->handle(app(ApprovalDelivery::class));
    try {
        $failure = $postBeforeInterrupt ? 'deadlock detected after provider accepted the card' : 'Worker interrupted.';
        expect($deliver)->toThrow(RuntimeException::class, $failure);
    } finally {
        Event::forget(TransactionCommitted::class);
    }
    expect($host->inbox->cards($host->context->scope, 'alice'))->toHaveCount((int) $postBeforeInterrupt);

    $unknown = [];
    Event::listen(ApprovalUndeliverable::class, static function (ApprovalUndeliverable $event) use (&$unknown): void {
        expect(DB::transactionLevel())->toBe(0)
            ->and(app(Approvals::class)->receipt($event->invocationId))->toBe(['status' => 'approval_undeliverable']);
        $unknown[] = [$event->scope, $event->invocationId, $event->reason];
    });

    Queue::fake();
    $deliver();
    app(ApprovalWork::class)->recover();
    expect($unknown)->toBe([]);
    $this->travel(59)->seconds();
    app(ApprovalWork::class)->recover();
    Queue::assertNothingPushed();
    expect($unknown)->toBe([])
        ->and(app(Approvals::class)->receipt('visit'))->toBe(['status' => 'pending_approval']);

    $this->travel(1)->second();
    app(ApprovalWork::class)->recover();
    app(ApprovalWork::class)->recover();
    $deliver();
    Queue::assertNothingPushed();
    expect($unknown)->toEqual([[$host->context->scope, 'visit', 'delivery_unknown']])
        ->and(GovernanceAuditEvent::query()->where('event', 'approval_undeliverable')->sole()->getAttribute('details'))->toBe(['reason' => 'delivery_unknown'])
        ->and($host->inbox->cards($host->context->scope, 'alice'))->toHaveCount((int) $postBeforeInterrupt)
        ->and($host->executions)->toBe([]);
})->with([
    'committed before send' => [false],
    'sent before rollback' => [true],
    'claim after the clock falls back' => [false, true],
]);

it('recovers the original message when the claim write rolls back', function (): void {
    $host = new ApprovalHost;
    $host->bind();
    $notifier = Mockery::mock(ApprovalNotifier::class.', '.AtMostOnceApprovalChannel::class);
    $notifier->shouldReceive('deliver')->once()->andReturnUsing($host->inbox->deliver(...));
    app()->instance(ApprovalNotifier::class, $notifier);
    app(Authorizer::class)->authorize($host->call());

    $message = GovernanceOutboxMessage::query()->sole();
    $before = $message->getRawOriginal();
    $updated = 'eloquent.updated: '.GovernanceOutboxMessage::class;
    Event::listen($updated, static function (): never {
        throw new RuntimeException('deadlock detected before the claim committed');
    });

    try {
        expect(ApprovalHost::deliverCards(...))->toThrow(RuntimeException::class, 'deadlock detected before the claim committed');
    } finally {
        Event::forget($updated);
    }
    expect($message->refresh()->getRawOriginal())->toBe($before)
        ->and($host->inbox->cards($host->context->scope, 'alice'))->toBe([]);

    Queue::fake();
    app(ApprovalWork::class)->recover();
    ApprovalHost::deliverCards();
    $cards = $host->inbox->cards($host->context->scope, 'alice');
    expect($cards)->toHaveCount(1)
        ->and($cards[0]->approvalId)->toBe($before['delivery_id'])
        ->and($host->decideFromInbox('alice'))->toBeTrue();
});

it('fences delivery when authority changes after the claim commits', function (string $change, string $status): void {
    $host = new ApprovalHost;
    $host->bind();
    $notifier = Mockery::mock(ApprovalNotifier::class.', '.AtMostOnceApprovalChannel::class);
    $notifier->shouldReceive('deliver')->never();
    app()->instance(ApprovalNotifier::class, $notifier);
    app(Authorizer::class)->authorize($host->call());

    Event::listen(TransactionCommitted::class, function () use ($change, $host): void {
        Event::forget(TransactionCommitted::class);
        expect(GovernanceOutboxMessage::query()->sole()->getAttribute('payload'))->toBeNull();

        match ($change) {
            'expiry' => $this->travel(15)->minutes(),
            'revoke' => expect(app(Activity::class)->revoke('visit'))->toBeTrue(),
            'policy' => $host->deny = true,
            'approver' => $host->members = ['requester', 'bob'],
            'audience' => $host->context = new InvocationContext($host->context->scope, 'requester', 'runtime', ['requester', 'bob']),
            default => throw new LogicException('Unknown authority change.'),
        };
    });
    ApprovalHost::deliverCards();
    expect(app(Approvals::class)->receipt('visit'))->toBe(['status' => $status]);
})->with([
    'deadline elapsed' => ['expiry', 'expired'],
    'explicit revocation' => ['revoke', 'revoked'],
    'rule no longer delegates' => ['policy', 'revoked'],
    'approver removed' => ['approver', 'revoked'],
    'request audience changed' => ['audience', 'revoked'],
]);

it('checks group disclosure on both locks and uses the exact provider card for replies', function (bool $disclosed): void {
    $host = new ApprovalHost;
    $host->allHouseholdOwned = true;
    $host->bind();
    $policy = Mockery::mock(ApproverPolicy::class);
    $policy->shouldReceive('approvalRuleFor')->andReturn(new ApprovalRule(ApprovalMode::ANY, ['alice', 'bob']));
    app()->instance(ApproverPolicy::class, $policy);
    $prompt = new GroupApprovalPrompt('group-chat', 'Group-safe preview');
    $channel = Mockery::mock(GroupApprovalChannel::class.', '.AtMostOnceApprovalChannel::class);
    $channel->shouldReceive('promptFor')->once()->andReturn($prompt);
    $channel->shouldReceive('allowsDisclosure')->twice()
        ->with(Mockery::isEqual($host->context->scope), Mockery::isEqual($prompt))->andReturn(true, $disclosed);
    app()->instance(GroupApprovalChannel::class, $channel);
    app(Authorizer::class)->authorize($host->call());

    $message = GovernanceOutboxMessage::query()->sole();
    $deliveryId = $message->getAttribute('delivery_id');
    $cardId = 'provider-card-17';
    $reply = new VerifiedReply($host->context->scope, 'alice', $cardId, 'reply-1', 'group-chat');
    $approvals = app(Approvals::class);

    if ($disclosed) {
        $channel->shouldReceive('deliver')->once()->with(Mockery::isEqual($host->context->scope), $deliveryId, Mockery::isEqual($prompt))
            ->andReturnUsing(function () use ($approvals, $deliveryId, $reply, $cardId): string {
                expect(DB::transactionLevel())->toBe(1)
                    ->and($approvals->respond($deliveryId, ApprovalDecision::APPROVE, $reply)->status)->toBe('refused');

                return $cardId;
            });
    } else {
        $channel->shouldReceive('deliver')->never();
    }

    ApprovalHost::deliverCards();
    ApprovalHost::deliverCards();
    if (! $disclosed) {
        expect($approvals->receipt('visit'))->toBe(['status' => 'revoked']);

        return;
    }

    expect($message->refresh()->getAttribute('card_id'))->toBe($cardId)
        ->and($approvals->decide($deliveryId, ApprovalDecision::APPROVE, $reply))->toBeTrue()
        ->and($approvals->decide($deliveryId, ApprovalDecision::APPROVE, $reply))->toBeTrue();
    Queue::assertPushed(ResumeApproval::class, 1);
    expect(GovernanceAuditEvent::query()->where('event', 'approval_decided')->count())->toBe(1);
    ApprovalHost::runResumeJobs();
    ApprovalHost::runResumeJobs();
    expect($host->executions)->toHaveCount(1);
})->with(['disclosure remains allowed' => [true], 'disclosure refused on second lock' => [false]]);

it('refuses to start an opted-in claim inside an existing transaction', function (): void {
    $host = new ApprovalHost;
    $host->bind();
    $notifier = Mockery::mock(ApprovalNotifier::class.', '.AtMostOnceApprovalChannel::class);
    $notifier->shouldReceive('deliver')->never();
    app()->instance(ApprovalNotifier::class, $notifier);
    app(Authorizer::class)->authorize($host->call());
    $host->deny = true;

    expect(fn () => DB::transaction(ApprovalHost::deliverCards(...)))
        ->toThrow(DomainException::class, 'An at-most-once approval delivery must start outside a transaction.');
    expect($host->checksAfterApproval)->toBe(0)
        ->and(GovernanceOutboxMessage::query()->sole()->getAttribute('payload'))->not->toBeNull()
        ->and(app(Approvals::class)->receipt('visit'))->toBe(['status' => 'pending_approval']);
});

it('distinguishes claims from pending legacy cards and terminal payload cleanup', function (): void {
    $host = new ApprovalHost;
    $host->bind();
    $notifier = Mockery::mock(ApprovalNotifier::class.', '.AtMostOnceApprovalChannel::class);
    $notifier->shouldReceive('deliver')->twice()->andReturnUsing($host->inbox->deliver(...));
    app()->instance(ApprovalNotifier::class, $notifier);
    Event::fake([ApprovalUndeliverable::class]);

    $authorizer = app(Authorizer::class);
    $authorizer->authorize($host->call('delivered'));
    ApprovalHost::deliverCards();

    $authorizer->authorize($host->call('revoked'));
    expect(app(Activity::class)->revoke('revoked'))->toBeTrue();

    $authorizer->authorize($host->call('combined', two: true));
    $combined = GovernanceInvocation::query()->where('invocation_id', 'combined')->sole();
    GovernanceApproval::query()->where('invocation_row_id', $combined->getKey())->update(['approver_id' => 'alice']);
    $authorizer->authorize($host->call('legacy-single'));
    GovernanceInvocation::query()->whereIn('invocation_id', ['combined', 'legacy-single'])->update(['approval_expires_at' => null]);
    GovernanceApproval::query()->update(['approval_mode' => null]);

    Queue::fake();
    $this->travel(2)->minutes();
    app(ApprovalWork::class)->recover();
    ApprovalHost::deliverCards();

    $approvals = app(Approvals::class);
    expect($host->inbox->cards($host->context->scope, 'alice'))->toHaveCount(2)
        ->and($approvals->receipt('combined'))->toBe(['status' => 'pending_approval'])
        ->and($approvals->receipt('legacy-single'))->toBe(['status' => 'pending_approval'])
        ->and($approvals->receipt('revoked'))->toBe(['status' => 'revoked'])
        ->and($approvals->receipt('delivered'))->toBe(['status' => 'pending_approval']);
    Event::assertNotDispatched(ApprovalUndeliverable::class);
});

it('ends the whole invocation when another card was already delivered', function (): void {
    $host = new ApprovalHost;
    $host->bind();
    $notifier = Mockery::mock(ApprovalNotifier::class.', '.AtMostOnceApprovalChannel::class);
    $notifier->shouldReceive('deliver')->once()->withArgs(
        static fn (Scope $scope, string $deliveryId, string $recipientId): bool => $recipientId === 'alice',
    )->andReturnUsing($host->inbox->deliver(...));
    $notifier->shouldReceive('deliver')->once()->withArgs(
        static fn (Scope $scope, string $deliveryId, string $recipientId): bool => $recipientId === 'bob',
    )->andThrow(new RuntimeException('Provider confirmation lost.'));
    app()->instance(ApprovalNotifier::class, $notifier);
    Event::fake([ApprovalUndeliverable::class]);

    app(Authorizer::class)->authorize($host->call(two: true));
    expect(ApprovalHost::deliverCards(...))->toThrow(RuntimeException::class, 'Provider confirmation lost.')
        ->and($host->inbox->cards($host->context->scope, 'alice'))->toHaveCount(1);

    $this->travel(1)->minute();
    app(ApprovalWork::class)->recover();
    ApprovalHost::deliverCards();
    expect($host->decideFromInbox('alice'))->toBeFalse()
        ->and(app(Approvals::class)->receipt('visit'))->toBe(['status' => 'approval_undeliverable']);
    Event::assertDispatchedTimes(ApprovalUndeliverable::class, 1);
    Queue::assertNotPushed(ResumeApproval::class);
});

it('waits for a held PostgreSQL send and rechecks the claim under the lock', function (): void {
    if (DB::connection()->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Requires the dedicated PostgreSQL test database.');
    }

    $host = new ApprovalHost;
    $host->bind();
    $notifier = Mockery::mock(ApprovalNotifier::class.', '.AtMostOnceApprovalChannel::class);
    app()->instance(ApprovalNotifier::class, $notifier);
    app(Authorizer::class)->authorize($host->call());
    DB::purge();

    $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    if ($sockets === false) {
        throw new RuntimeException('Could not open a socket pair.');
    }

    [$sender, $recovery] = $sockets;
    $pid = pcntl_fork();
    if ($pid === -1) {
        throw new RuntimeException('Could not start the recovery process.');
    }

    if ($pid === 0) {
        fclose($sender);
        stream_set_timeout($recovery, 10);
        try {
            if (fread($recovery, 1) !== 'R') {
                throw new RuntimeException('The sender never reached the provider.');
            }
            $this->travel(1)->minute();
            DB::statement("set lock_timeout = '10s'");
            fwrite($recovery, (string) DB::scalar('select pg_backend_pid()').PHP_EOL);
            app(ApprovalWork::class)->recover();
            fwrite($recovery, app(Approvals::class)->receipt('visit')['status'] ?? 'missing');
            exit(0);
        } catch (Throwable $error) {
            fwrite($recovery, $error->getMessage());
            exit(1);
        }
    }

    fclose($recovery);
    stream_set_timeout($sender, 10);
    $notifier->shouldReceive('deliver')->once()->andReturnUsing(
        static function (Scope $scope, string $deliveryId, string $recipientId, string $payload) use ($host, $sender): string {
            expect(fwrite($sender, 'R'))->toBe(1);
            $backend = (int) fgets($sender);
            expect($backend)->toBeGreaterThan(0);

            $deadline = microtime(true) + 5;
            do {
                $blocked = DB::scalar('select pg_backend_pid() = any(pg_blocking_pids(?))', [$backend]);
                if ($blocked) {
                    return $host->inbox->deliver($scope, $deliveryId, $recipientId, $payload);
                }
                usleep(10_000);
            } while (microtime(true) < $deadline);

            throw new RuntimeException('Recovery did not wait for the sender to release its invocation lock.');
        },
    );

    try {
        ApprovalHost::deliverCards();
        $receipt = stream_get_contents($sender);
    } finally {
        fclose($sender);
        pcntl_waitpid($pid, $status);
    }

    expect(pcntl_wifexited($status))->toBeTrue()
        ->and(pcntl_wexitstatus($status))->toBe(0)
        ->and($receipt)->toBe('pending_approval')
        ->and(GovernanceAuditEvent::query()->where('event', 'approval_undeliverable')->exists())->toBeFalse()
        ->and($host->decideFromInbox('alice'))->toBeTrue();
});
