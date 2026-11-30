<?php
declare(strict_types=1);
require $argv[1] ?? __DIR__ . '/autoload.php';

use Galaxy\DB\{ColumnSchema as C,DataType as T,TableSchema,UniqueKey};
use Galaxy\DB\Adapter\JsonAdapter;
use Galaxy\DB\GalaxyDBInterface;
use Galaxy\DB\Exception\{
    InvalidQueryException,
    InvalidDataException,
    ColumnNotFoundException,
    TableNotFoundException,
    ConstraintViolationException,
    UnsupportedOperationException
};

$checks=0;
function same(mixed $expected,mixed $actual):void {
    global $checks;
    ++$checks;
    if($expected!==$actual) {
        throw new RuntimeException('Check '.$checks.': '.var_export([$expected,$actual],true));
    }
}

function raises(string $class,Closure $action):Throwable {

    try {
        $action();
    } catch(Throwable $error) {
        same(true,$error instanceof $class);
        return $error;
    }
    throw new RuntimeException('Expected '.$class);

}

$root=sys_get_temp_dir().'/galaxy-db-'.bin2hex(random_bytes(10));
if(!mkdir($root,0700)) {
    throw new RuntimeException('Cannot create test environment.');
}

$files=[];
function fixture(string $name,mixed $data):string {
    global $root,$files;
    $path=$root.'/'.$name.'.json';
    $files[]=$path;
    file_put_contents($path,is_string($data)?$data:json_encode($data,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));
    return $path;
}

