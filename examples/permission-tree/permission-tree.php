<?php

declare(strict_types=1);

use App\Providers\PermissionTreeServiceProvider as Host;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Ocdejong\SharedToolGovernance\Contracts\RuleEvaluator;
use Ocdejong\SharedToolGovernance\Data\OwnerReference;
use Ocdejong\SharedToolGovernance\Data\OwnerType;
use Ocdejong\SharedToolGovernance\Data\ResourceReference;
use Ocdejong\SharedToolGovernance\Data\Scope;
use Ocdejong\SharedToolGovernance\Data\Verdict;
use Ocdejong\SharedToolGovernance\Discovery\DiscoveryAccess;
use Ocdejong\SharedToolGovernance\Discovery\DiscoveryTarget;
use Ocdejong\SharedToolGovernance\Discovery\ToolDiscovery;
use Ocdejong\SharedToolGovernance\Governance;
use Ocdejong\SharedToolGovernance\Rules\PermissionTree;
use Ocdejong\SharedToolGovernance\Tools\ToolRegistry;

require __DIR__.'/vendor/autoload.php';

function check(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

/** @param array<string, string> $rules */
function editPermissions(Scope $scope, ResourceReference $resource, array $rules): void
{
    $tree = app(PermissionTree::class);
    $file = json_decode($tree->readFile($scope, $resource), flags: JSON_THROW_ON_ERROR);
    $file->rules = (object) $rules;
    $path = storage_path('app/'.$resource->type.'.permissions.json');
    check(file_put_contents($path, json_encode($file, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)."\n") !== false, 'Could not save the fixture file.');
    $json = file_get_contents($path);
    check($json !== false, 'Could not read the fixture file.');
    $tree->applyFile($scope, $resource, $json);
}

/** @param array<string, mixed> $arguments */
function dispatch(string $id, string $tool, array $arguments, string $status): void
{
    Cache::put('permission-tree.request.'.$id, app(Host::class)->viewer);
    $result = app(Governance::class)->call($id, $tool, '1', $arguments, 'Run the fixture request.');
    check($result['status'] === $status, "Expected {$tool} to report {$status}, got {$result['status']}.");
}

if (($argv[1] ?? '') === 'install') {
    $path = __DIR__.'/bootstrap/providers.php';
    $providers = require $path;
    if (! in_array(Host::class, $providers, true)) {
        $providers[] = Host::class;
        check(file_put_contents($path, "<?php\n\nreturn ".var_export($providers, true).";\n") !== false, 'Could not register the example provider.');
    }
    exit(0);
}

try {
    $app = require __DIR__.'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    $host = app(Host::class);
    $registry = app(ToolRegistry::class);
    $host->registerSender($registry);
    $scope = $host->current()->scope;
    $run = (string) Str::uuid();
    $pauline = new ResourceReference('calendar', 'pauline');
    $sender = new ResourceReference('sender', 'household');
    $calendarTarget = new DiscoveryTarget(new OwnerReference(OwnerType::PERSON, 'pauline'), $pauline);
    $senderTarget = new DiscoveryTarget(new OwnerReference(OwnerType::WORKSPACE, $scope->workspaceId), $sender);
    $discovery = new ToolDiscovery($host, $host, app(RuleEvaluator::class), $registry,
        static fn ($context, $action, DiscoveryTarget $target) => $context->audience === ['pauline']
            && $context->requesterId === 'pauline' && $target->owner->type === OwnerType::WORKSPACE
            ? DiscoveryAccess::VISIBLE : DiscoveryAccess::HIDDEN);
    $privateDiscovery = app(ToolDiscovery::class);

    $calendarRules = [
        'calendar.availability' => 'allow',
        'calendar.events' => 'ask',
        'calendar.events.delete' => 'deny',
    ];
    editPermissions($scope, $pauline, $calendarRules);
    $calendar = $privateDiscovery->discover($scope, [$calendarTarget], namespace: 'calendar');
    check($calendar->toolsByAction === [
        'calendar.availability' => [['name' => 'availability', 'version' => '1']],
        'calendar.events.reschedule' => [['name' => 'reschedule', 'version' => '1']],
        'calendar.events.delete' => [['name' => 'delete', 'version' => '1']],
    ], 'Calendar discovery did not return the registered tools.');
    check($calendar->actions['calendar.availability'][0]->verdict === Verdict::ALLOW
        && $calendar->actions['calendar.events.reschedule'][0]->verdict === Verdict::DELEGATE
        && $calendar->actions['calendar.events.delete'][0]->verdict === Verdict::DENY, 'Calendar discovery disagrees with the file.');

    dispatch($run.'-ask', 'reschedule', ['calendar' => 'pauline', 'time' => '14:30'], 'pending_approval');
    dispatch($run.'-deny', 'delete', ['calendar' => 'pauline'], 'denied');
    check($host->executions === 0, 'Pending and denied calls must have zero effects.');
    dispatch($run.'-allow', 'availability', ['calendar' => 'pauline'], 'success');
    dispatch($run.'-allow', 'availability', ['calendar' => 'pauline'], 'success');

    $calendarRules['calendar.availability'] = 'deny';
    editPermissions($scope, $pauline, $calendarRules);
    $calendar = $privateDiscovery->discover($scope, [$calendarTarget], namespace: 'calendar');
    check($calendar->actions['calendar.availability'][0]->verdict === Verdict::DENY, 'Discovery missed the new Calendar revision.');
    dispatch($run.'-edited', 'availability', ['calendar' => 'pauline'], 'denied');

    editPermissions($scope, $sender, ['email.send' => 'ask']);
    $mail = $discovery->discover($scope, [$senderTarget], namespace: 'email');
    check($mail->toolsByAction === ['email.send' => [['name' => 'send', 'version' => '1']]]
        && $mail->actions['email.send'][0]->verdict === Verdict::DELEGATE, 'Sender discovery disagrees with the file.');
    dispatch($run.'-send', 'send', [], 'pending_approval');
    check($host->executions === 1 && $host->times === ['pauline' => '09:00', 'tom' => '10:00'], 'Only the allowed availability call may reach the executor.');

    echo 'Permission tree example passed: Calendar and household sender files, discovery, fresh dispatch and exactly one execution.'.PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage().PHP_EOL);
    exit(1);
}
