<?php

declare(strict_types=1);

/** A qualifying interpreter is a stable release of the expected minor. */
function isStablePhpOfMinor(string $version, string $minor): bool
{
    return preg_match('/\A[0-9]+\.[0-9]+\z/', $minor) === 1
        && preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+\z/', $version) === 1
        && str_starts_with($version, $minor . '.');
}

// Independent of the PHP installed here, prove what the gate accepts.
foreach (['8.5.0' => true, '8.5.13' => true, '8.4.28' => false, '8.6.0' => false, '8.50.1' => false, '8.5' => false, '' => false,
    '8.5.14alpha1' => false, '8.5.14beta1' => false, '8.5.14RC1' => false, '8.5.14-dev' => false] as $version => $accepted) {
    if (isStablePhpOfMinor((string) $version, '8.5') !== $accepted) {
        fwrite(STDERR, "The interpreter gate misjudges PHP {$version}.\n");
        exit(1);
    }
}

$expected = $argv[1] ?? '';
printf("Installed PHP: %s (PHP_VERSION_ID=%d; expected minor %s)\n", PHP_VERSION, PHP_VERSION_ID, $expected);
if (!isStablePhpOfMinor(PHP_VERSION, $expected)) {
    fwrite(STDERR, "Installed PHP must be a stable release of the expected minor.\n");
    exit(1);
}
echo "PHP interpreter check: PASS\n";
