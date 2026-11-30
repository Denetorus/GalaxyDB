<?php
declare(strict_types=1);

use Galaxy\DB\Adapter\JsonAdapter;
use Galaxy\DB\ColumnSchema;
use Galaxy\DB\DataType;
use Galaxy\DB\TableSchema;

$autoload = $argv[1] ?? dirname(__DIR__) . '/vendor/autoload.php';
if (!is_file($autoload)) {
    throw new RuntimeException('Supply a Composer autoload file, or run with tests/autoload.php for this local example.');
}
require $autoload;

$db = new JsonAdapter([
    [
        'file' => dirname(__DIR__) . '/tests/fixtures/employees.json',
        'schema' => new TableSchema('employees', [
            new ColumnSchema('id', DataType::STRING),
            new ColumnSchema('name', DataType::STRING, nullable: true),
            new ColumnSchema('gross', DataType::INTEGER),
        ], primaryKey: ['id']),
    ],
]);

$rows = $db->selectRows([
    'table' => 'employees',
    'columns' => ['id', 'name', 'gross'],
    'filter' => ['gross', '>', 0],
    'orderBy' => [['gross', 'desc']],
    'limit' => 2,
]);
echo json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
