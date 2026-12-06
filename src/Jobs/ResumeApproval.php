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
use Ocdejong\SharedToolGovernance\Approvals\ApprovalResumption;
use Ocdejong\SharedToolGovernance\Approvals\ApprovalStore;

#[Backoff([10, 30, 60, 120])]
#[CountCrashesAsExceptions]
#[MaxExceptions(5)]
#[Timeout(60)]
final class ResumeApproval implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $invocationRowId) {}

    public function retryUntil(): CarbonInterface
    {
        return ApprovalStore::retryUntil($this->invocationRowId);
    }

    public function handle(ApprovalResumption $resumption): void
    {
        $resumption->resume($this->invocationRowId);
    }
}
