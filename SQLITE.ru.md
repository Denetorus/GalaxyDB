# Адаптер SQLite

[English](SQLITE.md) · [Руководство GalaxyDB](README.ru.md)

`Galaxy\DB\Adapter\SqliteAdapter` реализует `GalaxyDBInterface` через `pdo_sqlite`.
Для `RETURNING` нужна SQLite 3.35.0 или новее. Для работы с файлами через JSON-адаптер это расширение не требуется.

## Подключение и первая запись

Создайте таблицу в отдельной тестовой базе `events.sqlite`.

~~~sql
CREATE TABLE main.events (
    id INTEGER PRIMARY KEY,
    data TEXT NOT NULL
);
~~~

Подключите автозагрузчик проекта и запустите пример из каталога, где лежит файл SQLite.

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

SQLite присваивает `INTEGER PRIMARY KEY`, когда вставка не указывает его. Адаптер возвращает ключ в `$written->key`.
Поле `data` прочитанной строки декодируется в объект. Значение `$row['data']->key` равно `'value'`.

## Подключение и запись

Передайте открытое подключение PDO SQLite и список объектов `TableSchema`. Адаптер работает с явно описанными таблицами базы `main`. Имя схемы можно опустить или явно указать `main`. Типы, допустимость NULL, значения по умолчанию, генерируемые столбцы и первичные ключи должны соответствовать физической таблице. Подготовьте её своим DDL или мигратором до начала работы с адаптером.

Создавайте адаптер до открытия транзакции. Он включает режим исключений PDO и проверку внешних ключей SQLite. Если проверку включить не удалось, конструктор отклоняет подключение. Каждое изменение выполняется одним SQL-выражением. Внешней транзакцией управляет вызывающий код.

`upsertRow()` использует объявленный первичный ключ для `ON CONFLICT`. Передайте полный ключ и значения, необходимые для корректной вставки. При вставке можно опустить генерируемые столбцы и столбцы с признаком `hasDefault`. Для обновления и удаления требуется фильтр или явный параметр `['all' => true]`. Адаптер привязывает значения как параметры и проверяет идентификаторы по описаниям таблиц. Для операций с данными используйте API запросов в виде массивов.

## Типы, фильтры и ошибки

- Целые числа должны помещаться в PHP `int`, числа с плавающей точкой должны быть конечными. Логические значения возвращаются как `bool`. Для двоичных данных используйте столбец `BLOB`. Чтение возвращает двоичную строку PHP.
- JSON записывается как текст. При чтении объекты возвращаются как `stdClass`, массивы как массивы, скаляры как соответствующие значения PHP. При записи PHP `null` означает SQL `NULL`. Фильтрация и сортировка по JSON не поддерживаются.
- Храните даты и время в текстовых столбцах. Адаптер передаёт строки без преобразования. Десятичные значения API принимает и возвращает строками, а точность хранения зависит от affinity столбца. Чтобы сохранить исходную десятичную строку, используйте affinity `TEXT`.
- Сравнение и сортировка строк используют SQLite `BINARY`. Результаты чтения буферизуются. Для определённого порядка явно укажите `orderBy`.
- Нарушение ограничения SQLite преобразуется в `ConstraintViolationException`, отклонённое значение — в `InvalidDataException`, ошибка SQL или описания таблицы — в `InvalidQueryException`. Прочие ошибки БД преобразуются в `SourceUnavailableException`.

## Интеграционный тест

Запустите команду из корня GalaxyDB. Передайте Composer-автозагрузчик с установленным пакетом `denetorus/galaxy-db-migration-sqlite`. Тест создаёт временную файловую базу SQLite.

~~~text
php tests/sqlite.php tests/autoload.php <migration-autoload.php>
~~~

[SQLite RETURNING](https://www.sqlite.org/lang_returning.html) · [Драйвер PDO SQLite](https://www.php.net/manual/en/ref.pdo-sqlite.php)
