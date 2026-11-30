# GalaxyDB

GalaxyDB читает и изменяет табличные данные через единый PHP-интерфейс. Вы задаёте структуру таблиц и передаёте запросы обычными массивами. Для локальных данных можно использовать JSON, для PostgreSQL — адаптер с уже открытым PDO-подключением.

[English](README.md) · [ADR‑001](docs/adr/ADR-001-GalaxyDB.ru.md)

## Первый запрос к JSON

Нужен PHP 8.4 или новее. В своём проекте установите версию 0.1.0 из [Packagist](https://packagist.org/packages/denetorus/galaxy-db) командой `composer require denetorus/galaxy-db:0.1.0`. Затем создайте рядом с `vendor/` файл `employees.json` с тестовыми данными.

~~~json
[
  {"id": 1, "name": "Alex", "gross": 10000},
  {"id": 2, "name": "Anna", "gross": 8000}
]
~~~

Сохраните следующий код в `demo.php` рядом с `employees.json` и запустите `php demo.php`.

~~~php
<?php
declare(strict_types=1);

use Galaxy\DB\Adapter\JsonAdapter;
use Galaxy\DB\ColumnSchema;
use Galaxy\DB\DataType;
use Galaxy\DB\TableSchema;

require __DIR__ . '/vendor/autoload.php';

$db = new JsonAdapter([
    [
        'file' => __DIR__ . '/employees.json',
        'schema' => new TableSchema('employees', [
            new ColumnSchema('id', DataType::INTEGER),
            new ColumnSchema('name', DataType::STRING),
            new ColumnSchema('gross', DataType::INTEGER),
        ], primaryKey: ['id']),
    ],
]);

$rows = $db->selectRows([
    'table' => 'employees',
    'columns' => ['name', 'gross'],
    'filter' => ['gross', '>', 9000],
    'orderBy' => [['gross', 'desc'], ['id', 'asc']],
    'limit' => 1,
]);

foreach ($rows as $row) {
    echo $row['name'], ': ', $row['gross'], PHP_EOL;
}
~~~

Результат — `Alex: 10000`. Запрос отбирает строки с суммой больше 9000, сортирует их и возвращает имя и сумму первой строки. `id` служит дополнительным ключом сортировки для стабильного порядка при одинаковой сумме.

## Добавить, изменить и удалить строку

Следующий пример продолжает работу с тем же `$db` на тестовом файле.

~~~php
$db->insertRow([
    'table' => 'employees',
    'values' => ['id' => 3, 'name' => 'Sam', 'gross' => 8500],
]);

$result = $db->updateRows([
    'table' => 'employees',
    'filter' => ['id', '=', 3],
    'values' => ['gross' => 9500],
]);

$row = $db->findRowByPrimaryKey([
    'table' => 'employees',
    'key' => ['id' => 3],
]);

$db->deleteRowByPrimaryKey([
    'table' => 'employees',
    'key' => ['id' => 3],
]);
~~~

После обновления `$result->affectedRows` равен `1`, а `$row['gross']` — `9500`. Операции по первичному ключу принимают значения всех его столбцов в `key`. Для `updateRows()` и `deleteRows()` передавайте фильтр. Чтобы намеренно обработать все строки, задайте `'filter' => ['all' => true]`.

## Выбрать адаптер

| Источник | Что подготовить | Что учитывать |
|---|---|---|
| JSON | Файл с массивом объектов и `TableSchema` для каждой таблицы. | Файл читается целиком. Запись использует блокировку, которую должны соблюдать все клиенты. Ошибка ввода-вывода во время записи может оставить неполный файл. `upsertRow()` недоступен. |
| PostgreSQL | `pdo_pgsql`, открытое PDO-подключение и описание существующих таблиц. | Доступен атомарный `upsertRow()` по первичному ключу. Внешняя транзакция остаётся под управлением вызывающего кода. [Настройка PostgreSQL](POSTGRES.ru.md) |

## Справочник

`selectRow()` возвращает первую строку или `null`. `hasMatchingRows()` и `countRows()` проверяют наличие и число строк по фильтру. `listSchemas()` и `listTables()` возвращают ссылки на схемы и таблицы. Полное описание таблицы даёт `getTableSchema()`, возможности адаптера — `getSourceDescription()`.

Условия записываются как `['gross', '>=', 9000]`, списки значений — как `['id', 'in', [1, 3]]`. Для проверки `null` используйте `['name', 'is_null']`. Группы условий задаются через `and`, `or` и `not`. Обработка идёт в порядке фильтр → сортировка → смещение и предел → выбор столбцов. При `limit: 0` результат пуст. Для предсказуемой пагинации задавайте сортировку с уникальным последним ключом.

Типы значений проверяются строго. Точные десятичные числа передаются строками. Для JSON-адаптера данные должны быть в UTF‑8, пропущенное допускающее `null` поле читается как `null`. Типы даты и времени, генерация и значения по умолчанию для этого адаптера недоступны. Объединения таблиц и произвольный SQL выходят за рамки API запросов.

Локальные проверки: `php tests/run.php` и `php examples/select.php tests/autoload.php`.
