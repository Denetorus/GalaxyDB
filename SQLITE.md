# SQLite adapter

[Русский](SQLITE.ru.md) · [GalaxyDB guide](README.md)

`Galaxy\DB\Adapter\SqliteAdapter` implements `GalaxyDBInterface` using `pdo_sqlite`.
The adapter requires SQLite 3.35.0 or later for `RETURNING`. Consumers of the JSON adapter can use GalaxyDB without PDO SQLite.

## Connect and insert a row

Create the table in a separate test database named `events.sqlite`.

~~~sql
CREATE TABLE main.events (
    id INTEGER PRIMARY KEY,
    data TEXT NOT NULL
);
~~~

After loading the project's autoloader, run this example from the directory containing the SQLite file.

~~~php
use Galaxy\DB\Adapter\SqliteAdapter;
use Galaxy\DB\ColumnSchema;
use Galaxy\DB\DataType;
use Galaxy\DB\TableSchema;

$pdo = new PDO('sqlite:' . __DIR__ . '/events.sqlite');
$adapter = new SqliteAdapter($pdo, [
    new TableSchema('events', [
        new ColumnSchema('id', DataType::INTEGER, generated: true),
        new ColumnSchema('data', DataType::JSON),
    ], ['id']),
]);

$written = $adapter->insertRow(['table' => 'events', 'values' => ['data' => ['key' => 'value']]]);
$row = $adapter->findRowByPrimaryKey(['table' => 'events', 'key' => $written->key]);
~~~

SQLite assigns the `INTEGER PRIMARY KEY` when the insert omits it. The adapter returns that key in `$written->key`.
The row's `data` value is decoded as an object, so `$row['data']->key` is `'value'`.

## Connection and writes

Pass an open PDO SQLite connection and a list of `TableSchema` objects. The adapter works with explicitly configured tables in `main`. Omit the schema name or use `main` explicitly. Column types, nullability, defaults, generated columns and primary keys must match the actual table. Prepare tables with your own DDL or a schema migrator before using the adapter.

Construct the adapter before starting a transaction. It selects PDO exception mode, enables SQLite foreign-key enforcement and rejects a connection if it cannot verify that enforcement is active. Each write uses one SQL statement. The caller manages any enclosing PDO transaction.

`upsertRow()` uses the declared primary key for `ON CONFLICT`. Supply the full key and the values needed for a valid insert. Inserts may omit generated columns and columns marked `hasDefault`. Updates and deletes require a filter or explicit `['all' => true]`. The adapter binds values as parameters and checks identifiers against configured metadata. Use the array query API for data operations.

## Types, filters and errors

- PHP integers must fit in `int`, floats must be finite, and booleans are returned as `bool`. Use a `BLOB` column for binary data. Reads return binary PHP strings.
- JSON is written as encoded text. Reads decode JSON objects as `stdClass`, arrays as arrays and scalars as their corresponding PHP values. PHP `null` represents SQL `NULL` for writes. JSON filtering and sorting are unsupported.
- Use text columns for dates and date-times. The adapter passes the strings through. For decimals the API accepts and returns strings, while SQLite column affinity determines physical precision. Use `TEXT` affinity to preserve the exact decimal string.
- Text comparisons and ordering use SQLite `BINARY` collation. Reads are buffered. Specify an explicit `orderBy` for deterministic ordering.
- SQLite constraint errors map to `ConstraintViolationException`. Rejected values map to `InvalidDataException`, SQL or table-definition errors to `InvalidQueryException`, and other database failures to `SourceUnavailableException`.

## Integration test

Run the following command from the GalaxyDB package root. The supplied Composer autoloader must include the published `denetorus/galaxy-db-migration-sqlite` package. The test creates a temporary file-backed SQLite database.

~~~text
php tests/sqlite.php tests/autoload.php <migration-autoload.php>
~~~

[SQLite RETURNING](https://www.sqlite.org/lang_returning.html) · [PDO SQLite driver](https://www.php.net/manual/en/ref.pdo-sqlite.php)
