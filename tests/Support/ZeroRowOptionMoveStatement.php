<?php

declare(strict_types=1);

namespace Maatify\Product\Tests\Support;

use Closure;
use PDOStatement;

/** Reports zero affected rows for the target of a real Option move. */
final class ZeroRowOptionMoveStatement extends PDOStatement
{
    /** @param Closure(int): void $recordTargetCount */
    protected function __construct(private readonly Closure $recordTargetCount) {}

    public function rowCount(): int
    {
        $count = parent::rowCount();
        if (str_starts_with($this->queryString, 'UPDATE `maa_product_options`')
            && str_contains($this->queryString, '`display_order` = :new_order_case')
            && str_contains($this->queryString, '`id` = :id')) {
            ($this->recordTargetCount)($count);

            return 0;
        }

        return $count;
    }
}
