<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('refuses to roll back retained governance rows before rolling back any migration in the batch', function (bool $withHost): void {
    $this->beforeApplicationDestroyed(static function (): void {
        expect(Artisan::call('db:wipe', ['--force' => true]))->toBe(0, Artisan::output());
    });

    if ($withHost) {
        app('migrator')->path(__DIR__.'/host-migrations');
    }

    expect(Artisan::call('migrate'))->toBe(0, Artisan::output());
    DB::table('governance_audit_events')->insert([
        'host_scope' => 'host',
        'household_id' => 'home',
        'event' => 'retained',
        'details' => '{}',
    ]);
    if ($withHost) {
        DB::table('host_migration_fixture')->insert(['id' => 42]);
    }

    $tables = Schema::getTableListing();
    $ledger = DB::table('migrations')->orderBy('id')->get()->toJson();
    expect(fn () => Artisan::call('migrate:rollback'))
        ->toThrow(RuntimeException::class, 'Governance rollback requires all governance tables to be empty');
    expect(Schema::getTableListing())->toBe($tables)
        ->and(DB::table('migrations')->orderBy('id')->get()->toJson())->toBe($ledger)
        ->and(DB::table('governance_audit_events')->sole()->event)->toBe('retained');
    if ($withHost) {
        expect(DB::table('host_migration_fixture')->sole()->id)->toBe(42);
    }
})->with(['package only' => false, 'same batch as host' => true]);
