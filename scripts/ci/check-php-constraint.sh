#!/usr/bin/env bash
# Exercise the actual package constraint with Composer and simulated PHP versions.
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/../.."
constraint="$(php -r '
    $manifest = json_decode(file_get_contents("composer.json"), true, flags: JSON_THROW_ON_ERROR);
    $constraint = $manifest["require"]["php"] ?? null;
    if (!is_string($constraint) || $constraint === "") {
        exit(1);
    }
    echo $constraint;
')"
fixture="$(mktemp -d "${TMPDIR:-/tmp}/product-php-constraint.XXXXXX")"
trap 'rm -rf -- "$fixture"' EXIT
export COMPOSER_HOME="$fixture/home"

# Exercise the interpreter gate independently of the supported PHP installed here.
php -r '
    require "scripts/ci/php-patch-floors.php";
    $floor = "8.5.12";
    foreach (["8.5.12" => true, "8.5.13" => true, "8.5.11" => false, "8.6.0" => false,
        "8.5.13alpha1" => false, "8.5.13beta1" => false, "8.5.13RC1" => false, "8.5.13-dev" => false] as $version => $expected) {
        if (isStablePhpPatchAtFloor($version, "8.5", $floor) !== $expected) {
            throw new RuntimeException("Unexpected interpreter qualification for PHP " . $version);
        }
    }
'

check_version() {
    local php_version="$1" expected="$2" status=0
    php -r '
        echo json_encode([
            "name" => "maatify/product-php-constraint-probe",
            "version" => "1.0.0",
            "repositories" => [["packagist.org" => false]],
            "require" => ["php" => $argv[1]],
            "config" => ["platform" => ["php" => $argv[2]]],
        ], JSON_THROW_ON_ERROR);
    ' "$constraint" "$php_version" > "$fixture/composer.json"
    composer --working-dir="$fixture" update --dry-run --no-install --no-interaction --no-audit --no-scripts --no-plugins > "$fixture/output" 2>&1 || status=$?
    if [[ "$expected" == reject && "$status" -eq 2 ]] && grep -Fq "Root composer.json requires php" "$fixture/output"; then
        printf 'PASS: PHP %s %s\n' "$php_version" "$expected"
        return
    fi
    if [[ "$expected" == accept && "$status" -eq 0 ]]; then
        printf 'PASS: PHP %s %s\n' "$php_version" "$expected"
        return
    fi
    cat "$fixture/output" >&2
    printf 'FAIL: PHP %s expected %s; Composer exit %s\n' "$php_version" "$expected" "$status" >&2
    return 1
}

# The technical range is declared by the package. Security patch floors apply to the
# interpreter that runs CI (check-php-patch-floor.php), not to this constraint.
while read -r version expected; do
    check_version "$version" "$expected"
done <<'BOUNDS'
8.4.26 reject
8.4.27 accept
8.5.0 reject
8.5.11 reject
8.5.12 accept
8.6.0 reject
BOUNDS
