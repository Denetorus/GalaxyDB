<?php
declare(strict_types=1);
namespace Galaxy\DB\Adapter;

use InvalidArgumentException;
use Closure;
use JsonException;
use stdClass;

use Galaxy\DB\{
    GalaxyDBInterface,
    SourceDescription,
    OperationSupport,
    SchemaReference,
    TableReference,
    TableSchema,
    DataType,
    WriteResult
};
use Galaxy\DB\Internal\QueryEngine;
use Galaxy\DB\Exception\{
    UnsupportedOperationException,
    SourceUnavailableException,
    TableNotFoundException,
    InvalidQueryException,
    InvalidDataException
};

class JsonAdapter implements GalaxyDBInterface
{

    /** @var array<string,array{file:string,schema:TableSchema}> */
    private array $tables=[];

    /** Each configured file contains a JSON list of objects. @param list<array{file:string,schema:TableSchema}> $tables */
    public function __construct(array $tables)
    {

        if(!array_is_list($tables)) {
            throw new InvalidArgumentException('Expected a table configuration list.');
        }
        foreach($tables as $table) {

            if(!is_array($table)||array_diff(array_keys($table),['file','schema'])!==[]
                ||!isset($table[
                        'file'
                    ],$table[
                        'schema'
                    ])
                ||!is_string(
                    $table[
                        'file'
                    ]
                )
                ||$table[
                    'file'
                ]===''
                ||str_contains(
                    $table[
                        'file'
                    ],
                    "\0"
                )
                ||!$table['schema'] instanceof TableSchema) {
                throw new InvalidArgumentException('Invalid JSON table configuration.');
            }

            $schema=$table['schema'];
            foreach($schema->columns as $column) {
                if(in_array($column->type,[DataType::DATE,DataType::DATETIME],true)||$column->generated||$column->hasDefault) {
                    throw new UnsupportedOperationException(
                        'Dates, generated columns and defaults are not supported by this JSON adapter yet.'
                    );
                }
            }

            $keys=[...array_map(static fn($key)=>$key->columns,$schema->uniqueKeys),$schema->primaryKey];
            foreach($keys as $key) {
                foreach($key as $name) {
                    if($schema->getColumnSchema($name)->type===DataType::JSON) {
                        throw new UnsupportedOperationException('JSON columns cannot be keys.');
                    }
                }
            }

            $id=$this->id($schema->table,$schema->schema);
            if(isset($this->tables[$id])) {
                throw new InvalidArgumentException('Duplicate configured table.');
            }
            $this->tables[$id]=$table;

        }

    }

    public function getSourceDescription(): SourceDescription
    {

        $operations=[];
        foreach([
                'getSourceDescription',
                'listSchemas',
                'listTables',
                'hasTable',
                'getTableSchema',
                'selectRows',
                'selectRow',
                'findRowByPrimaryKey',
                'hasMatchingRows',
                'countRows',
                'insertRow',
                'updateRows',
                'deleteRows',
                'deleteRowByPrimaryKey'
            ] as $operation) {
            $operations[$operation]=new OperationSupport(true);
        }
        $operations['upsertRow']=new OperationSupport(false,['Atomic upsert is not implemented.']);
        return new SourceDescription(
            'GalaxyDB JSON',
            'Tabular access to explicitly configured local JSON files.',
            null,
            $operations,
            [
                'Files must already exist and contain a JSON list of objects. Schema is supplied explicitly.',
                'The whole file is read into memory; there is no streaming, transaction API or crash-safe write rollback.',
                'Cooperative file locking only: all writers must respect the same file locks.',
                'Date/datetime, generated columns and defaults are unsupported.',
                'String comparison is bytewise and case-sensitive. JSON comparisons and sorting are unsupported.',
                'JSON files require UTF-8 strings; binary values containing invalid UTF-8 cannot be written.',
                'Integers outside PHP range are rejected. Decimal values are plain decimal strings without exponents.',
                'Missing nullable fields become null; missing nonnullable fields are errors.',
            ]
        );

    }

