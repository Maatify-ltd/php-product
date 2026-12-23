<?php

declare(strict_types=1);

namespace Maatify\Product\Tests\Integration\Runtime;

use Maatify\PhpPersistence\Pagination\Criteria\PageRequest;
use Maatify\PhpPersistence\Pagination\DTO\PageResultDTO;
use Maatify\PhpPersistence\Pagination\Exception\InvalidPaginationQueryException;
use Maatify\Product\Common\Repository\Pdo\ManagementListQuery;
use Maatify\Product\Factory\ProductFactory;
use Maatify\Product\Product\Exception\ProductCodeAlreadyExistsException;
use Maatify\Product\Product\Management\Command\CreateProductCommand;
use Maatify\Product\Product\Management\Criteria\ProductListCriteriaDTO;
use Maatify\Product\Tests\Support\OrderingReadStatement;
use Maatify\Product\Verification\BarrierProcessGroup;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

require_once dirname(__DIR__, 3) . '/consumer-verification/BarrierProcessGroup.php';

/**
 * Connection ownership of paginated reads and of package-owned writes against real MySQL.
 *
 * The page reads that need a concurrent commit go through the internal delegation shared by every
 * paginated query reader, because the filtered count must block on a named lock at a known point.
 * `between-counts-worker.php` commits a Product while that count is blocked; nothing is timed.
 */
final class PageReadOwnershipTest extends RuntimeTestCase
{
    /** @return iterable<string, array{string, int, bool}> */
    public static function ownedSessions(): iterable
    {
        foreach (['READ COMMITTED', 'REPEATABLE READ'] as $isolation) {
            foreach ([0, 1, 2] as $completionType) {
                yield $isolation . ', completion_type ' . $completionType => [$isolation, $completionType, true];
            }
        }
        yield 'PDO attribute off, server autocommit on by SQL' => ['REPEATABLE READ', 2, false];
    }

    #[DataProvider('ownedSessions')]
    public function testAnIdleAutocommitPageKeepsOneSnapshot(string $isolation, int $completionType, bool $pdoAutocommit): void
    {
        $this->productManagementService()->create(new CreateProductCommand('BASE'));
        $reader = $this->reader($isolation, $completionType);
        if (!$pdoAutocommit) {
            // The server state decides the ownership, not PDO's stale attribute.
            $reader->setAttribute(PDO::ATTR_AUTOCOMMIT, false);
            $reader->exec('SET SESSION autocommit = 1');
        }
        self::assertSame($pdoAutocommit, (bool) $reader->getAttribute(PDO::ATTR_AUTOCOMMIT));
        self::assertFalse($reader->inTransaction());
        $settings = $this->settings($reader);

        $page = $this->pageWithConcurrentCreate($reader);

        self::assertSame([1, 1, 1], [$page->total, $page->filtered, count($page->data)]);
        self::assertFalse($reader->inTransaction());
        self::assertSame($settings, $this->settings($reader), 'The session and its settings survive the read.');
        self::assertSame(2, $this->publicTotal($reader), 'The next read sees the concurrent commit.');
    }

    /** @return iterable<string, array{string, bool, bool, int}> */
    public static function hostSessions(): iterable
    {
        yield 'explicit transaction, repeatable read' => ['REPEATABLE READ', true, false, 1];
        yield 'explicit transaction, read committed' => ['READ COMMITTED', true, false, 2];
        yield 'PDO attribute on, server autocommit off by SQL, repeatable read' => ['REPEATABLE READ', false, false, 1];
        yield 'PDO attribute on, server autocommit off by SQL, stringified' => ['REPEATABLE READ', false, true, 1];
        yield 'PDO attribute on, server autocommit off by SQL, read committed' => ['READ COMMITTED', false, false, 2];
    }

    #[DataProvider('hostSessions')]
    public function testAHostTransactionKeepsItsOwnershipAndIsolation(string $isolation, bool $explicit, bool $stringify, int $rows): void
    {
        $this->productManagementService()->create(new CreateProductCommand('BASE'));
        $reader = $this->reader($isolation, 0);
        $reader->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, $stringify);
        if ($explicit) {
            $reader->beginTransaction();
        } else {
            $reader->exec('SET SESSION autocommit = 0');
            self::assertFalse($reader->inTransaction());
        }
        self::assertTrue((bool) $reader->getAttribute(PDO::ATTR_AUTOCOMMIT));

        $page = $this->pageWithConcurrentCreate($reader);

