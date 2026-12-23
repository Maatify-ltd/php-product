<?php

/**
 * Example 2: compose Product creation inside a Host-owned transaction.
 *
 * Input -> Public Call -> Result -> Boundary:
 *  - Input:    the Host opens its own transaction on the PDO connection it gave the factory.
 *  - Calls:    ProductManagementServiceInterface::create() inside that transaction.
 *  - Result:   the Host commits its successful unit of work and rolls back the entire
 *              transaction when a Product call fails.
 *  - Boundary: the package never commits or rolls back a transaction it did not start.
 *              Composition requires every participant to use that one connection.
 *
 * Environment: see example 01.
 */

declare(strict_types=1);

use Maatify\Product\Factory\ProductFactory;
use Maatify\Product\Product\Exception\ProductCodeAlreadyExistsException;
use Maatify\Product\Product\Management\Command\CreateProductCommand;
use Maatify\SharedCommon\Infrastructure\SystemClock;

$autoload = getenv('PRODUCT_EXAMPLE_AUTOLOAD');
require is_string($autoload) && $autoload !== '' ? $autoload : __DIR__ . '/../vendor/autoload.php';

$setting = static function (string $name): string {
    $value = getenv($name);
    if (!is_string($value) || $value === '') {
        fwrite(STDERR, "Set {$name} (see the header of example 01).\n");
        exit(2);
    }

    return $value;
};

$pdo = new PDO(
    $setting('PRODUCT_EXAMPLE_DSN'),
    $setting('PRODUCT_EXAMPLE_USER'),
    $setting('PRODUCT_EXAMPLE_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false],
);
$products = ProductFactory::createProductManagementService($pdo, new SystemClock(new DateTimeZone('UTC')));

$first = 'HOST-TX-' . bin2hex(random_bytes(4));
$second = 'HOST-TX-' . bin2hex(random_bytes(4));

$runHostTransaction = static function (Closure $work) use ($pdo): void {
    if (!$pdo->beginTransaction()) {
        throw new RuntimeException('The Host could not start its transaction.');
    }

    try {
        $work();
    } catch (Throwable $failure) {
        // The original error does not confirm that the operation's savepoint was rolled back.
        // Abort this standalone program if rollback fails. A Host with a pool must retire that PDO.
        if ($pdo->inTransaction() && !$pdo->rollBack()) {
            throw new RuntimeException('The Host could not confirm rollback.', previous: $failure);
        }

        throw $failure;
    }

    if (!$pdo->commit()) {
        throw new RuntimeException('The Host could not confirm commit.');
    }
};

$runHostTransaction(static function () use ($products, $first): void {
    $products->create(new CreateProductCommand($first));
});

try {
    $runHostTransaction(static function () use ($products, $second): void {
        $products->create(new CreateProductCommand($second));
        $products->create(new CreateProductCommand(strtolower($second)));
    });
    throw new RuntimeException('Expected a duplicate Product code.');
} catch (ProductCodeAlreadyExistsException) {
    echo "duplicate rejected; the Host rolled back its whole transaction\n";
}

$products_count = $pdo->prepare('SELECT COUNT(*) FROM maa_product_products WHERE code IN (?, ?)');
$products_count->execute([$first, $second]);
$variants_count = $pdo->prepare(
    'SELECT COUNT(*) FROM maa_product_variants v JOIN maa_product_products p ON p.id = v.product_id WHERE p.code IN (?, ?)',
);
$variants_count->execute([$first, $second]);
$committedProducts = (int) $products_count->fetchColumn();
$committedVariants = (int) $variants_count->fetchColumn();
echo "committed products: {$committedProducts}, variants: {$committedVariants}\n";

// Only the first transaction survives, with both its Product and Variant.
if ($committedProducts !== 1 || $committedVariants !== 1) {
    throw new RuntimeException('Expected one committed Product and its Variant.');
}

echo "OK: example 02 completed\n";