    public function listSchemas(): array
    {

        $schemas=[];
        foreach($this->tables as $table) {
            $name=$table['schema']->schema;
            if($name!==null&&!in_array($name,$schemas,true)) {
                $schemas[]=$name;
            }
        }
        return array_map(static fn(string $name)=>new SchemaReference($name),$schemas);

    }

    public function listTables(?string $schema=null): array
    {

        $result=[];
        foreach($this->tables as $table) {
            $definition=$table['schema'];
            if($definition->schema===$schema&&$this->hasTable($definition->table,$schema)) {
                $result[]=new TableReference($definition->table,$schema);
            }
        }
        return $result;

    }

    public function hasTable(string $table,?string $schema=null): bool
    {

        $this->identifiers($table,$schema);
        $definition=$this->tables[$this->id($table,$schema)]??null;
        if($definition===null) {
            return false;
        }

        $file=$definition['file'];
        if(!is_file($file)) {
            if(is_dir($file)||(is_dir(dirname($file))&&!is_readable(dirname($file)))) {
                throw new SourceUnavailableException('Configured table is inaccessible.');
            }
            return false;
        }

        $handle=@fopen($file,'rb');
        if($handle===false) {
            throw new SourceUnavailableException('Configured table is inaccessible.');
        }
        fclose($handle);
        return true;

    }

    public function getTableSchema(string $table,?string $schema=null): TableSchema
    {
        return $this->table($table,$schema)['schema'];
    }

    public function selectRows(array $query): iterable
    {
        [$table,$engine,$query]=$this->prepare('select',$query);
        return $engine->select($this->read($table,$engine),$query);
    }

    public function selectRow(array $query): ?array
    {
        [$table,$engine,$query]=$this->prepare('selectOne',$query);
        $query['limit']=$query['limit']===0?0:1;
        return $engine->select($this->read($table,$engine),$query)[0]??null;
    }

    public function findRowByPrimaryKey(array $query): ?array
    {

        [$table,$engine,$query]=$this->prepare('findByKey',$query);
        $filter=$engine->buildPrimaryKeyFilter($query['key']);
        foreach($this->read($table,$engine) as $row) {
            if($engine->matches($row,$filter)===true) {
                return $row;
            }
        }
        return null;

    }

    public function hasMatchingRows(array $query): bool
    {

        [$table,$engine,$query]=$this->prepare('exists',$query);
        foreach($this->read($table,$engine) as $row) {
            if($engine->matches($row,$query['filter']??null)===true) {
                return true;
            }
        }
        return false;

    }

    public function countRows(array $query): int
    {

        [$table,$engine,$query]=$this->prepare('count',$query);
        return count(
            array_filter(
                $this->read(
                    $table,
                    $engine
                ),
                static fn(array $row)=>$engine->matches(
                    $row,
                    $query[
                        'filter'
                    ]??null
                )===true
            )
        );

    }

    public function insertRow(array $query): WriteResult {
        return $this->write('insert',$query);
    }

    public function updateRows(array $query): WriteResult {
        return $this->write('update',$query);
    }

    public function deleteRows(array $query): WriteResult {
        return $this->write('delete',$query);
    }

    public function deleteRowByPrimaryKey(array $query): WriteResult {
        return $this->write('deleteByKey',$query);
    }

    public function upsertRow(array $query): WriteResult
    {
        throw new UnsupportedOperationException('Atomic upsert is unsupported by this JSON adapter.');
    }

