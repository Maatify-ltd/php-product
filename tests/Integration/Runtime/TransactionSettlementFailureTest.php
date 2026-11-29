<?php

declare(strict_types=1);

namespace Maatify\Product\Tests\Integration\Runtime;

use Maatify\Product\Factory\ProductFactory;
use Maatify\Product\Product\Management\Command\CreateProductCommand;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Exercises failed Product creation through the public factory on real InnoDB,
 * with a fault at the PDO boundary to distinguish pending writes from a confirmed undo.
 */
final class TransactionSettlementFailureTest extends RuntimeTestCase
{
    /**
     * @return iterable<string, array{bool, bool, bool, array{int, int}}>
     */
    public static function savepointFailures(): iterable
    {
        yield 'operation failure and unconfirmed rollback to savepoint' => [true, true, true, [1, 0]];
        yield 'release failure and confirmed rollback to savepoint' => [true, false, false, [0, 0]];
        yield 'release and rollback to savepoint both fail' => [true, false, true, [1, 1]];
        yield 'operation and package-owned rollback both fail' => [false, true, true, [1, 0]];
    }

    /** @param array{int, int} $pendingRows */
    #[DataProvider('savepointFailures')]
    public function testConfirmedFullRollbackClearsPendingProductWrites(
        bool $hostOwnsTransaction,
        bool $failsDuringWrite,
        bool $rejectsRollback,
        array $pendingRows,
    ): void {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;charset=utf8mb4;dbname=%s',
            self::env('PRODUCT_TEST_DB_HOST'),
            self::env('PRODUCT_TEST_DB_PORT'),
            self::$database,
        );
        $primaryFailure = new PDOException('Injected primary operation failure');
        $host = new class (
            $dsn,
            self::env('PRODUCT_TEST_DB_USER'),
            self::env('PRODUCT_TEST_DB_PASSWORD'),
            $failsDuringWrite,
            $rejectsRollback,
            $primaryFailure,
        ) extends PDO {
            public bool $armed = false;
            public bool $rollbackAttempted = false;
            public bool $fullRollbackAttempted = false;
            private bool $releaseFailed = false;

            public function __construct(
                string $dsn,
                string $user,
                string $password,
                private readonly bool $failsDuringWrite,
                private readonly bool $rejectsRollback,
                private readonly PDOException $primaryFailure,
            ) {
                parent::__construct($dsn, $user, $password, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ]);
            }

            /** @param array<array-key, mixed> $options */
            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                if ($this->armed && $this->failsDuringWrite && str_starts_with($query, 'INSERT INTO `maa_product_variants` ')) {
                    throw $this->primaryFailure;
                }

                return parent::prepare($query, $options);
            }

            public function exec(string $statement): int|false
            {
                if ($this->armed && str_starts_with($statement, 'ROLLBACK TO SAVEPOINT ')) {
                    $this->rollbackAttempted = true;
                    if ($this->rejectsRollback) {
                        throw new PDOException('Injected rollback to savepoint failure');
                    }
                }
                if (
                    $this->armed
                    && !$this->failsDuringWrite
                    && !$this->releaseFailed
                    && str_starts_with($statement, 'RELEASE SAVEPOINT ')
                ) {
                    $this->releaseFailed = true;
                    throw $this->primaryFailure;
                }

                return parent::exec($statement);
            }

            public function rollBack(): bool
            {
                $this->fullRollbackAttempted = true;
                if ($this->armed && $this->rejectsRollback) {
                    throw new PDOException('Injected whole-transaction rollback failure');
                }

                return parent::rollBack();
            }
        };

        $service = ProductFactory::createProductManagementService($host, self::clock());
        self::assertFalse($host->inTransaction());

        try {
            if ($hostOwnsTransaction) {
                self::assertTrue($host->beginTransaction());
                $service->create(new CreateProductCommand('HOST-WORK'));
            }
            $host->armed = true;

            $failure = $this->assertThrows(
                PDOException::class,
                fn() => $service->create(new CreateProductCommand('FAILED-PRODUCT')),
            );
            self::assertSame($primaryFailure, $failure);

            self::assertSame($hostOwnsTransaction, $host->rollbackAttempted);
            self::assertSame(!$hostOwnsTransaction, $host->fullRollbackAttempted);
            self::assertTrue($host->inTransaction(), 'The driver still reports the transaction active.');
            self::assertSame($hostOwnsTransaction ? [1, 1] : [0, 0], self::productAndVariantCounts($host, 'HOST-WORK'));
            self::assertSame($pendingRows, self::productAndVariantCounts($host, 'FAILED-PRODUCT'));
            self::assertSame([0, 0], self::productAndVariantCounts(self::$pdo, 'FAILED-PRODUCT'));
            $host->armed = false;

            if (!$hostOwnsTransaction) {
                // Deliberate misuse in this isolated fixture: another mutation joins the pending unit.
                $service->create(new CreateProductCommand('LATER-WORK'));
                self::assertTrue($host->inTransaction());
                self::assertSame([1, 1], self::productAndVariantCounts($host, 'LATER-WORK'));
                self::assertSame([0, 0], self::productAndVariantCounts(self::$pdo, 'LATER-WORK'));
            }

            self::assertTrue($host->rollBack());
            self::assertFalse($host->inTransaction());
            self::assertSame([0, 0], self::productAndVariantCounts(self::$pdo, 'HOST-WORK'));
            self::assertSame([0, 0], self::productAndVariantCounts(self::$pdo, 'FAILED-PRODUCT'));
            self::assertSame([0, 0], self::productAndVariantCounts(self::$pdo, 'LATER-WORK'));
        } finally {
            $host->armed = false;
            if ($host->inTransaction()) {
                $host->rollBack();
            }
        }
    }

    /** @return array{int, int} */
    private static function productAndVariantCounts(PDO $connection, string $code): array
    {
        $statement = $connection->prepare(
            'SELECT COUNT(DISTINCT p.id), COUNT(v.id) FROM maa_product_products p'
            . ' LEFT JOIN maa_product_variants v ON v.product_id = p.id WHERE p.code = :code',
        );
        self::assertNotFalse($statement);
        $statement->execute(['code' => $code]);
        $row = $statement->fetch(PDO::FETCH_NUM);
        self::assertIsArray($row);
        [$products, $variants] = $row;
        self::assertIsInt($products);
        self::assertIsInt($variants);

        return [$products, $variants];
    }
}
