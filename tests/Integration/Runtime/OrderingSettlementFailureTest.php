<?php

declare(strict_types=1);

namespace Maatify\Product\Tests\Integration\Runtime;

use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
use Maatify\Product\Common\Exception\ProductPersistenceException;
use Maatify\Product\Factory\ProductFactory;
use Maatify\Product\Option\Management\Command\CreateOptionCommand;
use Maatify\Product\Option\Management\Command\UpdateOptionDisplayOrderCommand;
use Maatify\Product\Product\Management\Command\CreateProductCommand;
use Maatify\Product\Tests\Support\ZeroRowOptionMoveStatement;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Throwable;

/** Verifies the public move failure after zero rows from an already locked target. */
final class OrderingSettlementFailureTest extends RuntimeTestCase
{
    /** @return iterable<string, array{?bool, class-string<Throwable>}> */
    public static function nestedReleaseOutcomes(): iterable
    {
        yield 'acknowledged release' => [true, ProductPersistenceException::class];
        yield 'driver returns false' => [false, TransactionExecutionException::class];
        yield 'driver throws' => [null, PDOException::class];
    }

    /** @param class-string<Throwable> $expectedFailure */
    #[DataProvider('nestedReleaseOutcomes')]
    public function testZeroRowMoveReportsItsSettlementOutcome(?bool $releaseOutcome, string $expectedFailure): void
    {
        $productId = $this->productManagementService()->create(new CreateProductCommand('MOVE-SETTLEMENT'))->productId;
        $seedOptions = $this->optionManagementService();
        $first = $seedOptions->create(new CreateOptionCommand($productId, 'first'))->optionId;
        $second = $seedOptions->create(new CreateOptionCommand($productId, 'second'))->optionId;
        $releaseFailure = new PDOException('Injected nested Ordering release failure');
        $dsn = sprintf(
            'mysql:host=%s;port=%s;charset=utf8mb4;dbname=%s',
            self::env('PRODUCT_TEST_DB_HOST'),
            self::env('PRODUCT_TEST_DB_PORT'),
            self::$database,
        );
        $host = new class (
            $dsn,
            self::env('PRODUCT_TEST_DB_USER'),
            self::env('PRODUCT_TEST_DB_PASSWORD'),
            $releaseOutcome,
            $releaseFailure,
        ) extends PDO {
            public bool $undidOrdering = false;
            public bool $attemptedOrderingRelease = false;
            /** @var list<string> */
            private array $savepoints = [];

            public function __construct(
                string $dsn,
                string $user,
                string $password,
                private readonly ?bool $releaseOutcome,
                private readonly PDOException $releaseFailure,
            ) {
                parent::__construct($dsn, $user, $password, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ]);
            }

            public function exec(string $statement): int|false
            {
                if (str_starts_with($statement, 'SAVEPOINT ')) {
                    $this->savepoints[] = substr($statement, strlen('SAVEPOINT '));
                }
                $orderingSavepoint = $this->savepoints[1] ?? null;
                if ($orderingSavepoint !== null && $statement === 'ROLLBACK TO SAVEPOINT ' . $orderingSavepoint) {
                    $result = parent::exec($statement);
                    $this->undidOrdering = $result !== false;

                    return $result;
                }
                if ($orderingSavepoint !== null && $statement === 'RELEASE SAVEPOINT ' . $orderingSavepoint) {
                    $this->attemptedOrderingRelease = true;
                    if ($this->releaseOutcome === null) {
                        throw $this->releaseFailure;
                    }
                    if (!$this->releaseOutcome) {
                        return false;
                    }
                }

                return parent::exec($statement);
            }
        };

        $targetCounts = [];
        $recordTargetCount = static function (int $count) use (&$targetCounts): void {
            $targetCounts[] = $count;
        };
        self::assertTrue($host->setAttribute(PDO::ATTR_STATEMENT_CLASS, [ZeroRowOptionMoveStatement::class, [$recordTargetCount]]));
        $options = ProductFactory::forHost($host, self::clock())->options();

        self::assertTrue($host->beginTransaction());
        try {
            $observed = $this->assertThrows(
                $expectedFailure,
                fn() => $options->updateDisplayOrder(new UpdateOptionDisplayOrderCommand($first, 2)),
            );

            self::assertSame($expectedFailure, $observed::class);
            self::assertNull($observed->getPrevious());
            if ($releaseOutcome === null) {
                self::assertSame($releaseFailure, $observed);
            }
            self::assertSame([1], $targetCounts, 'MySQL executed the target UPDATE before the reported count was replaced.');
            self::assertTrue($host->undidOrdering);
            self::assertTrue($host->attemptedOrderingRelease);
            self::assertTrue($host->inTransaction());
            self::assertSame(1, $options->getByIdForManagement($first)->displayOrder);
            self::assertSame(2, $options->getByIdForManagement($second)->displayOrder);
        } finally {
            if ($host->inTransaction()) {
                $host->rollBack();
            }
        }

        self::assertSame(1, $seedOptions->getByIdForManagement($first)->displayOrder);
        self::assertSame(2, $seedOptions->getByIdForManagement($second)->displayOrder);
    }
}
