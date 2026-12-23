#!/usr/bin/env bash
# Compare an exact Packagist dist install with the qualified Product Git archive. Packagist serves the
# GitHub archive of the tagged commit, so the Git archive is the expected representation. The retained
# Release Artifact Verification evidence must cover it before anything is installed.
#
# Every failure is NOT PASS. The output names what was observed. A mismatch does not prove whether the
# channel or the published content caused it, so that cause is recorded separately from its own evidence.
set -euo pipefail
scripts="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
not_pass() { echo "Published artifact verification NOT PASS observed=$1 cause=$2: $3" >&2; exit 1; }

version="${1:-}"
qualified_sha="${2:-}"
evidence="${3:-}"
if [[ ! "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.-]+)?$ || ! "$qualified_sha" =~ ^[a-f0-9]{40}$ || -z "$evidence" ]]; then
    echo "Usage: bash scripts/ci/verify-published-artifact.sh VERSION QUALIFIED_SHA EVIDENCE_FILE [PACKAGE:CONSTRAINT ...]" >&2
    exit 2
fi
shift 3
[[ -f "$evidence" ]] || not_pass qualification-input UNDETERMINED 'the retained evidence file is missing.'
evidence="$(cd "$(dirname "$evidence")" && pwd)/$(basename "$evidence")"
cd "$scripts/../.."
tag_sha="$(git rev-parse --verify --quiet "refs/tags/v$version^{commit}")" ||
    not_pass qualification-input UNDETERMINED 'the version tag is not available in this clone.'
[[ "$tag_sha" == "$qualified_sha" ]] ||
    not_pass qualification-input UNDETERMINED 'the version tag does not identify the qualified commit.'

workspace="$(mktemp -d "${TMPDIR:-/tmp}/product-published.XXXXXX")"
trap 'rm -rf -- "$workspace"' EXIT
mkdir -p "$workspace/expected" "$workspace/home" "$workspace/cache"
git archive "$qualified_sha" | tar -x -C "$workspace/expected"
php "$scripts/release-evidence.php" verify "$evidence" "$workspace/expected" "$version" "$qualified_sha" ||
    not_pass qualification-input UNDETERMINED 'the retained evidence is incomplete or does not match the qualified archive.'

cd "$workspace"
php -r '
    $version = $argv[1];
    $require = ["maatify/php-product" => "$version <=$version"];
    foreach (array_slice($argv, 2) as $entry) {
        $parts = explode(":", $entry, 2);
        if (count($parts) !== 2 || !preg_match("~^[a-z0-9_.-]+/[a-z0-9_.-]+$~", $parts[0])
            || trim($parts[1]) === "" || array_key_exists($parts[0], $require)) {
            throw new RuntimeException("Invalid additional prerelease requirement.");
        }
        $require[$parts[0]] = $parts[1];
    }
    echo json_encode([
        "name" => "maatify/product-published-verification",
        "description" => "Clean Packagist installation for Product publication verification.",
        "license" => "proprietary",
        "require" => $require,
        "minimum-stability" => "stable",
        "prefer-stable" => true,
        "config" => ["preferred-install" => "dist", "allow-plugins" => false],
    ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
' "$version" "$@" > composer.json

isolated_composer() {
    env -i PATH="$PATH" HOME="$workspace/home" COMPOSER_HOME="$workspace/home" \
        COMPOSER_CACHE_DIR="$workspace/cache" composer "$@"
}

isolated_composer --version
printf 'channel=Packagist expected_representation=git preferred_install=dist qualified_sha=%s\n' "$qualified_sha"
isolated_composer update --no-interaction --prefer-dist --no-plugins --no-scripts --no-progress ||
    not_pass installation UNDETERMINED 'Composer could not install the exact version. Check the network and runtime before the channel.'
isolated_composer check-platform-reqs --no-interaction --no-plugins ||
    not_pass environment ENVIRONMENT 'this runtime does not meet the platform requirements. This says nothing about the published artifact.'

php -r '
    $installed = json_decode(file_get_contents("vendor/composer/installed.json"), true, flags: JSON_THROW_ON_ERROR);
    foreach ($installed["packages"] as $package) {
        if ($package["name"] !== "maatify/php-product") {
            continue;
        }
        $path = realpath("vendor/composer/" . ($package["install-path"] ?? ""));
        $expected = realpath("vendor/maatify/php-product");
        if ($expected === false || $path !== $expected || ltrim($package["version"] ?? "", "v") !== $argv[1]
            || ($package["installation-source"] ?? null) !== "dist"
            || ($package["dist"]["reference"] ?? null) !== $argv[2]
            || ($package["source"]["reference"] ?? $argv[2]) !== $argv[2]
            || empty($package["dist"]["url"]) || empty($package["dist"]["type"])) {
            throw new RuntimeException("Installed Product did not match the expected Packagist dist artifact.");
        }
        echo json_encode([
            "package" => $package["name"],
            "version" => $package["version"],
            "installation-source" => $package["installation-source"],
            "dist" => $package["dist"],
            "source-reference" => $package["source"]["reference"] ?? null,
            "path" => $path,
        ], JSON_THROW_ON_ERROR), PHP_EOL;
        exit(0);
    }
    throw new RuntimeException("Product is missing from Composer installed metadata.");
' "$version" "$qualified_sha" ||
    not_pass identity UNDETERMINED 'the installed version, mode, or reference is not the qualified dist.'

# diff follows symbolic links, so the file types are checked first.
other_types="$(find vendor/maatify/php-product ! -type d ! -type f -print)"
[[ -z "$other_types" ]] ||
    not_pass file-type UNDETERMINED "the installed package contains entries that are not regular files: $other_types"
diff -rq expected vendor/maatify/php-product ||
    not_pass content UNDETERMINED 'the installed files differ from the qualified archive.'
php "$scripts/release-evidence.php" write git vendor/maatify/php-product "$version" "$qualified_sha" | sed 's/^evidence file/installed file/'
echo "Product dist matches the qualified archive."
