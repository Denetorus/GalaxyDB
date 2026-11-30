<?php
declare(strict_types=1);
namespace Galaxy\DB\Internal;

use stdClass;

use Galaxy\DB\{TableSchema,ColumnSchema,DataType,UniqueKey};
use Galaxy\DB\Exception\{InvalidQueryException,InvalidDataException,ConstraintViolationException,UnsupportedOperationException};

final class QueryEngine
{

    public function __construct(private readonly TableSchema $schema) {
    }

    public function validateQuery(string $operation, array $query): array
    {

        $extra=match($operation) {

            'select','selectOne'=>['columns','filter','orderBy','limit','offset'],
            'exists','count'=>['filter'],
            'findByKey','deleteByKey'=>['key'],
            'insert'=>['values'],
            'update'=>['values','filter'],
            'delete'=>['filter'],
            'upsert'=>['key','values'],

        };
        foreach($query as $key=>$value) {
            if(!is_string($key)||!in_array($key,['table','schema',...$extra],true)) {
                throw new InvalidQueryException('Unknown query field.');
            }
        }
        if(in_array($operation,['update','delete'],true) && (!isset($query['filter'])||!is_array($query['filter']))) {
            throw new InvalidQueryException('A write filter is required; use ["all"=>true] explicitly.');
        }
        if(array_key_exists('filter',$query)&&$query['filter']!==null) {
            if(!is_array($query['filter'])) {
                throw new InvalidQueryException('Filter must be an array.');
            }

            $this->filter($query['filter']);
        }

        if(in_array($operation,['select','selectOne'],true)) {

            $query+=['columns'=>null,'orderBy'=>[],'limit'=>null,'offset'=>0,'filter'=>null];
            if($query['columns']!==null) {

                if(!is_array($query['columns'])||!array_is_list($query['columns'])||$query['columns']===[]) {
                    throw new InvalidQueryException('Expected a nonempty column list.');
                }
                foreach($query['columns'] as $column) {
                    $this->column($column);
                }
                if(count(array_unique($query['columns']))!==count($query['columns'])) {
                    throw new InvalidQueryException('Duplicate selected column.');
                }

            }
            if(!is_array($query['orderBy'])||!array_is_list($query['orderBy'])) {
                throw new InvalidQueryException('Invalid sort list.');
            }
            foreach($query['orderBy'] as $sort) {

                if(!is_array($sort)||!array_is_list($sort)||!in_array(count($sort),[2,3],true)) {
                    throw new InvalidQueryException('Invalid sort entry.');
                }

                $column=$this->column($sort[0]);
                if($column->type===DataType::JSON) {
                    throw new UnsupportedOperationException('Sorting JSON values is unsupported.');
                }

                if(!in_array($sort[1],['asc','desc'],true)||!in_array($sort[2]??'last',['first','last'],true)) {
                    throw new InvalidQueryException('Invalid sort direction or null order.');
                }

            }
            if(($query[
                        'limit'
                    ]!==null
                    &&(!is_int(
                            $query[
                                'limit'
                            ]
                        )
                        ||$query[
                            'limit'
                        ]<0))
                ||!is_int(
                    $query[
                        'offset'
                    ]
                )
                ||$query[
                    'offset'
                ]<0) {
                throw new InvalidQueryException('Limit and offset must be nonnegative integers.');
            }

        }
        if(in_array($operation,['insert','update','upsert'],true)) {

            if(!isset($query['values'])||!is_array($query['values'])) {
                throw new InvalidDataException('Values must be a field map.');
            }
            if($operation==='update' && $query['values']===[]) {
                throw new InvalidDataException('An update must supply at least one field.');
            }
            foreach($query['values'] as $name=>$value) {
                $column=$this->column($name);
                if($operation==='update'&&in_array($name,$this->schema->primaryKey,true)) {
                    throw new InvalidDataException('Primary key updates are forbidden.');
                }
                $this->validateColumnValue($column,$value);
            }

        }
        if(in_array($operation,['findByKey','deleteByKey','upsert'],true)) {

            if($this->schema->primaryKey===[] || !isset($query['key'])||!is_array($query['key'])) {
                throw new InvalidQueryException('A full primary key is required.');
            }

            $names=array_keys($query['key']);
            $expected=$this->schema->primaryKey;
            sort($names);
            sort($expected);
            if($names!==$expected) {
                throw new InvalidQueryException('Primary key fields must match exactly.');
            }

            foreach($query['key'] as $name=>$value) {
                $this->validateColumnValue($this->column($name),$value);
            }

        }
        return $query;

    }

    private function column(mixed $name): ColumnSchema
    {
        if(!is_string($name)||$name==='') {
            throw new InvalidQueryException('Column identifiers must be nonempty strings.');
        }
        return $this->schema->getColumnSchema($name);
    }

