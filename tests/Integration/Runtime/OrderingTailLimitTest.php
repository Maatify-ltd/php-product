<?php

declare(strict_types=1);

namespace Maatify\Product\Tests\Integration\Runtime;

use Maatify\PhpPersistence\Ordering\Exception\OrderingExecutionException;
use Maatify\Product\Factory\ProductFactory;
use Maatify\Product\Option\Management\Command\CreateOptionCommand;
use Maatify\Product\Product\Management\Command\CreateProductCommand;
use Maatify\Product\Tests\Support\OrderingReadStatement;
use PDO;

/** Exercises the locking tail budget and the plain read for the first Variant of a new Product. */
final class OrderingTailLimitTest extends RuntimeTestCase
{
    public function testCreateReportsTheTailLimitAndLeavesTheProductUnchanged(): void
    {
        $products = $this->productManagementService();
        $productId = $products->create(new CreateProductCommand('TAIL-LIMIT'))->productId;
        $this->optionManagementService()->create(new CreateOptionCommand($productId, 'existing'));
        $revision = $products->getConfigurationRevision($productId);

        $connection = self::connect(self::$database);
        $reads = 0;
        $tail = static function (string $sql, mixed $value) use (&$reads): mixed {
            if (!str_contains($sql, 'FROM `maa_product_options`')
                || !str_contains($sql, 'ORDER BY `display_order` DESC, `id` DESC')) {
                return $value;
            }

            ++$reads;

            return $reads <= 64 ? $reads % 2 + 1 : $value;
        };
        self::assertTrue($connection->setAttribute(PDO::ATTR_STATEMENT_CLASS, [OrderingReadStatement::class, [$tail]]));
        $options = ProductFactory::forHost($connection, self::clock())->options();

        try {
            $failure = $this->assertThrows(
                OrderingExecutionException::class,
                fn() => $options->create(new CreateOptionCommand($productId, 'after-tail')),
            );
            self::assertInstanceOf(OrderingExecutionException::class, $failure);
            self::assertSame('TAIL_READ_LIMIT_EXCEEDED', $failure->getMeta()['reason'] ?? null);
            self::assertSame(64, $failure->getMeta()['maxTailReads'] ?? null);
            self::assertSame(64, $reads);
            self::assertFalse($connection->inTransaction());
            self::assertSame(1, (int) self::scalar('SELECT COUNT(*) FROM maa_product_options'));
            self::assertSame($revision, $products->getConfigurationRevision($productId));

            $created = $options->create(new CreateOptionCommand($productId, 'after-tail'));
            self::assertSame(66, $reads, 'The unchanged real tail settles in two reads.');
            self::assertSame(2, $options->getByIdForManagement($created->optionId)->displayOrder);
        } finally {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
        }
    }

    public function testFirstVariantUsesOnePlainPositionRead(): void
    {
        $connection = self::connect(self::$database);
        $positionReads = [];
        $recordRead = static function (string $sql, mixed $value) use (&$positionReads): mixed {
            if (str_contains($sql, 'FROM `maa_product_variants`') && str_contains($sql, '`display_order`')) {
                $positionReads[] = $sql;
            }

            return $value;
        };
        self::assertTrue($connection->setAttribute(PDO::ATTR_STATEMENT_CLASS, [OrderingReadStatement::class, [$recordRead]]));

        $factory = ProductFactory::forHost($connection, self::clock());
        $created = $factory->products()->create(new CreateProductCommand('FIRST-POSITION'));

        self::assertCount(1, $positionReads);
        self::assertStringContainsString('MAX(`display_order`)', $positionReads[0]);
        self::assertStringNotContainsString('FOR UPDATE', $positionReads[0]);
        self::assertSame(1, $this->variantManagementService()->getByIdForManagement($created->variantId)->displayOrder);
    }
}
