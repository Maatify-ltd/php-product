<?php

declare(strict_types=1);

/**
 * Mechanical release checks of one extracted package tree for an exact target version.
 *
 * Usage: php scripts/ci/check-release-documents.php <package directory> <exact version>
 *
 * Reports one line per RP identifier of the Library Presentation Standard §20.2 that has a mechanical
 * part here. The meaning of the documents is reviewed by the Lead and is not judged by this script.
 */
const PACKAGE = 'maatify/php-product';
const VERSION = '[0-9]+\.[0-9]+\.[0-9]+(?:-[0-9A-Za-z.-]+)?';

[$directory, $target] = [$argv[1] ?? '', $argv[2] ?? ''];
if (!is_dir($directory) || preg_match('/\A' . VERSION . '\z/', $target) !== 1) {
    fwrite(STDERR, "Usage: php scripts/ci/check-release-documents.php <package directory> <exact version>\n");
    exit(2);
}

$read = static function (string $file) use ($directory): string {
    $content = is_file("{$directory}/{$file}") ? file_get_contents("{$directory}/{$file}") : false;

    return $content === false ? '' : $content;
};

/** @var array<string, list<string>> $problems */
$problems = ['RP-MANIFEST' => [], 'RP-ID-TARGET' => [], 'RP-INSTALL' => [], 'RP-SEC-LIFECYCLE' => [], 'RP-CL-STRUCT' => []];

$manifest = json_decode($read('composer.json'), true);
if (!is_array($manifest) || ($manifest['name'] ?? null) !== PACKAGE) {
    $problems['RP-MANIFEST'][] = 'composer.json does not name ' . PACKAGE;
} elseif (array_key_exists('version', $manifest) && $manifest['version'] !== $target) {
    $problems['RP-MANIFEST'][] = 'composer.json declares another version';
}

// Each document states the target of the artifact, and never a different one.
$targetStatement = '/(?:\btargets|\brelease target|\[Release target:) (?:release candidate )?`?(?:' . preg_quote(PACKAGE, '/') . ':)?(' . VERSION . ')/i';
foreach (['README.md', 'SECURITY.md', 'PRODUCT_PACKAGE_REFERENCE.md', 'llms.txt'] as $file) {
    $rule = $file === 'SECURITY.md' ? 'RP-SEC-LIFECYCLE' : 'RP-ID-TARGET';
    preg_match_all($targetStatement, $read($file), $matches);
    if ($matches[1] === []) {
        $problems[$rule][] = "{$file} does not state the release target";
    }
    foreach (array_diff($matches[1], [$target]) as $other) {
        $problems[$rule][] = "{$file} states the target {$other}";
    }
}
if (preg_match('/^\s*\|.*' . preg_quote($target, '/') . '/m', $read('SECURITY.md')) === 1) {
    $problems['RP-SEC-LIFECYCLE'][] = 'SECURITY.md lists the unpublished target in a support table';
}

preg_match_all('/composer require ' . preg_quote(PACKAGE, '/') . '([^\s`]*)/', $read('README.md'), $commands);
if ($commands[1] === []) {
    $problems['RP-INSTALL'][] = 'README.md has no install command';
}
foreach ($commands[1] as $constraint) {
    if ($constraint !== ":{$target}") {
        $problems['RP-INSTALL'][] = "README.md installs '" . PACKAGE . "{$constraint}'";
    }
}

// Headings inside fenced examples are not release sections.
$changelog = (string) preg_replace('/^(```|~~~).*?^\1[^\S\n]*$/ms', '', $read('CHANGELOG.md'));
preg_match_all('/^## (.+?)\s*$/m', $changelog, $headings);
$sections = array_values(array_filter($headings[1], static fn(string $heading): bool => $heading !== '[Unreleased]'));
$own = array_filter($sections, static fn(string $heading): bool => preg_match('/(?<![\w.-])' . preg_quote($target, '/') . '(?![\w.-])/', $heading) === 1);
if (count($own) !== 1) {
    $problems['RP-CL-STRUCT'][] = 'CHANGELOG.md needs exactly one section for the target, found ' . count($own);
} elseif ($sections[0] !== "[{$target}]") {
    $problems['RP-CL-STRUCT'][] = "the first release section must be the undated '## [{$target}]', found '## {$sections[0]}'";
}
if (str_contains($changelog, "\n[{$target}]:")) {
    $problems['RP-CL-STRUCT'][] = 'CHANGELOG.md links a release that does not exist yet';
}

$failed = false;
foreach ($problems as $rule => $found) {
    echo "{$rule} mechanical ", $found === [] ? 'PASS' : 'FAIL: ' . implode('; ', $found), "\n";
    $failed = $failed || $found !== [];
}
exit($failed ? 1 : 0);
