<?php
declare(strict_types=1);
namespace Galaxy\DB;
enum DataType: string
{

    case BOOLEAN='boolean';
    case INTEGER='integer';
    case DECIMAL='decimal';
    case FLOAT='float';
    case STRING='string';
    case DATE='date';
    case DATETIME='datetime';
    case JSON='json';
    case BINARY='binary';

}
