<?php

declare(strict_types=1);

namespace Ocdejong\SharedToolGovernance\Rules;

use Closure;
use InvalidArgumentException;
use JsonException;
use Ocdejong\SharedToolGovernance\Contracts\RuleEvaluator;
use Ocdejong\SharedToolGovernance\Data\OwnerReference;
use Ocdejong\SharedToolGovernance\Data\ResourceReference;
use Ocdejong\SharedToolGovernance\Data\RuleEvaluation;
use Ocdejong\SharedToolGovernance\Data\Scope;
use Ocdejong\SharedToolGovernance\Data\Verdict;
use Ocdejong\SharedToolGovernance\Models\GovernanceResourceBinding;
use Ocdejong\SharedToolGovernance\Tools\ToolRegistry;
use stdClass;

final readonly class PermissionTree
{
    private const FILE_VERDICTS = [
        'allow' => Verdict::ALLOW,
        'ask' => Verdict::DELEGATE,
        'deny' => Verdict::DENY,
    ];

    public function __construct(
        private ToolRegistry $registry,
        private ResourceRules $rules,
        private RuleEvaluator $policy,
    ) {}

    public function read(Scope $scope, ResourceReference $resource): PermissionTreeSnapshot
    {
        return $this->snapshot($scope, $resource, $this->rules->getRules($scope, $resource));
    }

    /** @param array{enabled?: bool, rules?: array<array-key, Verdict|null>} $changes */
    public function update(Scope $scope, ResourceReference $resource, int $expectedRevision, array $changes): PermissionTreeSnapshot
    {
        return $this->save($scope, $resource, $expectedRevision, $changes);
    }

    /** @param array{enabled?: bool, rules?: array<array-key, Verdict|null>} $changes */
    private function save(Scope $scope, ResourceReference $resource, int $expectedRevision, array $changes, ?OwnerReference $expectedOwner = null): PermissionTreeSnapshot
    {
        return (new GovernanceResourceBinding)->getConnection()->transaction(
            fn (): PermissionTreeSnapshot => $this->snapshot($scope, $resource, $this->rules->setRules($scope, $resource, $expectedRevision, $changes, $expectedOwner)),
            3,
        );
    }

    public function readFile(Scope $scope, ResourceReference $resource): string
    {
        [$owner, $settings] = $this->rules->managedSettings($scope, $resource);
        $rules = array_intersect_key($settings->rules, $this->toolsByKey());
        ksort($rules, SORT_STRING);

        return json_encode([
            ...$this->fileBinding($scope, $resource, $owner),
            'revision' => $settings->revision,
            'enabled' => $settings->enabled,
            'rules' => (object) array_map(static fn (Verdict $verdict) => array_search($verdict, self::FILE_VERDICTS, true), $rules),
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)."\n";
    }

    public function applyFile(Scope $scope, ResourceReference $resource, string $json): PermissionTreeSnapshot
    {
        try {
            $file = json_decode($json, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new InvalidArgumentException('The permissions file must contain valid JSON.', previous: $error);
        }

        if (! $file instanceof stdClass
            || count(get_object_vars($file)) !== 6
            || ! ($file->scope ?? null) instanceof stdClass
            || ! ($file->owner ?? null) instanceof stdClass
            || ! ($file->resource ?? null) instanceof stdClass
            || ! is_int($file->revision ?? null)
            || $file->revision < 0
            || ! is_bool($file->enabled ?? null)
            || ! ($file->rules ?? null) instanceof stdClass) {
            throw new InvalidArgumentException('The permissions file requires scope, owner, resource, a non-negative revision, an enabled flag and a rules object.');
        }

        $owner = $this->rules->managedOwner($scope, $resource);
        $binding = $this->fileBinding($scope, $resource, $owner);
        $this->assertFileBinding($file->scope, $binding['scope'], 'selected scope');
        $this->assertFileBinding($file->owner, $binding['owner'], 'verified owner');
        $this->assertFileBinding($file->resource, $binding['resource'], 'selected resource');

        $changes = array_fill_keys(array_keys($this->toolsByKey()), null);
        foreach (get_object_vars($file->rules) as $key => $value) {
            if (! array_key_exists($key, $changes)) {
                throw new InvalidArgumentException("Unknown permission key: {$key}.");
            }

            if (! is_string($value) || ! isset(self::FILE_VERDICTS[$value])) {
                throw new InvalidArgumentException("Permission {$key} must be allow, ask or deny.");
            }

            $changes[$key] = self::FILE_VERDICTS[$value];
        }

        return $this->save($scope, $resource, $file->revision, ['enabled' => $file->enabled, 'rules' => $changes], $owner);
    }

    /** @return array{scope: array{host: string, workspace: string}, owner: array{type: string, id: string}, resource: array{type: string, id: string}} */
    private function fileBinding(Scope $scope, ResourceReference $resource, OwnerReference $owner): array
    {
        return [
            'scope' => ['host' => $scope->hostScope, 'workspace' => $scope->workspaceId],
            'owner' => ['type' => $owner->type->value, 'id' => $owner->id],
            'resource' => ['type' => $resource->type, 'id' => $resource->id],
        ];
    }

    /** @param array<string, string> $expected */
    private function assertFileBinding(stdClass $binding, array $expected, string $label): void
    {
        $fields = get_object_vars($binding);
        if (count($fields) !== count($expected) || array_replace($expected, $fields) !== $expected) {
            throw new InvalidArgumentException("The permissions file does not match the {$label}.");
        }
    }

    /** @return array<array-key, list<array{name: string, version: string}>> */
    private function toolsByKey(): array
    {
        $toolsByKey = [];
        foreach ($this->registry as $tool) {
            $toolsByKey[$tool->actionKey][] = ['name' => $tool->name, 'version' => $tool->version];
            $key = $tool->actionKey;
            while (($separator = strrpos($key, '.')) !== false) {
                $key = substr($key, 0, $separator);
                $toolsByKey[$key] ??= [];
            }
        }
        ksort($toolsByKey, SORT_STRING);

        return $toolsByKey;
    }

    private function snapshot(Scope $scope, ResourceReference $resource, RuleSettings $settings): PermissionTreeSnapshot
    {
        $evaluate = $this->evaluator($scope, $resource, $settings);
        $toolsByKey = $this->toolsByKey();

        $children = [];
        foreach ($toolsByKey as $key => $tools) {
            $key = (string) $key;
            $separator = strrpos($key, '.');
            $parent = $separator === false ? '' : substr($key, 0, $separator);
            $children[$parent][] = $key;
        }

        return new PermissionTreeSnapshot($settings->revision, $settings->enabled, $this->nodes('', $settings, $evaluate, $toolsByKey, $children));
    }

    /** @return Closure(string): RuleEvaluation */
    private function evaluator(Scope $scope, ResourceReference $resource, RuleSettings $settings): Closure
    {
        if ($this->policy instanceof ResourceRules) {
            return $settings->evaluate(...);
        }

        $owner = $this->rules->managedOwner($scope, $resource);

        return fn (string $key): RuleEvaluation => $this->policy->evaluate($scope, $resource, $owner, $key);
    }

    /**
     * @param  Closure(string): RuleEvaluation  $evaluate
     * @param  array<array-key, list<array{name: string, version: string}>>  $toolsByKey
     * @param  array<array-key, list<string>>  $children
     * @return list<PermissionNode>
     */
    private function nodes(string $parent, RuleSettings $settings, Closure $evaluate, array $toolsByKey, array $children): array
    {
        $nodes = [];
        foreach ($children[$parent] ?? [] as $key) {
            $evaluation = $evaluate($key);
            $source = match (true) {
                ! $this->policy instanceof ResourceRules && $evaluation->matchedActionKey === null => PermissionSource::HOST_POLICY,
                $this->policy instanceof ResourceRules && ! $settings->enabled => PermissionSource::RESOURCE_OFF,
                $evaluation->matchedActionKey === null => PermissionSource::DEFAULT_DENY,
                $evaluation->matchedActionKey === $key => PermissionSource::EXPLICIT,
                default => PermissionSource::INHERITED,
            };
            $tools = $toolsByKey[$key];
            usort($tools, static fn (array $left, array $right): int => [$left['name'], $left['version']] <=> [$right['name'], $right['version']]);
            $nodes[] = new PermissionNode(
                $key,
                $settings->rules[$key] ?? null,
                $evaluation->verdict,
                $source,
                $evaluation->matchedActionKey,
                $evaluation->explanation,
                $tools,
                $this->nodes($key, $settings, $evaluate, $toolsByKey, $children),
            );
        }

        return $nodes;
    }
}
