<?php

declare(strict_types=1);

namespace Ocdejong\SharedToolGovernance\Authorization;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Ocdejong\SharedToolGovernance\Activity\ActivityState;
use Ocdejong\SharedToolGovernance\Approvals\ApprovalSetupError;
use Ocdejong\SharedToolGovernance\Approvals\ApprovalStore;
use Ocdejong\SharedToolGovernance\Approvals\ApprovalUndeliverable;
use Ocdejong\SharedToolGovernance\Configuration;
use Ocdejong\SharedToolGovernance\Contracts\ApprovalDeadline;
use Ocdejong\SharedToolGovernance\Data\Invocation;
use Ocdejong\SharedToolGovernance\Data\Scope;
use Ocdejong\SharedToolGovernance\Data\Verdict;
use Ocdejong\SharedToolGovernance\Grants\GrantService;
use Ocdejong\SharedToolGovernance\Models\GovernanceInvocation;
use Ocdejong\SharedToolGovernance\Outbox\ApprovalWork;

final readonly class Authorizer
{
    private const int MAX_APPROVAL_DEADLINE_MINUTES = 2880;

    public function __construct(private CallPolicy $policy) {}

    public function authorize(Invocation $invocation): AuthorizationResult
    {
        $frozen = $this->policy->freeze($invocation);
        $fingerprint = $frozen->fingerprint();
        $query = InvocationStore::query($frozen->call->context->scope, $invocation->id);
        $query->getQuery()->useWritePdo();

        $existing = $query->first();
        if ($existing !== null) {
            return $this->existingResult($existing, $frozen, $fingerprint);
        }

        try {
            return DB::transaction(fn () => $this->decide($frozen, $fingerprint), 3);
        } catch (UniqueConstraintViolationException $exception) {
            $existing = $query->first() ?? throw $exception;

            return $this->existingResult($existing, $frozen, $fingerprint);
        }
    }

    private function decide(FrozenCall $frozen, string $fingerprint): AuthorizationResult
    {
        $decisions = $this->policy->evaluate($frozen);
        $verdicts = array_column($decisions ?? [], 'verdict');
        $status = match (true) {
            $decisions === null, in_array(Verdict::DENY->value, $verdicts, true) => 'denied',
            in_array(Verdict::DELEGATE->value, $verdicts, true) => 'pending_approval',
            default => 'granted',
        };

        $requirements = $status === 'pending_approval' ? $this->policy->approvalRequirements($frozen, $decisions) : null;
        $call = $frozen->call;
        $context = $call->context;
        $issuedAt = now();
        $row = GovernanceInvocation::query()->forceCreate([
            'host_scope' => $context->scope->hostScope,
            'household_id' => $context->scope->workspaceId,
            'invocation_id' => $call->id,
            'tool_name' => $call->toolName,
            'tool_version' => $call->toolVersion,
            'action_key' => $frozen->tool->actionKey,
            'requester_id' => $context->requesterId,
            'runtime_id' => $context->runtimeId,
            'executor_id' => $call->executorId,
            'audience' => $context->audience,
            'frozen_inputs' => $frozen->inputs() + [
                'reason' => $call->reason,
                'decisions' => $decisions,
                'approval_requirements' => $requirements,
            ],
            'fingerprint' => $fingerprint,
            'status' => $status,
            'created_at' => $issuedAt,
            'updated_at' => $issuedAt,
            'approval_expires_at' => $status === 'pending_approval'
                ? $this->approvalDeadline($context->scope, $call->id, $issuedAt)
                : null,
        ]);
        $token = $status === 'granted' ? GrantService::issue($row) : null;
        InvocationStore::audit($row, $status);
        if ($requirements !== null) {
            ApprovalStore::stage($row, $frozen, $requirements);
            DB::afterCommit(static fn () => ApprovalWork::deliverFor((int) $row->getKey()));
        } elseif ($status === 'pending_approval') {
            InvocationStore::audit($row, 'approval_undeliverable');
            event(new ApprovalUndeliverable($context->scope, $call->id));
        }

        return new AuthorizationResult($status, $call->id, $token);
    }

    private function approvalDeadline(Scope $scope, string $invocationId, CarbonInterface $issuedAt): CarbonInterface
    {
        $deadline = App::bound(ApprovalDeadline::class) ? App::make(ApprovalDeadline::class)->for($scope, $invocationId) : null;
        if ($deadline === null) {
            return $issuedAt->copy()->addMinutes(Configuration::duration('approval_lifetime_minutes'));
        }

        $maxMinutes = min(Configuration::duration('approval_deadline_max_minutes'), self::MAX_APPROVAL_DEADLINE_MINUTES);
        $latest = $issuedAt->toImmutable()->utc()->addMinutes($maxMinutes);
        // SQLite stores local timestamps without offsets. The database columns store whole seconds.
        $stored = CarbonImmutable::instance($deadline)->setTimezone($issuedAt->getTimezone())->startOfSecond();
        if ($stored <= $issuedAt || $deadline > $latest) {
            throw new ApprovalSetupError($invocationId, "Approval deadline must be after issuance and at most {$maxMinutes} minutes later.");
        }

        // An offset-free column can read back the other instant in a repeated local hour.
        $format = (new GovernanceInvocation)->getDateFormat();
        if (CarbonImmutable::createFromFormat($format, $stored->format($format)) != $stored) {
            throw new ApprovalSetupError($invocationId, 'Approval deadline cannot be stored at the requested instant.');
        }

        return $stored;
    }

    private function existingResult(GovernanceInvocation $row, FrozenCall $frozen, string $fingerprint): AuthorizationResult
    {
        $id = $frozen->call->id;
        if (! $this->policy->allowsParticipants($frozen)) {
            return new AuthorizationResult('denied', $id);
        }

        if ($row->getAttribute('fingerprint') !== $fingerprint) {
            throw new InvocationConflict('Invocation ID is already bound to a different call.');
        }

        $state = ActivityState::read($row, now());

        return new AuthorizationResult($state->status, $id, executionOutcome: $state->outcome);
    }
}