    private function filter(array $filter,int $depth=0): void
    {

        if($depth>64) {
            throw new InvalidQueryException('Filter nesting is too deep.');
        }

        if(!array_is_list($filter)) {

            if(count($filter)!==1) {
                throw new InvalidQueryException('A logical filter has one operator.');
            }

            $operator=array_key_first($filter);
            $children=$filter[$operator];
            if($operator==='all'&&$children===true) {
                return;
            }
            if($operator==='not'&&is_array($children)) {
                $this->filter($children,$depth+1);
                return;
            }
            if(in_array($operator,['and','or'],true)&&is_array($children)&&array_is_list($children)&&$children!==[]) {

                foreach($children as $child) {
                    if(!is_array($child)) {
                        throw new InvalidQueryException('Invalid filter child.');
                    }

                    $this->filter($child,$depth+1);
                }
                return;

            }
            throw new InvalidQueryException('Invalid logical filter.');

        }
        if(!in_array(count($filter),[2,3],true)) {
            throw new InvalidQueryException('Expected [column, operator, value].');
        }

        $column=$this->column($filter[0]);
        $operator=$filter[1];
        if(in_array($operator,['is_null','is_not_null'],true)) {
            if(count($filter)!==2) {
                throw new InvalidQueryException('Null operators take no value.');
            }
            return;
        }
        if(count($filter)!==3||!in_array($operator,['=','!=','<','<=','>','>=','in','not_in'],true)) {
            throw new InvalidQueryException('Unknown comparison operator.');
        }

        if($column->type===DataType::JSON) {
            throw new UnsupportedOperationException('JSON comparisons are unsupported.');
        }

        $values=in_array($operator,['in','not_in'],true)?$filter[2]:[$filter[2]];
        if(!is_array($values)||!array_is_list($values)||$values===[]) {
            throw new InvalidQueryException('IN requires a nonempty value list.');
        }
        foreach($values as $value) {

            if($value===null && !in_array($operator,['in','not_in'],true)) {
                throw new InvalidQueryException('Use is_null/is_not_null for null.');
            }

            try {
                $this->validateColumnValue($column,$value);
            } catch(InvalidDataException $error) {
                throw new InvalidQueryException('Invalid comparison value.',0,$error);
            }

        }

    }

    public function validateColumnValue(ColumnSchema $column,mixed $value): void
    {

        if($value===null) {
            if($column->nullable) {
                return;
            }
            throw new InvalidDataException('Null is forbidden for column: '.$column->name);
        }

        $valid=match($column->type) {

            DataType::BOOLEAN=>is_bool($value),
            DataType::INTEGER=>is_int($value),
            DataType::FLOAT=>is_float($value)&&is_finite($value),
            DataType::DECIMAL=>is_string($value)&&preg_match('/^-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?$/D',$value)===1,
            DataType::STRING,DataType::BINARY=>is_string($value),
            DataType::JSON=>$this->jsonValue($value),
            default=>throw new UnsupportedOperationException('This JSON adapter does not yet support date/datetime columns.'),

        };
        if(!$valid) {
            throw new InvalidDataException('Invalid type for column: '.$column->name);
        }

    }

    private function jsonValue(mixed $value,int $depth=0): bool
    {

        if($depth>64) {
            return false;
        }

        if(is_object($value)&&!$value instanceof stdClass) {
            return false;
        }
        if(is_array($value)||$value instanceof stdClass) {

            foreach($value as $child) {
                if(!$this->jsonValue($child,$depth+1)) {
                    return false;
                }
            }
            return true;

        }
        return is_string($value)||is_int($value)||is_bool($value)||$value===null||(is_float($value)&&is_finite($value));

    }

    public function row(array $row): array
    {

        foreach($row as $name=>$value) {
            $this->validateColumnValue($this->column($name),$value);
        }
        foreach($this->schema->columns as $column) {

            if(!array_key_exists($column->name,$row)) {
                if(!$column->nullable) {
                    throw new InvalidDataException('Missing field: '.$column->name);
                }

                $row[$column->name]=null;
            }

        }
        return $row;

    }

    public function validateRowConstraints(array $rows): void
    {

        $keys=$this->schema->uniqueKeys;
        if($this->schema->primaryKey!==[]) {
            $keys[]=new UniqueKey($this->schema->primaryKey);
        }
        foreach($keys as $key) {

            $seen=[];
            foreach($rows as $row) {

                $values=array_map(static fn(string $name)=>$row[$name],$key->columns);
                if(in_array(null,$values,true)) {
                    continue;
                }

                foreach($seen as $previous) {

                    $same=true;
                    foreach($key->columns as $i=>$name) {
                        if($this->compare($this->schema->getColumnSchema($name),$values[$i],$previous[$i])!==0) {
                            $same=false;
                            break;
                        }
                    }
                    if($same) {
                        throw new ConstraintViolationException('Duplicate primary or unique key.');
                    }

                }
                $seen[]=$values;

            }

        }

    }

