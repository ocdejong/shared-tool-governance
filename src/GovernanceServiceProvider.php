<?php

declare(strict_types=1);

namespace Ocdejong\SharedToolGovernance;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\ServiceProvider;
use Ocdejong\SharedToolGovernance\Console\PruneGovernanceActivity;
use Ocdejong\SharedToolGovernance\Contracts\ResourceAuthority;
use Ocdejong\SharedToolGovernance\Contracts\RuleEvaluator;
use Ocdejong\SharedToolGovernance\Contracts\TrustedInvocationContext;
use Ocdejong\SharedToolGovernance\Database\GovernanceMigrator;
use Ocdejong\SharedToolGovernance\Discovery\ToolDiscovery;
use Ocdejong\SharedToolGovernance\Outbox\ApprovalWork;
use Ocdejong\SharedToolGovernance\Rules\ResourceRules;
use Ocdejong\SharedToolGovernance\Tools\ToolRegistry;

final class GovernanceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->extend('migrator', static function (Migrator $migrator, Container $app): Migrator {
            if ($migrator::class !== Migrator::class) {
                return $migrator;
            }

            $guarded = new GovernanceMigrator($migrator->getRepository(), $app->make('db'), $app->make('files'), $app->make('events'));
            foreach ($migrator->paths() as $path) {
                $guarded->path($path);
            }

            return $guarded;
        });
        $this->mergeConfigFrom(__DIR__.'/../config/shared-tool-governance.php', 'shared-tool-governance');
        $this->app->bindIf(RuleEvaluator::class, ResourceRules::class);
        $this->app->singletonIf(ToolRegistry::class);
        $this->app->bindIf(ToolDiscovery::class, static fn (Container $app) => new ToolDiscovery(
            $app->make(TrustedInvocationContext::class),
            $app->make(ResourceAuthority::class),
            $app->make(RuleEvaluator::class),
            $app->make(ToolRegistry::class),
        ));
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/shared-tool-governance.php' => $this->app->configPath('shared-tool-governance.php'),
        ], 'shared-tool-governance-config');
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->commands([PruneGovernanceActivity::class]);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            if (config('shared-tool-governance.schedule', []) === null) {
                return;
            }

            $defaults = require __DIR__.'/../config/shared-tool-governance.php';
            $crons = config()->array('shared-tool-governance.schedule', []) + $defaults['schedule'];

            if ($crons['recover_approvals'] !== null) {
                $schedule->call(static fn () => app(ApprovalWork::class)->recover())
                    ->name('shared-tool-governance:recover-approvals')
                    ->cron($crons['recover_approvals']);
            }

            if ($crons['prune'] !== null) {
                $schedule->command(PruneGovernanceActivity::class)->cron($crons['prune']);
            }
        });
    }
}