try {

    $schema=new TableSchema('employees',[
            new C('id',T::INTEGER),new C('name',T::STRING,true),new C('department_id',T::INTEGER),
            new C('salary',T::INTEGER),new C('active',T::BOOLEAN),new C('price',T::DECIMAL),
            new C('score',T::FLOAT),new C('details',T::JSON),
        ],['id'],[new UniqueKey(['name'])]);
    $rows=[
        [
            'id'=>1,
            'name'=>'Zoe',
            'department_id'=>7,
            'salary'=>50000,
            'active'=>true,
            'price'=>'999999999999999999999.01',
            'score'=>2.0,
            'details'=>[]
        ],
        [
            'id'=>2,
            'name'=>'Anna',
            'department_id'=>7,
            'salary'=>80000,
            'active'=>true,
            'price'=>'1000000000000000000000.00',
            'score'=>1.0,
            'details'=>[
                'tag'=>'monthly'
            ]
        ],
        [
            'id'=>3,
            'name'=>'Bob',
            'department_id'=>9,
            'salary'=>80000,
            'active'=>false,
            'price'=>'-0.10',
            'score'=>3.0,
            'details'=>false
        ],
        ['id'=>4,'name'=>null,'department_id'=>7,'salary'=>90000,'active'=>true,'price'=>'0.00','score'=>1.0,'details'=>0],
    ];
    $file=fixture('employees',$rows);
    $db=new JsonAdapter([['file'=>$file,'schema'=>$schema]]);
    same(false,$db->getSourceDescription()->operations['upsertRow']->supported);
    same([], $db->listSchemas());
    same('employees',$db->listTables()[0]->name);
    same([], $db->listTables('other'));
    same($schema,$db->getTableSchema('employees'));
    same(true,$db->hasTable('employees'));
    same(false,$db->hasTable('missing'));
    $query=[
        'table'=>'employees',
        'columns'=>[
            'id',
            'name'
        ],
        'filter'=>[
            'and'=>[
                [
                    'active',
                    '=',
                    true
                ],
                [
                    'department_id',
                    '=',
                    7
                ]
            ]
        ],
        'orderBy'=>[
            [
                'salary',
                'desc'
            ],
            [
                'id',
                'asc'
            ]
        ],
        'limit'=>2
    ];
    same([['id'=>4,'name'=>null],['id'=>2,'name'=>'Anna']],iterator_to_array((function()use($db,$query){
                    yield from $db->selectRows($query);
                })()));
    same([['id'=>2,'name'=>'Anna']],$db->selectRows(array_replace($query,['offset'=>1,'limit'=>1])));
    same(['id'=>4,'name'=>null],$db->selectRow($query));
    same(null,$db->selectRow(array_replace($query,['limit'=>0])));
    same([],$db->selectRows(['table'=>'employees','limit'=>0]));
    same(4,$db->countRows(['table'=>'employees']));
    same(3,$db->countRows(['table'=>'employees','filter'=>['active','=',true]]));
    same(true,$db->hasMatchingRows(['table'=>'employees','filter'=>['id','=',2]]));
    same(false,$db->hasMatchingRows(['table'=>'employees','filter'=>['id','=',50]]));
    same(2,$db->findRowByPrimaryKey(['table'=>'employees','key'=>['id'=>2]])['id']);
    same(null,$db->findRowByPrimaryKey(['table'=>'employees','key'=>['id'=>50]]));
    same(
        [
            [
                'id'=>1
            ],
            [
                'id'=>3
            ]
        ],
        $db->selectRows(
            [
                'table'=>'employees',
                'columns'=>[
                    'id'
                ],
                'filter'=>[
                    'not'=>[
                        'name',
                        '=',
                        'Anna'
                    ]
                ]
            ]
        )
    );
    same([],$db->selectRows(['table'=>'employees','filter'=>['name','not_in',['Anna',null]]]));
    same([['id'=>4]],$db->selectRows(['table'=>'employees','columns'=>['id'],'filter'=>['name','is_null']]));
    same(
        [
            [
                'id'=>2
            ],
            [
                'id'=>4
            ]
        ],
        $db->selectRows(
            [
                'table'=>'employees',
                'columns'=>[
                    'id'
                ],
                'filter'=>[
                    'or'=>[
                        [
                            'name',
                            '=',
                            'Anna'
                        ],
                        [
                            'id',
                            '=',
                            4
                        ]
                    ]
                ]
            ]
        )
    );
    same(
        [
            [
                'id'=>4
            ],
            [
                'id'=>1
            ],
            [
                'id'=>3
            ],
            [
                'id'=>2
            ]
        ],
        $db->selectRows(
            [
                'table'=>'employees',
                'columns'=>[
                    'id'
                ],
                'orderBy'=>[
                    [
                        'name',
                        'desc',
                        'first'
                    ]
                ]
            ]
        )
    );
    same(
        [
            [
                'id'=>3
            ],
            [
                'id'=>4
            ],
            [
                'id'=>1
            ],
            [
                'id'=>2
            ]
        ],
        $db->selectRows(
            [
                'table'=>'employees',
                'columns'=>[
                    'id'
                ],
                'orderBy'=>[
                    [
                        'price',
                        'asc'
                    ]
                ]
            ]
        )
    );
    same([['id'=>1],['id'=>2]],$db->selectRows(['table'=>'employees','columns'=>['id'],'filter'=>['price','>','0.00']]));
    raises(InvalidQueryException::class,fn()=>$db->selectRows(['table'=>'employees','joins'=>[]]));
    raises(InvalidQueryException::class,fn()=>$db->selectRows(['table'=>'employees','limit'=>-1]));
    raises(InvalidQueryException::class,fn()=>$db->selectRows(['table'=>'employees','offset'=>'1']));
    raises(InvalidQueryException::class,fn()=>$db->selectRows(['table'=>'employees','columns'=>[]]));
    raises(InvalidQueryException::class,fn()=>$db->selectRows(['table'=>'employees','filter'=>['and'=>[]]]));
    raises(InvalidQueryException::class,fn()=>$db->selectRows(['table'=>'employees','filter'=>['id','in',[]]]));
    raises(InvalidQueryException::class,fn()=>$db->selectRows(['table'=>'employees','filter'=>['id','=','2']]));
    raises(InvalidQueryException::class,fn()=>$db->selectRows(['table'=>'employees','filter'=>['name','=',null]]));
    raises(InvalidQueryException::class,fn()=>$db->selectRows(['table'=>'employees','filter'=>['name','is_null',null]]));
    raises(
        ColumnNotFoundException::class,
        fn()=>$db->selectRows(
            [
                'table'=>'employees',
                'filter'=>[
                    'or'=>[
                        [
                            'all'=>true
                        ],
                        [
                            'missing',
                            '=',
                            1
                        ]
                    ]
                ]
            ]
        )
    );
    raises(UnsupportedOperationException::class,fn()=>$db->selectRows(['table'=>'employees','orderBy'=>[['details','asc']]]));
    raises(ColumnNotFoundException::class,fn()=>$db->selectRows(['table'=>'employees','columns'=>['missing']]));
    raises(TableNotFoundException::class,fn()=>$db->countRows(['table'=>'missing']));
    raises(InvalidQueryException::class,fn()=>$db->countRows(['table'=>'employees','limit'=>1]));
    raises(InvalidQueryException::class,fn()=>$db->findRowByPrimaryKey(['table'=>'employees','key'=>[]]));
    raises(InvalidQueryException::class,fn()=>$db->findRowByPrimaryKey(['table'=>'employees','key'=>['id'=>2,'name'=>'Anna']]));
    raises(InvalidDataException::class,fn()=>$db->findRowByPrimaryKey(['table'=>'employees','key'=>['id'=>'2']]));

    $before=hash_file('sha256',$file);
    raises(InvalidQueryException::class,fn()=>$db->deleteRows(['table'=>'employees']));
    raises(InvalidQueryException::class,fn()=>$db->updateRows(['table'=>'employees','values'=>['salary'=>1],'filter'=>null]));
    raises(InvalidQueryException::class,fn()=>$db->deleteRows(['table'=>'employees','filter'=>[]]));
    raises(
        InvalidDataException::class,
        fn()=>$db->updateRows(
            [
                'table'=>'employees',
                'values'=>[
                    'id'=>10
                ],
                'filter'=>[
                    'all'=>true
                ]
            ]
        )
    );
    raises(
        InvalidDataException::class,
        fn()=>$db->updateRows(
            [
                'table'=>'employees',
                'values'=>[
                    'salary'=>'5'
                ],
                'filter'=>[
                    'all'=>true
                ]
            ]
        )
    );
    raises(ConstraintViolationException::class,fn()=>$db->insertRow(['table'=>'employees','values'=>$rows[0]]));
    raises(
        ConstraintViolationException::class,
        fn()=>$db->updateRows(
            [
                'table'=>'employees',
                'values'=>[
                    'name'=>'Anna'
                ],
                'filter'=>[
                    'id',
                    '=',
                    1
                ]
            ]
        )
    );
    raises(UnsupportedOperationException::class,fn()=>$db->upsertRow(['table'=>'employees','key'=>['id'=>5],'values'=>[]]));
    same($before,hash_file('sha256',$file));
    $new=array_replace($rows[0],['id'=>5,'name'=>'Eve','details'=>(object)['nested'=>[1,true]]]);
    $result=$db->insertRow(['table'=>'employees','values'=>$new]);
    same(1,$result->affectedRows);
    same(['id'=>5],$result->key);
    same(5,$db->countRows(['table'=>'employees']));
    $result=$db->updateRows(['table'=>'employees','values'=>['salary'=>80000],'filter'=>['department_id','=',7]]);
    same(4,$result->affectedRows);
    same('Anna',$db->findRowByPrimaryKey(['table'=>'employees','key'=>['id'=>2]])['name']);
    same(1,$db->deleteRows(['table'=>'employees','filter'=>['active','=',false]])->affectedRows);
    same(1,$db->deleteRowByPrimaryKey(['table'=>'employees','key'=>['id'=>5]])->affectedRows);
    $result=$db->deleteRowByPrimaryKey(['table'=>'employees','key'=>['id'=>5]]);
    same(0,$result->affectedRows);
    same(['id'=>5],$result->key);
    same(3,$db->deleteRows(['table'=>'employees','filter'=>['all'=>true]])->affectedRows);
    same([],json_decode(file_get_contents($file),true));
    same(0,$db->updateRows(['table'=>'employees','values'=>['salary'=>1],'filter'=>['all'=>true]])->affectedRows);
    same(1,$db->insertRow(['table'=>'employees','values'=>$rows[0]])->affectedRows);
    same(1,(new JsonAdapter([['file'=>$file,'schema'=>$schema]]))->countRows(['table'=>'employees']));

    $bad=fixture('invalid','{"not":"a list"}');
    $badDb=new JsonAdapter([['file'=>$bad,'schema'=>$schema]]);
    raises(InvalidDataException::class,fn()=>$badDb->countRows(['table'=>'employees']));
    file_put_contents($bad,'[{"id":1}]');
    raises(InvalidDataException::class,fn()=>$badDb->countRows(['table'=>'employees']));
    file_put_contents($bad,'[9007199254740992]');
    raises(InvalidDataException::class,fn()=>$badDb->countRows(['table'=>'employees']));
    file_put_contents($bad,'[');
    same(
        true,
        raises(
            InvalidDataException::class,
            fn()=>$badDb->countRows(
                [
                    'table'=>'employees'
                ]
            )
        )->getPrevious() instanceof JsonException
    );
    file_put_contents($bad,json_encode([$rows[0],$rows[0]],JSON_PRESERVE_ZERO_FRACTION|JSON_THROW_ON_ERROR));
    raises(ConstraintViolationException::class,fn()=>$badDb->findRowByPrimaryKey(['table'=>'employees','key'=>['id'=>1]]));
    $noKeySchema=new TableSchema('no_key',[new C('value',T::STRING)]);
    $noKeyFile=fixture('no_key',[]);
    $noKey=new JsonAdapter([['file'=>$noKeyFile,'schema'=>$noKeySchema]]);
    raises(InvalidQueryException::class,fn()=>$noKey->findRowByPrimaryKey(['table'=>'no_key','key'=>['value'=>'x']]));
    same(null,$noKey->insertRow(['table'=>'no_key','values'=>['value'=>'x']])->key);
    raises(
        UnsupportedOperationException::class,
        fn()=>new JsonAdapter(
            [
                [
                    'file'=>$file,
                    'schema'=>new TableSchema(
                        'dates',
                        [
                            new C(
                                'day',
                                T::DATE
                            )
                        ]
                    )
                ]
            ]
        )
    );
    $missing=new JsonAdapter([['file'=>$root.'/missing.json','schema'=>$schema]]);
    same(false,$missing->hasTable('employees'));
    raises(TableNotFoundException::class,fn()=>$missing->selectRows(['table'=>'employees']));

    // Read real Demo_3 data from copies, never modify the original files.
    $fixtureRoot=__DIR__.'/fixtures';
    $demoFile=fixture('demo_employees',file_get_contents($fixtureRoot.'/employees.json'));
    $demoSchema=new TableSchema(
        'employees',
        [
            new C(
                'id',
                T::STRING
            ),
            new C(
                'name',
                T::STRING,
                true
            ),
            new C(
                'gross',
                T::INTEGER
            )
        ],
        [
            'id'
        ]
    );
    $demo=new JsonAdapter([['file'=>$demoFile,'schema'=>$demoSchema]]);
    same(
        [
            [
                'id'=>'E01',
                'gross'=>10000
            ],
            [
                'id'=>'E02',
                'gross'=>7500
            ]
        ],
        $demo->selectRows(
            [
                'table'=>'employees',
                'columns'=>[
                    'id',
                    'gross'
                ],
                'filter'=>[
                    'gross',
                    '>',
                    0
                ],
                'orderBy'=>[
                    [
                        'gross',
                        'desc'
                    ]
                ],
                'limit'=>2
            ]
        )
    );
    same(null,$demo->findRowByPrimaryKey(['table'=>'employees','key'=>['id'=>'E02']])['name']);
    $assetFile=fixture('demo_assets',file_get_contents($fixtureRoot.'/assets.json'));
    $assetSchema=new TableSchema('assets',[new C('id',T::STRING),new C('cost',T::INTEGER),new C('years',T::INTEGER)],['id']);
    $assets=new JsonAdapter([['file'=>$assetFile,'schema'=>$assetSchema]]);
    same('Equipment',$assets->selectRow(['table'=>'assets','orderBy'=>[['cost','desc']]])['id']);
    same(3,$assets->countRows(['table'=>'assets']));

    // Validation must complete before touching the file, including deep/cyclic input.
    $before=hash_file('sha256',$file);
    $cyclic=[];
    $cyclic['self']=&$cyclic;
    raises(
        InvalidDataException::class,
        fn()=>$db->updateRows(
            [
                'table'=>'employees',
                'values'=>[
                    'details'=>$cyclic
                ],
                'filter'=>[
                    'all'=>true
                ]
            ]
        )
    );
    raises(
        InvalidDataException::class,
        fn()=>$db->updateRows(
            [
                'table'=>'employees',
                'values'=>[
                    'name'=>"\xFF"
                ],
                'filter'=>[
                    'all'=>true
                ]
            ]
        )
    );
    $deep=['all'=>true];
    for($i=0;$i<66;++$i) {
        $deep=['not'=>$deep];
    }
    raises(InvalidQueryException::class,fn()=>$db->selectRows(['table'=>'employees','filter'=>$deep]));
    same($before,hash_file('sha256',$file));
    // Composite primary keys are order independent and require all fields.
    $compositeSchema=new TableSchema(
        'records',
        [
            new C(
                'tenant',
                T::INTEGER
            ),
            new C(
                'id',
                T::STRING
            ),
            new C(
                'label',
                T::STRING,
                true
            )
        ],
        [
            'tenant',
            'id'
        ],
        schema:'app'
    );
    $compositeFile=fixture('composite',[['tenant'=>1,'id'=>'a','label'=>null],['tenant'=>2,'id'=>'a','label'=>null]]);
    $composite=new JsonAdapter([['file'=>$compositeFile,'schema'=>$compositeSchema]]);
    same('app',$composite->listSchemas()[0]->name);
    same([],$composite->listTables());
    same(1,count($composite->listTables('app')));
    same(2,$composite->findRowByPrimaryKey(['table'=>'records','schema'=>'app','key'=>['id'=>'a','tenant'=>2]])['tenant']);
    raises(
        InvalidQueryException::class,
        fn()=>$composite->findRowByPrimaryKey(
            [
                'table'=>'records',
                'schema'=>'app',
                'key'=>[
                    'id'=>'a'
                ]
            ]
        )
    );
    same(
        1,
        $composite->deleteRowByPrimaryKey(
            [
                'table'=>'records',
                'schema'=>'app',
                'key'=>[
                    'id'=>'a',
                    'tenant'=>2
                ]
            ]
        )->affectedRows
    );
    same(1,$composite->countRows(['table'=>'records','schema'=>'app']));
    same(
        0,
        $composite->deleteRowByPrimaryKey(
            [
                'table'=>'records',
                'schema'=>'app',
                'key'=>[
                    'tenant'=>2,
                    'id'=>'a'
                ]
            ]
        )->affectedRows
    );
    // Bytewise numeric-looking strings must not use PHP's numeric comparisons.
    $stringsSchema=new TableSchema('strings',[new C('id',T::INTEGER),new C('value',T::STRING)],['id']);
    $stringsFile=fixture('strings',[['id'=>1,'value'=>'2'],['id'=>2,'value'=>'10'],['id'=>3,'value'=>'02']]);
    $strings=new JsonAdapter([['file'=>$stringsFile,'schema'=>$stringsSchema]]);
    same(
        [
            [
                'id'=>3
            ],
            [
                'id'=>2
            ],
            [
                'id'=>1
            ]
        ],
        $strings->selectRows(
            [
                'table'=>'strings',
                'columns'=>[
                    'id'
                ],
                'orderBy'=>[
                    [
                        'value',
                        'asc'
                    ]
                ]
            ]
        )
    );
    same([['id'=>1]],$strings->selectRows(['table'=>'strings','columns'=>['id'],'filter'=>['value','=','2']]));
    // Exact decimal equality includes scale variations and signed zero.
    $decimalSchema=new TableSchema('decimals',[new C('id',T::DECIMAL)],['id']);
    $decimalFile=fixture('decimals',[['id'=>'0.00'],['id'=>'1.00']]);
    $decimals=new JsonAdapter([['file'=>$decimalFile,'schema'=>$decimalSchema]]);
    same('0.00',$decimals->findRowByPrimaryKey(['table'=>'decimals','key'=>['id'=>'-0.0']])['id']);
    raises(ConstraintViolationException::class,fn()=>$decimals->insertRow(['table'=>'decimals','values'=>['id'=>'1.0']]));
    // Clear errors for syntactically valid but out-of-range integer source values.
    $integerSchema=new TableSchema('integers',[new C('id',T::INTEGER)],['id']);
    $integerFile=fixture('integers','[{"id":999999999999999999999999999999}]');
    $integers=new JsonAdapter([['file'=>$integerFile,'schema'=>$integerSchema]]);
    raises(InvalidDataException::class,fn()=>$integers->selectRows(['table'=>'integers']));
    // Source-level operation descriptions must include every interface method.
    foreach((new ReflectionClass(GalaxyDBInterface::class))->getMethods() as $method) {
        same(true,array_key_exists($method->getName(),$db->getSourceDescription()->operations));
    }

    echo 'PASS GalaxyDB: ',
        $checks,
        ' checks; CRUD persistence, query validation, ordering, null logic, exact decimals,'
            . ' integrity and Demo fixture copies.',
        PHP_EOL;

} finally {

    foreach($files as $file) {
        if(is_file($file)) {
            unlink($file);
        }
    }
    rmdir($root);

}
