<?php

declare(strict_types=1);

namespace Ocdejong\SharedToolGovernance\Outbox;

use Closure;
use DomainException;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Ocdejong\SharedToolGovernance\Approvals\ApprovalPolicy;
use Ocdejong\SharedToolGovernance\Approvals\ApprovalStore;
use Ocdejong\SharedToolGovernance\Contracts\ApprovalNotifier;
use Ocdejong\SharedToolGovernance\Contracts\AtMostOnceApprovalChannel;
use Ocdejong\SharedToolGovernance\Contracts\GroupApprovalChannel;
use Ocdejong\SharedToolGovernance\Data\GroupApprovalPrompt;
use Ocdejong\SharedToolGovernance\Models\GovernanceInvocation;
use Ocdejong\SharedToolGovernance\Models\GovernanceOutboxMessage;
use UnexpectedValueException;

/** @internal */
final readonly class ApprovalDelivery
{
    public function __construct(
        private ApprovalPolicy $approvals,
        private ?ApprovalNotifier $notifier = null,
    ) {}

    public function deliver(int $messageId): void
    {
        $sendClaim = DB::transaction(fn (): ?Closure => $this->deliverOrClaim($messageId));
        if ($sendClaim === null) {
            return;
        }

        if (DB::transactionLevel() !== 0) {
            throw new DomainException('The delivery claim must commit before the channel can send.');
        }

        $sendClaim();
    }

    /** @return (Closure(): void)|null */
    private function deliverOrClaim(int $messageId): ?Closure
    {
        $message = GovernanceOutboxMessage::query()->find($messageId);
        if ($message === null) {
            return null;
        }

        $rowId = (int) $message->getAttribute('invocation_row_id');
        $row = ApprovalStore::locked($rowId);
        if (! self::isPending($row)) {
            return null;
        }

        $message->refresh();
        if ($message->getAttribute('delivered_at') !== null) {
            return null;
        }

        $payload = $message->getAttribute('payload');
        if ($payload === null) {
            return null;
        }

        $isGroup = $message->getAttribute('is_group');
        $channel = DB::transactionLevel() > 1 ? $this->boundChannel($isGroup) : null;
        if ($channel instanceof AtMostOnceApprovalChannel) {
            throw new DomainException('An at-most-once approval delivery must start outside a transaction.');
        }

        if (! $this->recheck($row)) {
            return null;
        }

        $recipient = $message->getAttribute('recipient_id');
        $scope = ApprovalStore::scope($row);
        $deliveryId = $message->getAttribute('delivery_id');
        $prompt = $isGroup ? new GroupApprovalPrompt($recipient, $payload) : null;
        $group = $prompt === null ? null : ($channel instanceof GroupApprovalChannel ? $channel : self::groupChannel());

        if (! self::canDisclose($row, $group, $prompt)) {
            return null;
        }

        if ($group !== null) {
            $channel = $group;
            $send = static fn (): string => $group->deliver($scope, $deliveryId, $prompt);
        } else {
            $notifier = $channel instanceof ApprovalNotifier ? $channel : ($this->notifier ?? App::make(ApprovalNotifier::class));
            $channel = $notifier;
            $send = static fn (): string => $notifier->deliver($scope, $deliveryId, $recipient, $payload);
        }

        if (! $channel instanceof AtMostOnceApprovalChannel) {
            self::storeCard($message, $send());

            return null;
        }

        // SQLite timestamps carry no offset. UTC keeps claim age monotonic across clock changes.
        $message->forceFill(['payload' => null, 'updated_at' => now()->utc()])->save();

        return fn () => $this->sendClaim($rowId, $message, $group, $prompt, $send);
    }

    private function boundChannel(bool $isGroup): ApprovalNotifier|GroupApprovalChannel|null
    {
        if ($isGroup) {
            return self::groupChannel();
        }

        return $this->notifier ?? (App::bound(ApprovalNotifier::class) ? App::make(ApprovalNotifier::class) : null);
    }

    private static function groupChannel(): ?GroupApprovalChannel
    {
        return App::bound(GroupApprovalChannel::class) ? App::make(GroupApprovalChannel::class) : null;
    }

    /** @param Closure(): string $send */
    private function sendClaim(int $rowId, GovernanceOutboxMessage $message, ?GroupApprovalChannel $group, ?GroupApprovalPrompt $prompt, Closure $send): void
    {
        // Retrying this transaction could repeat a post after its card write rolled back.
        DB::transaction(function () use ($rowId, $message, $group, $prompt, $send): void {
            $row = self::lockClaimInvocation($rowId);
            if (! self::isPending($row)) {
                return;
            }

            $message->refresh();
            if ($message->getAttribute('delivered_at') !== null || $message->getAttribute('payload') !== null
                || ! $this->recheck($row) || ! self::canDisclose($row, $group, $prompt)) {
                return;
            }

            self::storeCard($message, $send());
        }, attempts: 1);
    }

    public static function lockClaimInvocation(int $rowId): ?GovernanceInvocation
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            // SQLite ignores FOR UPDATE, so take its writer lock before reading claim state.
            DB::table('governance_invocations')->where('id', $rowId)->update(['id' => DB::raw('id')]);
        }

        return ApprovalStore::locked($rowId);
    }

    /** @phpstan-assert-if-true GovernanceInvocation $row */
    private static function isPending(?GovernanceInvocation $row): bool
    {
        return $row !== null && $row->getAttribute('status') === 'pending_approval' && ! ApprovalStore::hasCombinedLegacyCard($row);
    }

    private function recheck(GovernanceInvocation $row): bool
    {
        if (ApprovalStore::expiresAt($row) <= now()) {
            return false;
        }

        if ($this->approvals->recheck($row) === null) {
            ApprovalStore::move($row, 'revoked');

            return false;
        }

        return true;
    }

    private static function canDisclose(GovernanceInvocation $row, ?GroupApprovalChannel $group, ?GroupApprovalPrompt $prompt): bool
    {
        if ($prompt !== null && $group?->allowsDisclosure(ApprovalStore::scope($row), $prompt) !== true) {
            ApprovalStore::move($row, 'revoked');

            return false;
        }

        return ApprovalStore::expiresAt($row) > now();
    }

    private static function storeCard(GovernanceOutboxMessage $message, string $cardId): void
    {
        if ($cardId === '') {
            throw new UnexpectedValueException('The approval channel returned an empty card ID.');
        }

        $message->forceFill(['card_id' => $cardId, 'delivered_at' => now(), 'payload' => null])->save();
    }
}
