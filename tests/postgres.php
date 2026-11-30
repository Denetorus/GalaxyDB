<?php
declare(strict_types=1);

require $argv[1] ?? __DIR__ . '/autoload.php';

use Galaxy\DB\Adapter\PostgresAdapter;
use Galaxy\DB\ColumnSchema;
use Galaxy\DB\DataType;
use Galaxy\DB\Exception\ColumnNotFoundException;
use Galaxy\DB\Exception\ConstraintViolationException;
use Galaxy\DB\Exception\InvalidDataException;
use Galaxy\DB\Exception\InvalidQueryException;
use Galaxy\DB\Exception\TableNotFoundException;
use Galaxy\DB\Exception\UnsupportedOperationException;
use Galaxy\DB\TableSchema;
use Galaxy\DB\UniqueKey;

$dsn = getenv('GALAXY_DB_TEST_DSN') ?: '';
if (!preg_match('/\Apgsql:host=127\.0\.0\.1;port=[0-9]+;dbname=(galaxy_db_acceptance_[a-f0-9]+)\z/D', $dsn, $match)) {
    throw new RuntimeException('Use a dedicated loopback galaxy_db_acceptance_<hex> test database.');
}

$pdo = new PDO(
    $dsn,
    getenv('GALAXY_DB_TEST_USER') ?: '',
    getenv('GALAXY_DB_TEST_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);
if ($pdo->query('SELECT current_database()')->fetchColumn() !== $match[1]) {
    throw new RuntimeException('Unexpected database.');
}


$checks = 0;
function same(mixed $expected, mixed $actual): void
{
    global $checks;
    $checks++;
    if ($expected !== $actual) {
        throw new RuntimeException('PostgreSQL check failed: ' . $checks);
    }
}
function raises(string $class, Closure $action): void
{

    global $pdo;
    $pdo->exec('SAVEPOINT expected_error');
    try {
        $action();
    } catch (Throwable $error) {
        $pdo->exec('ROLLBACK TO SAVEPOINT expected_error');
        $pdo->exec('RELEASE SAVEPOINT expected_error');
        same(true, $error instanceof $class);
        return;
    }
    throw new RuntimeException('Expected exception: ' . $class);

}

$pdo->beginTransaction();
try {

    $schema = 'adapter_test_' . bin2hex(random_bytes(6));
    $pdo->exec('CREATE SCHEMA "' . $schema . '"');
    $pdo->exec('CREATE TABLE "' . $schema . '"."order" (
        id integer PRIMARY KEY, "user" text COLLATE "C" UNIQUE NOT NULL, enabled boolean NOT NULL,
        amount numeric NOT NULL, score double precision NOT NULL, extra jsonb, note text,
        "binary" bytea NOT NULL, date_value date, created timestamp with time zone DEFAULT CURRENT_TIMESTAMP,
        sequence bigserial NOT NULL, "odd""name" text
    )');
    $columns = [
        new ColumnSchema('id', DataType::INTEGER), new ColumnSchema('user', DataType::STRING),
        new ColumnSchema('enabled', DataType::BOOLEAN), new ColumnSchema('amount', DataType::DECIMAL),
        new ColumnSchema('score', DataType::FLOAT), new ColumnSchema('extra', DataType::JSON, nullable: true),
        new ColumnSchema('note', DataType::STRING, nullable: true), new ColumnSchema('binary', DataType::BINARY),
        new ColumnSchema('date_value', DataType::DATE, nullable: true),
        new ColumnSchema('created', DataType::DATETIME, hasDefault: true),
        new ColumnSchema('sequence', DataType::INTEGER, generated: true),
        new ColumnSchema('odd"name', DataType::STRING, nullable: true),
    ];
    $definition = new TableSchema('order', $columns, ['id'], [new UniqueKey(['user'])], $schema);
    $db = new PostgresAdapter($pdo, [$definition], $schema);
    same($schema, $db->getSourceDescription()->defaultSchema);
    same(true, $db->getSourceDescription()->operations['upsertRow']->supported);
    same($schema, $db->listSchemas()[0]->name);
    same('order', $db->listTables()[0]->name);
    same(true, $db->hasTable('order'));
    same(false, $db->hasTable('unconfigured'));
    same($definition, $db->getTableSchema('order'));

    $base = ['user' => 'alpha', 'enabled' => false, 'amount' => '12345678901234567890.12345',
        'score' => 1.5, 'extra' => ['nested' => ['x' => 1]], 'binary' => "\0\xffBinary",
        'date_value' => '2026-11-28', 'odd"name' => 'safe'];
    $written = $db->insertRow(['table' => 'order', 'values' => ['id' => 1, ...$base]]);
    same(1, $written->affectedRows);
    same(['id' => 1], $written->key);
    $row = $db->findRowByPrimaryKey(['table' => 'order', 'key' => ['id' => 1]]);
    same(false, $row['enabled']);
    same($base['amount'], $row['amount']);
    same(1.5, $row['score']);
    same(1, $row['extra']->nested->x);
    same(null, $row['note']);
    same($base['binary'], $row['binary']);
    same('2026-11-28', $row['date_value']);
    same(true, is_string($row['created']) && $row['sequence'] === 1);
    same('safe', $row['odd"name']);
    $second = ['id' => 2, ...array_replace($base, ['user' => 'beta', 'enabled' => true, 'note' => 'memo'])];
    same(1, $db->insertRow(['table' => 'order', 'values' => $second])->affectedRows);
    same(2, $db->countRows(['table' => 'order']));
    same(true, $db->hasMatchingRows(['table' => 'order', 'filter' => ['enabled', '=', true]]));
    same(false, $db->hasMatchingRows(['table' => 'order', 'filter' => ['id', '=', 999]]));
    same(null, $db->findRowByPrimaryKey(['table' => 'order', 'key' => ['id' => 999]]));
    same([], $db->selectRows(['table' => 'order', 'limit' => 0]));
    same(null, $db->selectRow(['table' => 'order', 'limit' => 0]));
    same([['id' => 1]], $db->selectRows(['table' => 'order', 'columns' => ['id'], 'orderBy' => [['id', 'desc']],
                'limit' => 1, 'offset' => 1]));
    same(1, $db->countRows(['table' => 'order', 'filter' => ['note', 'is_null']]));
    same(1, $db->countRows(['table' => 'order', 'filter' => ['note', 'is_not_null']]));
    foreach (['=' => 1, '!=' => 1, '<' => 0, '<=' => 1, '>' => 1, '>=' => 2] as $operator => $expected) {
        same($expected, $db->countRows(['table' => 'order', 'filter' => ['id', $operator, 1]]));
    }
    same(2, $db->countRows(['table' => 'order', 'filter' => ['id', 'in', [1, 2]]]));
    same(1, $db->countRows(['table' => 'order', 'filter' => ['id', 'not_in', [1]]]));
    same(0, $db->countRows(['table' => 'order', 'filter' => ['note', 'not_in', ['other', null]]]));
    same(1, $db->countRows(['table' => 'order', 'filter' => ['and' => [
                        ['id', '>=', 1], ['not' => ['or' => [['id', '=', 2], ['id', '=', 3]]]],
                    ]]]));
    same(0, $db->countRows(['table' => 'order', 'filter' => ['user', '=', "' OR TRUE --"]]));
    same(1, $db->updateRows(['table' => 'order', 'values' => ['enabled' => true], 'filter' => ['id', '=', 1]])->affectedRows);
    same(true, $db->findRowByPrimaryKey(['table' => 'order', 'key' => ['id' => 1]])['enabled']);
    same(
        1,
        $db->upsertRow(
            [
                'table' => 'order',
                'key' => [
                    'id' => 1
                ],
                'values' => [
                    ...$base,
                    'user' => 'changed'
                ]
            ]
        )->affectedRows
    );
    same('changed', $db->findRowByPrimaryKey(['table' => 'order', 'key' => ['id' => 1]])['user']);
    same(
        1,
        $db->upsertRow(
            [
                'table' => 'order',
                'key' => [
                    'id' => 3
                ],
                'values' => [
                    ...$base,
                    'user' => 'gamma'
                ]
            ]
        )->affectedRows
    );
    same(0, $db->deleteRowByPrimaryKey(['table' => 'order', 'key' => ['id' => 999]])->affectedRows);
    same(['id' => 3], $db->deleteRowByPrimaryKey(['table' => 'order', 'key' => ['id' => 3]])->key);
    same(0, $db->updateRows(['table' => 'order', 'values' => ['note' => 'x'], 'filter' => ['id', '=', 999]])->affectedRows);

    raises(ConstraintViolationException::class, fn () => $db->insertRow(['table' => 'order', 'values' => $second]));
    raises(InvalidQueryException::class, fn () => $db->deleteRows(['table' => 'order']));
    raises(InvalidQueryException::class, fn () => $db->updateRows(['table' => 'order', 'values' => ['note' => 'x']]));
    raises(ColumnNotFoundException::class, fn () => $db->selectRows(['table' => 'order', 'columns' => ['id; DROP TABLE x']]));
    raises(TableNotFoundException::class, fn () => $db->selectRows(['table' => 'order; DROP TABLE x']));
    raises(InvalidQueryException::class, fn () => $db->selectRows(['table' => 'order', 'filter' => ['id', '= 1 OR TRUE', 1]]));
    raises(InvalidQueryException::class, fn () => $db->selectRow(['table' => 'order', 'limit' => -1]));
    raises(InvalidQueryException::class, fn () => $db->selectRows(['table' => 'order', 'filter' => ['id', 'in', []]]));
    raises(
        UnsupportedOperationException::class,
        fn () => $db->selectRows(
            [
                'table' => 'order',
                'orderBy' => [
                    [
                        'extra',
                        'asc'
                    ]
                ]
            ]
        )
    );
    raises(InvalidDataException::class, fn () => $db->insertRow(['table' => 'order', 'values' => ['id' => 4]]));
    raises(InvalidDataException::class, fn () => $db->insertRow(['table' => 'order',
                'values' => ['id' => 4, ...$base, 'sequence' => 8]]));
    raises(InvalidDataException::class, fn () => $db->upsertRow(['table' => 'order', 'key' => ['id' => 4],
                'values' => ['id' => 5, ...$base]]));
    raises(InvalidDataException::class, fn () => $db->updateRows(['table' => 'order', 'values' => ['id' => 4],
                'filter' => ['all' => true]]));
    raises(InvalidDataException::class, fn () => $db->insertRow(['table' => 'order', 'values' => ['id' => 4, ...$base,
                    'date_value' => 'not-a-date']]));
    raises(InvalidDataException::class, fn () => $db->insertRow(['table' => 'order', 'values' => ['id' => 4, ...$base,
                    'enabled' => 'true']]));
    same(2, $db->deleteRows(['table' => 'order', 'filter' => ['all' => true]])->affectedRows);
    same(0, $db->countRows(['table' => 'order']));
    same(true, $pdo->inTransaction());
    echo 'PASS ' . $checks . " PostgreSQL adapter checks\n";

} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}
