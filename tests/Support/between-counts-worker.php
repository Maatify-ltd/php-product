<?php

/**
 * Child process for the page-read tests, playing a second session that commits a Product while the
 * parent's page read is inside its filtered count.
 *
 * It takes a named lock, reports `ready` on stdout only when MySQL confirmed the lock, waits for one
 * line on stdin, waits until the parent's connection blocks on that lock inside the count, creates
 * the Product through the public service, and exits. The exit releases the lock, so the parent
 * cannot continue before the Product is committed.
 *
 * Usage: php between-counts-worker.php <lock-name> <parent-connection-id> <product-code>
 */

declare(strict_types=1);

use Maatify\Product\Factory\ProductFactory;
use Maatify\Product\Product\Management\Command\CreateProductCommand;
use Maatify\SharedCommon\Infrastructure\SystemClock;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

/** @var list<string> $argv */
$env = static function (string $name): string {
    $value = getenv($name);

    return is_string($value) ? $value : '';
};

$pdo = new PDO(
    sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $env('PRODUCT_TEST_DB_HOST'), $env('PRODUCT_TEST_DB_PORT'), $env('PRODUCT_TEST_DB_NAME')),
    $env('PRODUCT_TEST_DB_USER'),
    $env('PRODUCT_TEST_DB_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false],
);
$lock = $pdo->prepare('SELECT GET_LOCK(:name, 0)');
$lock->execute(['name' => $argv[1] ?? '']);
$acquired = $lock->fetchColumn();
$lock->closeCursor();
if ($acquired !== 1) {
    fwrite(STDERR, 'The worker could not take the named lock.');
    exit(1);
}
fwrite(STDOUT, "ready\n");
fflush(STDOUT);
if (fgets(STDIN) === false) {
    fwrite(STDERR, 'The parent closed the barrier.');
    exit(1);
}

$waiting = $pdo->prepare("SELECT COUNT(*) FROM information_schema.processlist WHERE id = :id AND state = 'User lock'");
$deadline = microtime(true) + 10.0;
do {
    $waiting->execute(['id' => (int) ($argv[2] ?? '0')]);
    $blocked = (int) $waiting->fetchColumn() === 1;
    $waiting->closeCursor();
    if (!$blocked) {
        usleep(5_000);
    }
} while (!$blocked && microtime(true) < $deadline);

if (!$blocked) {
    fwrite(STDERR, 'The parent never blocked inside its count.');
    exit(1);
}
ProductFactory::createProductManagementService($pdo, new SystemClock(new DateTimeZone('UTC')))->create(new CreateProductCommand($argv[3] ?? ''));
echo 'created';
