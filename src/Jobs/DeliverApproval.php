<?php

declare(strict_types=1);

namespace Ocdejong\SharedToolGovernance\Jobs;

use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\CountCrashesAsExceptions;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Queue\Attributes\Timeout;
use Ocdejong\SharedToolGovernance\Approvals\ApprovalStore;
use Ocdejong\SharedToolGovernance\Models\GovernanceOutboxMessage;
use Ocdejong\SharedToolGovernance\Outbox\ApprovalDelivery;

#[Backoff([10, 30, 60, 120])]
#[CountCrashesAsExceptions]
#[MaxExceptions(5)]
#[Timeout(60)]
final class DeliverApproval implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $messageId) {}

    public function retryUntil(): CarbonInterface
    {
        $rowId = GovernanceOutboxMessage::query()->whereKey($this->messageId)
            ->getQuery()->useWritePdo()->value('invocation_row_id');

        return ApprovalStore::retryUntil($rowId === null ? null : (int) $rowId);
    }

    public function handle(ApprovalDelivery $delivery): void
    {
        $delivery->deliver($this->messageId);
    }
}
