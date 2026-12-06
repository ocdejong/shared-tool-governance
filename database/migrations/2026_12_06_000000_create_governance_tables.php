<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Migrations\MigrationRepositoryInterface;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Ocdejong\SharedToolGovernance\Database\GovernanceRollback;

return new class extends Migration
{
    private const array RETIRED = [
        '2026_11_24_000000_create_governance_tables',
        '2026_11_24_000001_add_receipt_targets_to_governance_invocations',
        '2026_11_24_000002_allow_encrypted_invocation_reasons',
        '2026_11_24_000003_move_invocation_reason_into_frozen_inputs',
        '2026_11_24_000004_add_approval_deadline_to_governance_invocations',
        '2026_11_24_000005_add_eligible_approval_cards',
        '2026_11_24_000006_add_group_approval_prompts',
    ];

    public function up(): void
    {
        $retired = $this->appliedRetiredMigrations();
        if ($retired === []) {
            $this->createTables();

            return;
        }

        if (count($retired) !== count(self::RETIRED)) {
            throw new RuntimeException('Partial governance migration history: install 5c2a5d6, migrate, then upgrade.');
        }
    }

    private function createTables(): void
    {
        Schema::create('governance_resource_bindings', function (Blueprint $table): void {
            $table->id();
            $table->string('host_scope', 191);
            $table->string('household_id', 191);
            $table->string('resource_type', 64);
            $table->string('resource_id', 191);
            $table->string('owner_type', 16);
            $table->string('owner_id', 191);
            $table->timestampsTz();

            $table->unique(['host_scope', 'household_id', 'resource_type', 'resource_id'], 'governance_resource_scope_unique');
        });

        Schema::create('governance_rule_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('resource_binding_id')->constrained('governance_resource_bindings');
            $table->unsignedBigInteger('revision');
            $table->boolean('enabled');
            $table->json('rules');
            $table->string('edited_by');
            $table->timestampsTz();

            $table->unique(['resource_binding_id', 'revision'], 'governance_binding_revision_unique');
        });

        Schema::create('governance_invocations', function (Blueprint $table): void {
            $table->id();
            $table->string('host_scope', 191);
            $table->string('household_id', 191);
            $table->string('invocation_id', 191);
            $table->string('tool_name');
            $table->string('tool_version');
            $table->string('action_key');
            $table->string('requester_id');
            $table->string('runtime_id');
            $table->string('executor_id');
            $table->json('audience');
            $table->text('frozen_inputs')->nullable();
            $table->char('fingerprint', 64);
            $table->string('status');
            $table->string('outcome')->nullable();
            $table->string('provider_reference')->nullable();
            $table->timestampTz('outcome_recorded_at')->nullable();
            $table->timestampsTz();

            $table->text('receipt_targets')->nullable();
            $table->timestampTz('approval_expires_at')->nullable();

            $table->unique(['host_scope', 'household_id', 'invocation_id'], 'governance_invocation_scope_unique');
        });

        Schema::create('governance_approvals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('invocation_row_id')->constrained('governance_invocations');
            $table->ulid('approval_id')->unique();
            $table->string('owner_type', 16);
            $table->string('owner_id', 191);
            $table->string('approver_id');
            $table->text('preview')->nullable();
            $table->string('decision')->nullable();
            $table->string('reply_id')->nullable();
            $table->timestampTz('decided_at')->nullable();
            $table->timestampTz('expires_at');
            $table->timestampsTz();

            $table->string('approval_mode', 8)->nullable();
            $table->ulid('group_delivery_id')->nullable()->index();
            $table->unique(['invocation_row_id', 'owner_type', 'owner_id', 'approver_id'], 'governance_requirement_person_unique');
        });

        Schema::create('governance_grants', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('invocation_row_id')->unique()->constrained('governance_invocations');
            $table->char('token_hash', 64)->unique();
            $table->timestampTz('expires_at');
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampTz('redeemed_at')->nullable();
            $table->timestampsTz();
        });

        Schema::create('governance_outbox_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('invocation_row_id')->index()->constrained('governance_invocations');
            $table->ulid('delivery_id')->unique();
            $table->string('recipient_id');
            $table->text('payload')->nullable();
            $table->string('card_id')->nullable();
            $table->timestampTz('delivered_at')->nullable();
            $table->timestampsTz();
            $table->boolean('is_group')->default(false);
        });

        Schema::create('governance_audit_events', function (Blueprint $table): void {
            $table->id();
            $table->string('host_scope', 191);
            $table->string('household_id', 191);
            $table->foreignId('invocation_row_id')->nullable()->index()->constrained('governance_invocations');
            $table->string('event');
            $table->json('details');
            $table->timestampsTz();

            $table->index(['host_scope', 'household_id', 'created_at'], 'governance_audit_scope_time_index');
        });
    }

    public function down(): void
    {
        $connection = DB::connection();
        if ($connection->pretending()) {
            $this->dropTablesAndRetiredLedger();

            return;
        }

        $connection->transaction(function () use ($connection): void {
            GovernanceRollback::lockTables($connection);
            GovernanceRollback::ensureEmpty($connection);
            $this->dropTablesAndRetiredLedger();
        });
    }

    private function dropTablesAndRetiredLedger(): void
    {
        foreach (GovernanceRollback::TABLES as $table) {
            Schema::dropIfExists($table);
        }

        $repository = $this->repository();
        foreach ($this->appliedRetiredMigrations() as $migration) {
            $repository->delete((object) ['migration' => $migration]);
        }
    }

    /** @return array<string> */
    private function appliedRetiredMigrations(): array
    {
        return DB::connection()->withoutPretending(
            fn (): array => array_intersect(self::RETIRED, $this->repository()->getRan()),
        );
    }

    private function repository(): MigrationRepositoryInterface
    {
        return app('migration.repository');
    }
};
