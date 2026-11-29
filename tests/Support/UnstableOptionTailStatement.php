<?php

declare(strict_types=1);

namespace Maatify\Product\Tests\Support;

use Closure;
use PDOStatement;

/** Substitutes observed positions only for the real locking Option tail reads. */
final class UnstableOptionTailStatement extends PDOStatement
{
    /** @param Closure(mixed): mixed $tail */
    protected function __construct(private readonly Closure $tail) {}

    public function fetchColumn(int $column = 0): mixed
    {
        $value = parent::fetchColumn($column);
        if (str_contains($this->queryString, 'FROM `maa_product_options`')
            && str_contains($this->queryString, 'ORDER BY `display_order` DESC, `id` DESC')) {
            return ($this->tail)($value);
        }

        return $value;
    }
}
