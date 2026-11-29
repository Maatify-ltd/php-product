<?php

declare(strict_types=1);

namespace Maatify\Product\Tests\Support;

use Closure;
use PDOStatement;

/** Observes the SQL and column results of real Ordering reads. */
final class OrderingReadStatement extends PDOStatement
{
    /** @param Closure(string, mixed): mixed $read */
    protected function __construct(private readonly Closure $read) {}

    public function fetchColumn(int $column = 0): mixed
    {
        return ($this->read)($this->queryString, parent::fetchColumn($column));
    }
}
