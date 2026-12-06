<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Ocdejong\SharedToolGovernance\Approvals\Approvals;
use Ocdejong\SharedToolGovernance\Authorization\Authorizer;
use Ocdejong\SharedToolGovernance\Jobs\ResumeApproval;
use Ocdejong\SharedToolGovernance\Models\GovernanceInvocation;
use Ocdejong\SharedToolGovernance\Tests\Approvals\ApprovalHost;

it('registers the host schedule with defaults for omitted jobs', function (?array $overrides, array $recovery, array $prune): void {
    if ($overrides !== []) {
        config(['shared-tool-governance.schedule' => $overrides]);
    }

    $events = collect(app(Schedule::class)->events());

    expect($events->filter(fn (Event $event): bool => $event->description === 'shared-tool-governance:recover-approvals')
        ->pluck('expression')->all())->toBe($recovery)
        ->and($events->filter(fn (Event $event): bool => str_contains($event->command ?? '', 'shared-tool-governance:prune'))
            ->pluck('expression')->all())->toBe($prune);
})->with([
    'package defaults' => [[], ['* * * * *'], ['0 0 * * *']],
    'host crons' => [['recover_approvals' => '0 * * * *', 'prune' => '0 3 * * *'], ['0 * * * *'], ['0 3 * * *']],
    'recovery disabled' => [['recover_approvals' => null], [], ['0 0 * * *']],
    'prune disabled' => [['prune' => null], ['* * * * *'], []],
    'both disabled' => [['recover_approvals' => null, 'prune' => null], [], []],
    'schedule disabled' => [null, [], []],
]);

it('lists the host schedule when the package schedule is disabled', function (): void {
    config(['shared-tool-governance.schedule' => null]);
    app(Schedule::class)->call(static fn () => null)->name('host-job')->hourly();

    $result = Artisan::call('schedule:list');
    $output = Artisan::output();

    expect($result)->toBe(0, $output)
        ->and($output)->toContain('host-job')
        ->not->toContain('shared-tool-governance:');
});

it('expires an overdue approval on the first hourly recovery run after its deadline', function (): void {
    $this->beforeApplicationDestroyed(function (): void {
        expect(Artisan::call('db:wipe', ['--force' => true]))->toBe(0, Artisan::output());
    });
    expect(Artisan::call('migrate'))->toBe(0, Artisan::output());
    Queue::fake();
    config(['shared-tool-governance.schedule.recover_approvals' => '0 * * * *']);

    $host = new ApprovalHost;
    $host->bind();
    $approvals = app(Approvals::class);
    $requestedAt = now()->setTime(10, 1);
    $this->travelTo($requestedAt);
    expect(app(Authorizer::class)->authorize($host->call('pending'))->status)->toBe('pending_approval');

    $this->travelTo($requestedAt->copy()->setTime(10, 17));
    expect(Artisan::call('schedule:run'))->toBe(0, Artisan::output());
    Queue::assertNotPushed(ResumeApproval::class);
    expect($approvals->receipt('pending'))->toBe(['status' => 'expired']);

    $this->travelTo($requestedAt->copy()->setTime(11, 0));
    expect(Artisan::call('schedule:run'))->toBe(0, Artisan::output());
    ApprovalHost::runResumeJobs();
    expect(GovernanceInvocation::query()->sole()->getAttribute('status'))->toBe('expired');
});
