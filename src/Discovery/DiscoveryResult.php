<?php

declare(strict_types=1);

namespace Ocdejong\SharedToolGovernance\Discovery;

final readonly class DiscoveryResult
{
    /**
     * @param  array<array-key, list<DiscoveryPermission>>  $actions
     * @param  list<string>  $unresolved
     * @param  array<array-key, list<array{name: string, version: string}>>  $toolsByAction
     */
    public function __construct(
        public array $actions,
        public array $unresolved,
        public array $toolsByAction = [],
    ) {}
}
