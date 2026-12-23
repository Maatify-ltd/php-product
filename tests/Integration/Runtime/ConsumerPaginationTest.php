<?php

declare(strict_types=1);

namespace Maatify\Product\Tests\Integration\Runtime;

use Maatify\PhpPersistence\Pagination\Criteria\PageRequest;
use Maatify\PhpPersistence\Pagination\DTO\PageResultDTO;
use Maatify\Product\ImageAssignment\Consumer\Criteria\ImageAssignmentExactScopeCriteriaDTO;
use Maatify\Product\ImageAssignment\Management\Command\CreateImageAssignmentCommand;
use Maatify\Product\ImageAssignment\Management\Command\UpdateImageAssignmentDisplayOrderCommand;
use Maatify\Product\Option\Management\Command\UpdateOptionDisplayOrderCommand;
use Maatify\Product\OptionValue\Management\Command\UpdateOptionValueDisplayOrderCommand;
use Maatify\Product\Variant\Management\Command\UpdateVariantDisplayOrderCommand;

/** Verifies visible counts and continuation beyond the legacy list limit. */
final class ConsumerPaginationTest extends RuntimeTestCase
{
    private const int POSITION_AFTER_FIXTURE = 103;

    public function testOptionsArePagedWithoutCountingInactiveOptions(): void
    {
        $product = $this->namedProduct('PAGED-OPTIONS')->productId;
        $options = [];
        $composition = [];
        for ($i = 1; $i <= 101; ++$i) {
            $option = $this->preparedOption($product, 'option-' . $i, 'Option ' . $i);
            $value = $this->preparedValue($option, 'value', 'Value');
            $options[$option] = [$value];
            $composition[] = [$option, $value];
        }
        $this->preparedOption($product, 'hidden', 'Hidden');
        $this->productManagementService()->reconfigure($this->reconfiguration($product, $options, [[$composition]]));
        $this->activateProduct($product);

        $optionIds = array_keys($options);
        $this->optionManagementService()->updateDisplayOrder(new UpdateOptionDisplayOrderCommand($optionIds[0], self::POSITION_AFTER_FIXTURE));
        $reader = $this->optionConsumerService();
        $this->assertPages(
            $reader->listVisibleByProductId($product)->items(),
            $reader->paginateVisibleByProductId($product, new PageRequest(1, 100, 'id', 'DESC')),
            $reader->paginateVisibleByProductId($product, new PageRequest(2, 100)),
            [...array_slice($optionIds, 1), $optionIds[0]],
        );
    }

    public function testValuesAndVariantsArePagedWithoutCountingInactiveRows(): void
    {
        $created = $this->namedProduct('PAGED-VALUES');
        $product = $created->productId;
        $option = $this->preparedOption($product, 'option', 'Option');
        $values = [];
        $targets = [];
        for ($i = 1; $i <= 101; ++$i) {
            $value = $this->preparedValue($option, 'value-' . $i, 'Value ' . $i);
            $values[] = $value;
            $targets[] = [[[$option, $value]]];
        }
        $this->preparedValue($option, 'hidden', 'Hidden');
        $variants = $this->productManagementService()
            ->reconfigure($this->reconfiguration($product, [$option => $values], $targets))->createdVariantIds;
        $this->activateProduct($product);

        $this->optionValueManagementService()->updateDisplayOrder(new UpdateOptionValueDisplayOrderCommand($values[0], self::POSITION_AFTER_FIXTURE));
        $this->variantManagementService()->updateDisplayOrder(new UpdateVariantDisplayOrderCommand($variants[0], self::POSITION_AFTER_FIXTURE));
        $valueReader = $this->optionValueConsumerService();
        $variantReader = $this->variantConsumerService();
        $this->assertPages(
            $valueReader->listVisibleByOptionId($option)->items(),
            $valueReader->paginateVisibleByOptionId($option, new PageRequest(1, 100)),
            $valueReader->paginateVisibleByOptionId($option, new PageRequest(2, 100)),
            [...array_slice($values, 1), $values[0]],
        );
        $this->assertPages(
            $variantReader->listByProductId($product)->items(),
            $variantReader->paginateByProductId($product, new PageRequest(1, 100)),
            $variantReader->paginateByProductId($product, new PageRequest(2, 100)),
            [...array_slice($variants, 1), $variants[0]],
        );
    }

