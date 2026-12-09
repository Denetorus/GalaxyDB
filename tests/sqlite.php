<?php
declare(strict_types=1);

use Galaxy\DB\Adapter\SqliteAdapter;
use Galaxy\DB\ColumnSchema;
use Galaxy\DB\DataType;
use Galaxy\DB\Exception\ConstraintViolationException;
use Galaxy\DB\Exception\InvalidQueryException;
use Galaxy\DB\TableSchema;
use Galaxy\DBMigrationSqlite\GMigratorSqlite;

require $argv[1] ?? __DIR__ . '/autoload.php';
if (isset($argv[2])) {
    require $argv[2];
}

$directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'galaxy-db-sqlite-' . bin2hex(random_bytes(8));
mkdir($directory);
$migrations = $directory . '/migrations';
mkdir($migrations);
$schema = $directory . '/schema.json';
$database = $directory . '/jobs.sqlite';

function assertSameValue(mixed $expected, mixed $actual, string $label): void
{

    if ($expected !== $actual) {
        throw new RuntimeException('SQLite check failed: ' . $label);
    }
    echo 'PASS: ' . $label . PHP_EOL;

}

function assertException(string $type, callable $action): void
{

    try {
        $action();
    } catch (Throwable $error) {
        assertSameValue(true, $error instanceof $type, $type);
        return;
    }
    throw new RuntimeException('Expected exception: ' . $type);

}

file_put_contents($schema, <<<'JSON'
{
  "tables": {
    "projects": {
      "columns": {"id": {"type": "integer"}},
      "primaryKey": ["id"]
    },
    "jobs": {
      "columns": {
        "id": {"type": "integer", "generated": "sequence"},
        "project_id": {"type": "integer"},
        "state": {"type": "string", "default": "pending"},
        "active": {"type": "boolean"},
        "note": {"type": "string", "nullable": true},
        "payload": {"type": "json"},
        "digest": {"type": "binary"}
      },
      "primaryKey": ["id"],
      "foreignKeys": {
        "jobs_project_fk": {"columns": ["project_id"], "references": {"table": "projects", "columns": ["id"]}}
      },
      "checks": {"jobs_state_ck": {"column": "state", "operator": "in", "value": ["pending", "running"]}},
      "indexes": {"jobs_state_id": ["state", "id"]}
    }
  }
}
JSON);

$migrator = new GMigratorSqlite(new PDO('sqlite:' . $database), $migrations, $schema);
$migrator->createMigration('initial');
assertSameValue(true, $migrator->executeMigrations()[0]['applied'], 'Migration created the physical database');

$connection = new PDO('sqlite:' . $database);
$db = new SqliteAdapter($connection, [
    new TableSchema('projects', [new ColumnSchema('id', DataType::INTEGER)], ['id']),
    new TableSchema('jobs', [
        new ColumnSchema('id', DataType::INTEGER, generated: true),
        new ColumnSchema('project_id', DataType::INTEGER),
        new ColumnSchema('state', DataType::STRING, hasDefault: true),
        new ColumnSchema('active', DataType::BOOLEAN),
        new ColumnSchema('note', DataType::STRING, nullable: true),
        new ColumnSchema('payload', DataType::JSON),
        new ColumnSchema('digest', DataType::BINARY),
    ], ['id']),
]);

assertSameValue('main', $db->listSchemas()[0]->name, 'Main database announced');
assertSameValue(['projects', 'jobs'], array_column($db->listTables(), 'name'), 'Only configured tables listed');
assertSameValue(false, $db->hasTable('galaxy_migration_state'), 'Migration metadata stays outside application adapter');
$db->insertRow(['table' => 'projects', 'values' => ['id' => 1]]);
assertSameValue(1, $db->upsertRow(['table' => 'projects', 'key' => ['id' => 1], 'values' => []])->affectedRows,
    'Upsert used the declared primary key');
$values = ['project_id' => 1, 'active' => true, 'payload' => ['name' => 'test'], 'digest' => "\0\xff"];
$first = $db->insertRow(['table' => 'jobs', 'values' => $values]);
assertSameValue(1, $first->affectedRows, 'Insert affected one row');
assertSameValue(['id' => 1], $first->key, 'Insert returned generated key');
$db->insertRow(['table' => 'jobs', 'values' => ['note' => "O'Reilly"] + $values]);
assertException(ConstraintViolationException::class, fn () => $db->insertRow([
    'table' => 'jobs',
    'values' => ['project_id' => 999] + $values,
]));

$row = $db->findRowByPrimaryKey(['table' => 'jobs', 'key' => ['id' => 1]]);
assertSameValue('pending', $row['state'], 'Select returned the database default');
assertSameValue(true, $row['active'], 'Boolean round trip');
assertSameValue("\0\xff", $row['digest'], 'Binary round trip');
assertSameValue('test', $row['payload']->name, 'JSON round trip');
assertSameValue([['id' => 1]], $db->selectRows([
    'table' => 'jobs',
    'columns' => ['id'],
    'filter' => ['and' => [['active', '=', true], ['note', 'is_null']]],
    'orderBy' => [['id', 'desc']],
    'limit' => 1,
]), 'Projected select with nested filter and limit');
assertSameValue([['id' => 1]], $db->selectRows([
    'table' => 'jobs', 'columns' => ['id'], 'orderBy' => [['id', 'desc']], 'offset' => 1,
]), 'Offset without limit');
assertSameValue(1, $db->countRows(['table' => 'jobs', 'filter' => ['note', '=', "O'Reilly"]]), 'Quoted value bound');
assertSameValue(2, $db->countRows(['table' => 'jobs', 'filter' => ['digest', '=', "\0\xff"]]), 'BLOB filter bound');

$updated = $db->updateRows(['table' => 'jobs', 'values' => ['state' => 'running'], 'filter' => ['id', '=', 1]]);
assertSameValue([1, ['id' => 1]], [$updated->affectedRows, $updated->key], 'Update count and key');
assertSameValue(0, $db->updateRows([
    'table' => 'jobs', 'values' => ['state' => 'running'], 'filter' => ['and' => [['id', '=', 1], ['state', '=', 'pending']]],
])->affectedRows, 'Conditional update prevented a second claim');
assertException(InvalidQueryException::class, fn () => $db->deleteRows(['table' => 'jobs']));

assertException(ConstraintViolationException::class, fn () => $db->updateRows([
    'table' => 'jobs', 'values' => ['state' => 'invalid'], 'filter' => ['id', '=', 1],
]));
assertSameValue('running', $db->findRowByPrimaryKey(['table' => 'jobs', 'key' => ['id' => 1]])['state'],
    'CHECK IN rejected invalid state without changing the row');

$connection->beginTransaction();
assertSameValue(1, $db->deleteRowByPrimaryKey(['table' => 'jobs', 'key' => ['id' => 1]])->affectedRows, 'Delete by key');
$connection->rollBack();
assertSameValue(2, $db->countRows(['table' => 'jobs']), 'Caller transaction rollback preserved both rows');
$deleted = $db->deleteRows(['table' => 'jobs', 'filter' => ['id', 'in', [1, 2]]]);
assertSameValue([2, null], [$deleted->affectedRows, $deleted->key], 'Multi-row delete count');
assertSameValue(0, $db->countRows(['table' => 'jobs']), 'No rows after delete');

unset($db, $connection, $migrator);
foreach (new DirectoryIterator($migrations) as $file) {
    if (!$file->isDot()) {
        unlink($file->getPathname());
    }
}
rmdir($migrations);
unlink($database);
unlink($schema);
rmdir($directory);