    public function matches(array $row,?array $filter): ?bool
    {

        if($filter===null) {
            return true;
        }
        if(!array_is_list($filter)) {

            $operator=array_key_first($filter);
            $children=$filter[$operator];
            if($operator==='all') {
                return true;
            }
            if($operator==='not') {
                $result=$this->matches($row,$children);
                return $result===null?null:!$result;
            }

            $unknown=false;
            foreach($children as $child) {

                $result=$this->matches($row,$child);
                if($operator==='and'&&$result===false) {
                    return false;
                }
                if($operator==='or'&&$result===true) {
                    return true;
                }

                $unknown=$unknown||$result===null;

            }
            return $unknown?null:$operator==='and';

        }
        [$name,$operator]=$filter;
        $value=$row[$name];
        if($operator==='is_null') {
            return $value===null;
        }
        if($operator==='is_not_null') {
            return $value!==null;
        }
        if($value===null) {
            return null;
        }

        $column=$this->schema->getColumnSchema($name);
        if(in_array($operator,['in','not_in'],true)) {

            $unknown=false;
            foreach($filter[2] as $candidate) {

                if($candidate===null) {
                    $unknown=true;
                    continue;
                }
                if($this->compare($column,$value,$candidate)===0) {
                    return $operator==='in';
                }

            }
            return $unknown?null:$operator==='not_in';

        }

        $compare=$this->compare($column,$value,$filter[2]);
        return match($operator) {
            '='=>$compare===0,'!='=>$compare!==0,'<'=>$compare<0,'<='=>$compare<=0,'>'=>$compare>0,'>='=>$compare>=0
        };

    }

    public function compare(ColumnSchema $column,mixed $left,mixed $right): int
    {

        if($column->type===DataType::JSON) {
            throw new UnsupportedOperationException('JSON key comparisons are unsupported.');
        }
        if($column->type===DataType::DECIMAL) {

            $aNegative=str_starts_with($left,'-');
            $bNegative=str_starts_with($right,'-');
            [$aInt,$aFrac]=array_pad(explode('.',ltrim($left,'-')),2,'');
            [$bInt,$bFrac]=array_pad(explode('.',ltrim($right,'-')),2,'');
            if(trim($aInt.$aFrac,'0')==='') {
                $aNegative=false;
            }

            if(trim($bInt.$bFrac,'0')==='') {
                $bNegative=false;
            }
            if($aNegative!==$bNegative) {
                return $aNegative?-1:1;
            }

            $length=max(strlen($aFrac),strlen($bFrac));
            $comparison=(strlen(
                    $aInt
                )<=>strlen(
                    $bInt
                )) ?: strcmp(
                $aInt,
                $bInt
            ) ?: strcmp(
                str_pad(
                    $aFrac,
                    $length,
                    '0'
                ),
                str_pad(
                    $bFrac,
                    $length,
                    '0'
                )
            );
            return $aNegative?-$comparison:$comparison;

        }
        return in_array($column->type,[DataType::STRING,DataType::BINARY],true)?strcmp($left,$right):($left<=>$right);

    }

    public function select(array $rows,array $query): array
    {

        $rows=array_values(array_filter($rows,fn(array $row)=>$this->matches($row,$query['filter'])===true));
        if($query['orderBy']!==[]) {

            usort(
                $rows,
                function(array $a,array $b)use($query):int {

                    foreach($query['orderBy'] as $sort) {

                        [$name,$direction]=$sort;$nulls=$sort[2]??'last';$left=$a[$name];$right=$b[$name];
                        if($left===null||$right===null) {
                            $compare=$left===$right?0:($left===null?-1:1)*($nulls==='first'?1:-1);
                        } else {

                            $compare=$this->compare(
                                $this->schema->getColumnSchema(
                                    $name
                                ),
                                $left,
                                $right
                            )*($direction==='asc'?1:-1);

                        }
                        if($compare!==0) {
                            return $compare;
                        }

                    }
                    return 0;

                }
            );

        }
        $rows=array_slice($rows,$query['offset'],$query['limit']);
        if($query['columns']!==null) {

            $rows=array_map(static function(array $row)use($query):array {
                    $selected=[];
                    foreach($query['columns'] as $name) {
                        $selected[$name]=$row[$name];
                    }
                    return $selected;
                },$rows);

        }
        return $rows;

    }

    public function getPrimaryKeyValues(array $row): ?array
    {
        if($this->schema->primaryKey===[]) {
            return null;
        }
        return array_intersect_key($row,array_fill_keys($this->schema->primaryKey,true));
    }

    public function buildPrimaryKeyFilter(array $key): array
    {
        return ['and'=>array_map(static fn(string $name)=>[$name,'=',$key[$name]],array_keys($key))];
    }

}
