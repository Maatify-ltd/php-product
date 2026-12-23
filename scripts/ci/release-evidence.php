<?php

declare(strict_types=1);

/**
 * The release evidence that Release Artifact Verification prints and Published Artifact Verification reads.
 *
 *   php release-evidence.php files                                          the release-facing files
 *   php release-evidence.php write <archive kind> <directory> <target> <sha> their hashes in one archive
 *   php release-evidence.php verify <evidence file> <directory> <target> <sha>
 *
 * `verify` requires both archives and a reference to the Lead's acceptance for the same target and SHA.
 * It checks that the reference is recorded; it does not judge the review behind it.
 */
const FILES = ['composer.json', 'LICENSE', 'README.md', 'CHANGELOG.md', 'SECURITY.md', 'PRODUCT_PACKAGE_REFERENCE.md',
    'docs/guides/USAGE_GUIDE.md', 'llms.txt'];
const ARCHIVES = ['git', 'composer'];

$fail = static function (string $message): never {
    fwrite(STDERR, $message . "\n");
    exit(1);
};
$hash = static function (string $directory, string $file) use ($fail): string {
    $path = "{$directory}/{$file}";
    $value = is_file($path) && !is_link($path) ? hash_file('sha256', $path) : false;

    return $value === false ? $fail("Missing release-facing file: {$file}") : $value;
};

[$mode, $subject, $directory, $target, $sha] = array_slice($argv, 1) + ['', '', '', '', ''];
$identity = "target={$target} sha={$sha}";
if ($mode === 'files') {
    echo implode("\n", FILES), "\n";
} elseif ($mode === 'write' && in_array($subject, ARCHIVES, true)) {
    foreach (FILES as $file) {
        echo "evidence file {$identity} archive={$subject} sha256={$hash($directory, $file)} path={$file}\n";
    }
} elseif ($mode === 'verify') {
    $content = is_file($subject) ? file_get_contents($subject) : false;
    if ($content === false) {
        $fail('The retained release evidence file is missing.');
    }
    preg_match_all('/^evidence .*$/m', $content, $matches);
    $recorded = array_map(rtrim(...), $matches[0]);
    $expected = [];
    foreach (ARCHIVES as $archive) {
        foreach (FILES as $file) {
            $expected[] = "evidence file {$identity} archive={$archive} sha256={$hash($directory, $file)} path={$file}";
        }
    }
    foreach (array_diff($expected, $recorded) as $line) {
        $fail("The retained evidence does not contain: {$line}");
    }
    $acceptance = '~\Aevidence acceptance ' . preg_quote($identity, '~') . ' record=https://\S+\z~';
    $rest = array_values(array_diff($recorded, $expected));
    if (count($rest) !== 1 || preg_match($acceptance, $rest[0]) !== 1) {
        $fail("The retained evidence needs exactly one Lead acceptance reference for {$identity} and no conflicting entry.");
    }
    echo "Retained release evidence matches the qualified Git archive.\n{$rest[0]}\n";
} else {
    $fail('Usage: php release-evidence.php files | write <kind> <directory> <target> <sha> | verify <file> <directory> <target> <sha>');
}
