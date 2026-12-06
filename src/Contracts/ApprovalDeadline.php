<?php

declare(strict_types=1);

namespace Ocdejong\SharedToolGovernance\Contracts;

use DateTimeInterface;
use Ocdejong\SharedToolGovernance\Data\Scope;

interface ApprovalDeadline
{
    /** Return a deadline from trusted host request state, or null to use the package lifetime. */
    public function for(Scope $scope, string $invocationId): ?DateTimeInterface;
}