    private function write(string $operation,array $query): WriteResult
    {

        [$table,$engine,$query]=$this->prepare($operation,$query);
        return $this->locked(
            $table,
            true,
            function($handle)use($operation,$engine,$query):WriteResult {

                $rows=$this->decode($handle,$engine);
                $affected=0;$key=null;$next=[];
                if($operation==='insert') {
                    $row=$engine->row($query['values']);
                    $next=[...$rows,$row];$affected=1;$key=$engine->getPrimaryKeyValues($row);
                } else {

                    $filter=$operation==='deleteByKey'?$engine->buildPrimaryKeyFilter($query['key']):$query['filter'];
                    foreach($rows as $row) {

                        if($engine->matches($row,$filter)===true) {
                            ++$affected;
                            if($operation==='update') {
                                $next[]=$engine->row(array_replace($row,$query['values']));
                            }
                        } else {
                            $next[]=$row;
                        }

                    }
                    if($operation==='deleteByKey') {
                        $key=$query['key'];
                    }

                }
                $engine->validateRowConstraints($next);
                if($affected===0) {
                    return new WriteResult(0,$key);
                }

                try {

                    $json=json_encode(
                        array_map(
                            static fn(array $row)=>(object)$row,
                            $next
                        ),
                        JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION|JSON_THROW_ON_ERROR
                    )."\n";

                } catch(JsonException $error) {
                    throw new InvalidDataException('Values cannot be encoded as JSON.',0,$error);
                }

                if(!rewind($handle)) {
                    throw new SourceUnavailableException('Cannot position JSON table for writing.');
                }

                $offset=0;$length=strlen($json);
                while($offset<$length) {
                    $written=@fwrite($handle,substr($json,$offset));
                    if($written===false||$written===0) {
                        throw new SourceUnavailableException('JSON write failed; file contents may be incomplete.');
                    }

                    $offset+=$written;
                }
                if(!@ftruncate($handle,$length)||!@fflush($handle)) {
                    throw new SourceUnavailableException('JSON write finalization failed; file contents may be incomplete.');
                }
                return new WriteResult($affected,$key);

            }
        );

    }

    private function prepare(string $operation,array $query): array
    {

        if(!isset($query['table'])||!is_string($query['table'])||(isset($query['schema'])&&!is_string($query['schema']))) {
            throw new InvalidQueryException('A table name and optional schema string are required.');
        }

        $table=$this->table($query['table'],$query['schema']??null);
        $engine=new QueryEngine($table['schema']);
        return [$table,$engine,$engine->validateQuery($operation,$query)];

    }

    private function identifiers(string $table,?string $schema): void
    {
        if($table===''||$schema===''||str_contains($table,"\0")||($schema!==null&&str_contains($schema,"\0"))) {
            throw new InvalidQueryException('Invalid table or schema identifier.');
        }
    }

    private function id(string $table,?string $schema): string
    {
        return serialize([$schema,$table]);
    }

    private function table(string $table,?string $schema): array
    {
        if(!$this->hasTable($table,$schema)) {
            throw new TableNotFoundException('Table not found: '.$table);
        }
        return $this->tables[$this->id($table,$schema)];
    }

    private function read(array $table,QueryEngine $engine): array
    {
        return $this->locked($table,false,fn($handle)=>$this->decode($handle,$engine));
    }

    private function locked(array $table,bool $write,Closure $action): mixed
    {

        $handle=@fopen($table['file'],$write?'r+b':'rb');
        if($handle===false) {
            throw new SourceUnavailableException('Cannot open JSON table.');
        }

        try {
            if(!flock($handle,$write?LOCK_EX:LOCK_SH)) {
                throw new SourceUnavailableException('Cannot lock JSON table.');
            }
            return $action($handle);
        } finally {
            flock($handle,LOCK_UN);
            fclose($handle);
        }

    }

    private function decode($handle,QueryEngine $engine): array
    {

        $contents=stream_get_contents($handle);
        if($contents===false) {
            throw new SourceUnavailableException('Cannot read JSON table.');
        }

        try {
            $data=json_decode($contents,false,512,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING);
        }
        catch(JsonException $error) {
            throw new InvalidDataException('Invalid JSON source.',0,$error);
        }

        if(!is_array($data)) {
            throw new InvalidDataException('A JSON list of objects is required.');
        }

        $rows=[];
        foreach($data as $row) {
            if(!$row instanceof stdClass) {
                throw new InvalidDataException('Each JSON row must be an object.');
            }

            $rows[]=$engine->row(get_object_vars($row));
        }
        $engine->validateRowConstraints($rows);
        return $rows;

    }

}