    /** Product eligibility is evaluated once per page query, not again for every candidate Variant (#22). */
    public function testTheVariantPageReadsGrowLinearlyWithTheActiveVariants(): void
    {
        $small = $this->variantPageRowReads('READS-SMALL', 16);
        $large = $this->variantPageRowReads('READS-LARGE', 64);

        // Four times the Variants: linear work grows about 4 times and per-Variant re-evaluation about 16 times.
        self::assertLessThan(8 * $small, $large, sprintf('Row reads grew from %d to %d.', $small, $large));
    }

    public function testImagesArePagedWithinOneExactScopeWithoutCountingDeletedRows(): void
    {
        $product = $this->namedProduct('PAGED-IMAGES')->productId;
        $this->activateProduct($product);
        $writer = $this->imageAssignmentManagementService();
        $deleted = $writer->create(new CreateImageAssignmentCommand($product, null, 500))->assignmentId;
        $writer->softDelete($deleted);
        $writer->create(new CreateImageAssignmentCommand($product, null, 501, null, 'en'));
        $ids = [];
        for ($i = 1; $i <= 101; ++$i) {
            $ids[] = $writer->create(new CreateImageAssignmentCommand($product, null, $i))->assignmentId;
        }
        $writer->updateDisplayOrder(new UpdateImageAssignmentDisplayOrderCommand($ids[0], self::POSITION_AFTER_FIXTURE));
        $reader = $this->imageAssignmentConsumerService();
        $criteria = new ImageAssignmentExactScopeCriteriaDTO($product, null, null, null, null);
        $this->assertPages(
            $reader->listVisibleByExactScope($criteria)->items(),
            $reader->paginateVisibleByExactScope($criteria, new PageRequest(1, 100)),
            $reader->paginateVisibleByExactScope(new ImageAssignmentExactScopeCriteriaDTO($product, null, null, null, null, maxResults: 1), new PageRequest(2, 100)),
            [...array_slice($ids, 1), $ids[0]],
        );
    }

    /** Storage-engine row reads of one consumer page over a Product with the given number of active Variants. */
    private function variantPageRowReads(string $code, int $size): int
    {
        $product = $this->namedProduct($code)->productId;
        $option = $this->preparedOption($product, 'option', 'Option');
        $values = [];
        $targets = [];
        for ($i = 1; $i <= $size; ++$i) {
            $value = $this->preparedValue($option, 'value-' . $i, 'Value ' . $i);
            $values[] = $value;
            $targets[] = [[[$option, $value]]];
        }
        $this->productManagementService()->reconfigure($this->reconfiguration($product, [$option => $values], $targets));
        $this->activateProduct($product);
        $reader = $this->variantConsumerService();

        $before = self::rowReads();
        $page = $reader->paginateByProductId($product, new PageRequest(1, 20));
        $reads = self::rowReads() - $before;
        self::assertSame([$size, $size, min(20, $size)], [$page->total, $page->filtered, count($page->data)]);

        return $reads;
    }

    private static function rowReads(): int
    {
        $statement = self::$pdo->query("SHOW SESSION STATUS LIKE 'Handler_read%'");
        self::assertNotFalse($statement);
        $reads = 0;
        foreach ($statement->fetchAll() as $row) {
            self::assertIsArray($row);
            self::assertIsNumeric($row[1] ?? null);
            $reads += (int) $row[1];
        }

        return $reads;
    }

    /**
     * @template T of object{id: int}
     * @param list<T> $legacy
     * @param PageResultDTO<T> $first
     * @param PageResultDTO<T> $second
     * @param list<int> $expected
     */
    private function assertPages(array $legacy, PageResultDTO $first, PageResultDTO $second, array $expected): void
    {
        $ids = static fn(array $rows): array => array_column($rows, 'id');
        self::assertSame(array_slice($expected, 0, 100), $ids($legacy));
        self::assertSame($ids($legacy), $ids($first->data));
        self::assertSame(array_slice($expected, 100), $ids($second->data));
        self::assertSame([101, 101, 2, true], [$first->total, $first->filtered, $first->totalPages, $first->hasNext]);
        self::assertSame([101, 101, 2, false], [$second->total, $second->filtered, $second->totalPages, $second->hasNext]);
    }
}
