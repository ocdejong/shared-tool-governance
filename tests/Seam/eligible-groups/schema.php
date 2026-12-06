<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Schema;

require __DIR__.'/vendor/autoload.php';

$app = require __DIR__.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$schema = [];
foreach (Schema::getTables(Schema::getCurrentSchemaName()) as $table) {
    $name = $table['name'];
    if (! str_starts_with($name, 'governance_')) {
        continue;
    }

    $qualified = $table['schema_qualified_name'];
    $indexes = array_column(Schema::getIndexes($qualified), null, 'name');
    $foreignKeys = Schema::getForeignKeys($qualified);
    foreach ($foreignKeys as &$foreignKey) {
        if ($foreignKey['foreign_schema'] === $table['schema']) {
            $foreignKey['foreign_schema'] = null;
        }
    }
    unset($foreignKey);

    ksort($indexes);
    sort($foreignKeys);
    $schema[$name] = [
        'columns' => Schema::getColumns($qualified),
        'indexes' => $indexes,
        'foreign_keys' => $foreignKeys,
    ];
}
ksort($schema);
echo json_encode($schema, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
