#!/usr/bin/env bash
# Inspect the Git and Composer archives of a committed tree. With an exact release target, also run
# the mechanical part of Release Artifact Verification on both archives. The Lead's review of the
# release documents and the publication check are separate.
set -euo pipefail

root=$(git rev-parse --show-toplevel)
scripts=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
if [[ $# -lt 1 || $# -gt 2 || ! "$1" =~ ^[0-9a-f]{40}$ ]] || [[ "$(git rev-parse --verify "$1^{commit}")" != "$1" ]]; then
    echo 'Usage: bash scripts/ci/check-artifact-contents.sh <full commit SHA> [exact release target]' >&2
    exit 2
fi
sha=$1
target=${2-}
if [[ $# == 2 && ! "$target" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.-]+)?$ ]]; then
    printf 'Not an exact release target: %s\n' "$target" >&2
    exit 2
fi
workspace=$(mktemp -d)
trap 'rm -rf -- "$workspace"' EXIT

git clone --quiet --shared --no-checkout "$root" "$workspace/source"
cd "$workspace/source"
git -c advice.detachedHead=false checkout --quiet --detach "$sha"
git archive --format=tar --output="$workspace/git.tar" "$sha"
COMPOSER=composer.json COMPOSER_HOME="$workspace/composer-home" COMPOSER_CACHE_DIR="$workspace/composer-cache" \
    composer archive --no-interaction --no-plugins --no-scripts --format=tar --dir="$workspace" --file=composer

git ls-tree -r --name-only "$sha" -- src schema examples > "$workspace/required"
php "$scripts/release-evidence.php" files >> "$workspace/required"

for kind in git composer; do
    tar -tf "$workspace/$kind.tar" > "$workspace/entries"
    mkdir "$workspace/$kind"
    while IFS= read -r entry; do
        path=${entry%/}
        case "$path" in
            docs/php-engineering-standards|docs/php-engineering-standards/*)
                printf 'Governance asset in %s archive: %s\n' "$kind" "$path" >&2; exit 1 ;;
            CHANGELOG.md|LICENSE|README.md|SECURITY.md|PRODUCT_PACKAGE_REFERENCE.md|composer.json|llms.txt|src|src/*|schema|schema/*|examples|examples/*|docs|docs/*) ;;
            *) printf 'Unexpected %s archive path: %s\n' "$kind" "$path" >&2; exit 1 ;;
        esac
        case "/$path/" in
            */../*|*/./*|*/.env*/*|*/.git*/*|*/.idea/*|*/.vscode/*|*/vendor/*|*/composer.lock/*|*/auth.json/*|*.key/|*.pem/|*.pfx/|*.p12/)
                printf 'Disallowed %s archive path: %s\n' "$kind" "$path" >&2
                exit 1 ;;
        esac
    done < "$workspace/entries"
    tar -xf "$workspace/$kind.tar" -C "$workspace/$kind"
    if [[ -n "$(find "$workspace/$kind" ! -type d ! -type f -print -quit)" ]] ||
        grep -rIlE -- '-----BEGIN ([A-Z0-9]+ )*PRIVATE KEY-----' "$workspace/$kind" >/dev/null; then
        printf 'Unexpected file type or private key in %s archive\n' "$kind" >&2
        exit 1
    fi
    while IFS= read -r path; do
        if ! cmp -s "$path" "$workspace/$kind/$path"; then
            printf 'Missing or changed required file in %s archive: %s\n' "$kind" "$path" >&2
            exit 1
        fi
    done < "$workspace/required"
    printf 'Archive contents PASS archive=%s sha=%s\n' "$kind" "$sha"
    if [[ -n "$target" ]]; then
        printf 'RP-FILES RP-DIST mechanical PASS\n'
        php "$scripts/check-release-documents.php" "$workspace/$kind" "$target"
        php "$scripts/release-evidence.php" write "$kind" "$workspace/$kind" "$target" "$sha" >> "$workspace/evidence"
        printf 'Release artifact mechanical checks PASS archive=%s target=%s sha=%s archive_sha256=%s\n' "$kind" "$target" "$sha" \
            "$(php -r 'echo hash_file("sha256", $argv[1]);' "$workspace/$kind.tar")"
    fi
done
# Printed only after both archives pass. Published Artifact Verification reads these lines.
if [[ -n "$target" ]]; then
    cat "$workspace/evidence"
    echo 'Lead review still required: RP-ID-TARGET RP-INSTALL RP-NO-FALSE-PUB RP-TIME-SCOPE RP-CL-SEMANTIC RP-SEC-LIFECYCLE'
fi