        self::assertSame([1, 1, $rows], [$page->total, $page->filtered, count($page->data)], 'The Host isolation decides what the row query sees.');
        self::assertTrue($reader->inTransaction());
        self::assertSame($rows, $this->publicTotal($reader), 'A later Host read continues in the same transaction and isolation.');
        ProductFactory::createProductManagementService($reader, self::clock())->create(new CreateProductCommand('PENDING-HOST'));
        $reader->exec('ROLLBACK AND NO CHAIN NO RELEASE');
        self::assertSame(0, self::rowCount('maa_product_products', "code = 'PENDING-HOST'"), 'The Host still decides its transaction.');
    }

    /** @return iterable<string, array{int}> */
    public static function completionTypes(): iterable
    {
        yield 'no chain or release' => [0];
        yield 'chain' => [1];
        yield 'release' => [2];
    }

    #[DataProvider('completionTypes')]
    public function testAReadFailurePropagatesUnchangedAndKeepsTheConnection(int $completionType): void
    {
        $this->productManagementService()->create(new CreateProductCommand('BASE'));
        $reader = $this->reader('REPEATABLE READ', $completionType);
        $failure = new RuntimeException('Injected row mapping failure');
        $read = fn(): PageResultDTO => $this->page($reader, '1 = 1', static fn(array $row): array => throw $failure);

        self::assertSame($failure, $this->assertThrows(RuntimeException::class, $read));
        self::assertFalse($reader->inTransaction());
        self::assertSame(1, $this->publicTotal($reader));

        $reader->beginTransaction();
        self::assertSame($failure, $this->assertThrows(RuntimeException::class, $read));
        self::assertTrue($reader->inTransaction());
        $reader->exec('ROLLBACK AND NO CHAIN NO RELEASE');
    }

    #[DataProvider('completionTypes')]
    public function testAPackageOwnedWriteEndsWithoutChainOrRelease(int $completionType): void
    {
        $host = $this->reader('REPEATABLE READ', $completionType);
        $settings = $this->settings($host);
        $products = ProductFactory::createProductManagementService($host, self::clock());

        $products->create(new CreateProductCommand('OWNED'));
        self::assertSame(1, self::rowCount('maa_product_products', "code = 'OWNED'"), 'Another session sees the commit.');
        self::assertFalse($host->inTransaction());
        self::assertSame($settings, $this->settings($host));

        $this->assertThrows(ProductCodeAlreadyExistsException::class, fn() => $products->create(new CreateProductCommand('OWNED')));
        self::assertFalse($host->inTransaction());
        self::assertSame($settings, $this->settings($host));
    }

    public function testPagesRefuseConnectionsOutsideTheSharedAdmission(): void
    {
        $dsn = sprintf('mysql:host=%s;port=%s;charset=utf8mb4;dbname=%s', self::env('PRODUCT_TEST_DB_HOST'), self::env('PRODUCT_TEST_DB_PORT'), self::$database);
        $user = self::env('PRODUCT_TEST_DB_USER');
        $password = self::env('PRODUCT_TEST_DB_PASSWORD');
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
        $customStatement = self::connect(self::$database);
        $customStatement->setAttribute(PDO::ATTR_STATEMENT_CLASS, [OrderingReadStatement::class, [static function (): void {}]]);

        foreach ([
            'PDO subclass' => new class ($dsn, $user, $password, $options) extends PDO {},
            'statement class' => $customStatement,
            'persistent' => new PDO($dsn, $user, $password, $options + [PDO::ATTR_PERSISTENT => true]),
        ] as $case => $pdo) {
            $products = ProductFactory::createProductManagementService($pdo, self::clock());
            $this->assertThrows(
                InvalidPaginationQueryException::class,
                fn() => $products->paginateForManagement(new ProductListCriteriaDTO(), new PageRequest()),
                $case,
            );
            self::assertCount(0, $products->listForManagement(new ProductListCriteriaDTO())->items(), $case . ': bounded lists stay available.');
        }
    }

    private function reader(string $isolation, int $completionType): PDO
    {
        $reader = self::connect(self::$database);
        $reader->exec('SET SESSION TRANSACTION ISOLATION LEVEL ' . $isolation);
        $reader->exec('SET SESSION completion_type = ' . $completionType);

        return $reader;
    }

    /** @return array<array-key, mixed> */
    private function settings(PDO $pdo): array
    {
        $statement = $pdo->query('SELECT CONNECTION_ID(), @@SESSION.completion_type, @@SESSION.transaction_isolation, @@SESSION.transaction_read_only');
        self::assertNotFalse($statement);
        $row = $statement->fetch();
        self::assertIsArray($row);
        $statement->closeCursor();

        return $row;
    }

    private function publicTotal(PDO $pdo): int
    {
        return ProductFactory::createProductManagementService($pdo, self::clock())
            ->paginateForManagement(new ProductListCriteriaDTO(), new PageRequest())->total;
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $mapper
     *
     * @return PageResultDTO<array<string, mixed>>
     */
    private function page(PDO $reader, string $filter, callable $mapper): PageResultDTO
    {
        return ManagementListQuery::paginate(
            $reader,
            'SELECT COUNT(*) FROM `maa_product_products`',
            [],
            'SELECT COUNT(*) FROM `maa_product_products` WHERE ' . $filter,
            [],
            'SELECT `id`, `code` FROM `maa_product_products`',
            new PageRequest(1, 20),
            ManagementListQuery::config(['id' => 'id'], 'id'),
            $mapper,
        );
    }

    /** @return PageResultDTO<array<string, mixed>> */
    private function pageWithConcurrentCreate(PDO $reader): PageResultDTO
    {
        $connection = $this->settings($reader)[0] ?? null;
        self::assertIsNumeric($connection);
        $gate = 'product-page-read-' . bin2hex(random_bytes(8));
        $page = null;
        $outcomes = BarrierProcessGroup::run(
            [[PHP_BINARY, dirname(__DIR__, 2) . '/Support/between-counts-worker.php', $gate, (string) $connection, 'BETWEEN-COUNTS']],
            array_merge(getenv(), ['PRODUCT_TEST_DB_NAME' => self::$database]),
            resultSeconds: 30,
            whileRunning: function () use ($reader, $gate, &$page): void {
                // The timeout depends on the row, so the count has opened its read view before it blocks.
                $page = $this->page($reader, "GET_LOCK('" . $gate . "', IF(`id` > 0, 15, 0)) = 1", static fn(array $row): array => $row);
            },
        );
        self::assertSame(['created'], $outcomes);
        self::assertInstanceOf(PageResultDTO::class, $page);

        return $page;
    }
}
