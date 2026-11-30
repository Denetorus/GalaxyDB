<?php
declare(strict_types=1);
namespace Galaxy\DB;
final readonly class OperationSupport
{
    /** @param list<string> $restrictions */
    public function __construct(public bool $supported, public array $restrictions = []) {
    }
}
