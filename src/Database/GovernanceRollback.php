<?php

declare(strict_types=1);

namespace Ocdejong\SharedToolGovernance\Database;

use Illuminate\Database\Connection;
use RuntimeException;

/** @internal */
final class GovernanceRollback
{
    public const string MIGRATION = '2026_12_06_000000_create_governance_tables';

    public const array TABLES = [
        'governance_audit_events',
        'governance_outbox_messages',
        'governance_grants',
        'governance_approvals',
        'governance_invocations',
        'governance_rule_revisions',
        'governance_resource_bindings',
    ];

    public static function ensureEmpty(Connection $connection): void
    {
        foreach (self::TABLES as $table) {
            if ($connection->table($table)->useWritePdo()->exists()) {
                throw new RuntimeException("Governance rollback requires all governance tables to be empty. Table $table contains rows.");
            }
        }
    }

    public static function lockTables(Connection $connection): void
    {
        if ($connection->getDriverName() !== 'pgsql') {
            return;
        }

        $grammar = $connection->getQueryGrammar();
        $tables = array_map($grammar->wrapTable(...), self::TABLES);
        $connection->statement('LOCK TABLE '.implode(', ', $tables).' IN ACCESS EXCLUSIVE MODE');
    }
}
