#!/usr/bin/env bash
# Negative and positive tests for check-artifact-contents.sh (with check-release-documents.php) and
# verify-published-artifact.sh. Everything runs offline in a throwaway package with its own target,
# tag, and a stub Composer for the published install, so no live release document is an input.
set -euo pipefail

scripts="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
work="$(mktemp -d "${TMPDIR:-/tmp}/maatify-artifact-test.XXXXXX")"
trap 'rm -rf -- "$work"' EXIT
target=9.8.7-rc.6
repo="$work/repo"

init() {
    rm -rf -- "$repo" && mkdir -p "$repo"/{src,schema,examples,docs/guides,tests,scripts/ci} && cd "$repo"
    git init -q . && git config user.email t@example.invalid && git config user.name t && git config commit.gpgsign false
    printf '%s\n' '/tests export-ignore' '/scripts export-ignore' '/.gitattributes export-ignore' > .gitattributes
    echo '{"name":"maatify/php-product","description":"Fixture.","license":"proprietary"}' > composer.json
    printf 'This artifact targets `maatify/php-product:%s`. Once published:\n\ncomposer require maatify/php-product:%s\n' "$target" "$target" > README.md
    printf '# Changelog\n\n## [Unreleased]\n\n## [%s]\n\n- Change.\n\n```\n## [%s] - 2020-01-01\n```\n\n## [9.8.7-rc.5] - 2020-01-01\n' "$target" "$target" > CHANGELOG.md
    printf 'This artifact targets `maatify/php-product:%s`, unpublished at qualification.\n' "$target" > SECURITY.md
    printf 'This reference describes release target `%s`.\n' "$target" > PRODUCT_PACKAGE_REFERENCE.md
    printf 'This artifact targets release candidate `%s`.\n' "$target" > llms.txt
    echo License > LICENSE; echo Guide > docs/guides/USAGE_GUIDE.md; echo '<?php' > src/A.php
    echo 'SELECT 1;' > schema/product.sql; echo '<?php' > examples/01.php; echo '<?php' > tests/T.php
    cp "$scripts/verify-published-artifact.sh" scripts/ci/
}
commit() { git add -A && git commit -q -m t; }
replace() { php -r '[, $f, $a, $b] = $argv; $s = file_get_contents($f); if (!str_contains($s, $a)) { exit(9); } file_put_contents($f, str_replace($a, $b, $s));' "$@"; }

# expect <label> <text the output must contain, or PASS> <command...>
expect() {
    local label=$1 text=$2 status=0; shift 2
    "$@" > "$work/output" 2>&1 || status=$?
    if [[ "$text" == PASS ]]; then
        [[ $status == 0 ]] || { cat "$work/output" >&2; echo "FAIL: gate rejected $label" >&2; exit 1; }
        echo "ok: accepts $label"
    else
        [[ $status != 0 ]] || { echo "FAIL: gate accepted $label" >&2; exit 1; }
        grep -qF -- "$text" "$work/output" || { cat "$work/output" >&2; echo "FAIL: wrong reason for $label" >&2; exit 1; }
        echo "ok: rejects $label"
    fi
}
archive_gate() { bash "$scripts/check-artifact-contents.sh" "$(git rev-parse HEAD)" "$@"; }
documents_gate() { php "$scripts/check-release-documents.php" "$repo" "$target"; }

# Archives: both real archives of a commit.
init; commit
expect 'a consistent artifact for its target' PASS archive_gate "$target"
expect 'the structural check without a target' PASS archive_gate
expect 'another target' 'RP-ID-TARGET mechanical FAIL' archive_gate 9.8.7-rc.7
expect 'an inexact target' 'Not an exact release target' archive_gate '^9.8'
expect 'an abbreviated SHA' 'Usage:' bash "$scripts/check-artifact-contents.sh" "$(git rev-parse --short HEAD)" "$target"
init; echo '/LICENSE export-ignore' >> .gitattributes; commit
expect 'a missing required file' 'Missing or changed required file' archive_gate "$target"
init; echo '/README.md export-subst' >> .gitattributes; echo '$Format:%H$' >> README.md; commit
expect 'a file changed by the archive' 'Missing or changed required file' archive_gate "$target"
init; echo x > unexpected.txt; commit
expect 'an unexpected file' 'Unexpected git archive path' archive_gate "$target"
init; echo '{}' > docs/auth.json; commit
expect 'a credentials file' 'Disallowed git archive path' archive_gate "$target"
init; printf -- '-----BEGIN %s KEY-----\n' PRIVATE > docs/note.md; commit
expect 'private key content' 'private key in git archive' archive_gate "$target"

# Release documents: one wrong claim at a time.
document_case() {
    local label=$1 text=$2 file=$3; init
    replace "$file" "$4" "$5"
    expect "$label" "$text" documents_gate
}
init; expect 'the fixture documents' PASS documents_gate
document_case 'another package name' 'RP-MANIFEST mechanical FAIL' composer.json maatify/php-product maatify/other
document_case 'a README for the previous version' 'RP-ID-TARGET mechanical FAIL' README.md "targets \`maatify/php-product:$target" 'targets `maatify/php-product:9.8.7-rc.5'
document_case 'an install command for the previous version' 'RP-INSTALL mechanical FAIL' README.md "require maatify/php-product:$target" 'require maatify/php-product:9.8.7-rc.5'
document_case 'an install command without a version' 'RP-INSTALL mechanical FAIL' README.md "require maatify/php-product:$target" 'require maatify/php-product'
document_case 'a premature release date' 'RP-CL-STRUCT mechanical FAIL' CHANGELOG.md "## [$target]"$'\n' "## [$target] - 2020-02-02"$'\n'
document_case 'a missing changelog section' 'RP-CL-STRUCT mechanical FAIL' CHANGELOG.md "## [$target]"$'\n' ''
document_case 'a duplicated changelog section' 'RP-CL-STRUCT mechanical FAIL' CHANGELOG.md '- Change.' "## [$target]"
document_case 'a target section below an older release' 'RP-CL-STRUCT mechanical FAIL' CHANGELOG.md '## [Unreleased]' '## [9.8.7-rc.4] - 2020-01-01'
document_case 'a link to a release that does not exist' 'RP-CL-STRUCT mechanical FAIL' CHANGELOG.md '- Change.' "[$target]: https://example.invalid"
document_case 'a support table that lists the target' 'RP-SEC-LIFECYCLE mechanical FAIL' SECURITY.md 'This artifact' "| $target | Yes |"$'\n''This artifact'
document_case 'a security policy without the target' 'RP-SEC-LIFECYCLE mechanical FAIL' SECURITY.md 'targets' 'mentions'

# Published artifact: the stub Composer installs the tagged archive, with one fault at a time.
mkdir "$work/bin"
cat > "$work/bin/composer" <<'STUB'
#!/usr/bin/env bash
set -euo pipefail
[[ "$1" == update ]] || exit 0
fault=$(cat "$(dirname "$0")/fault")
[[ "$fault" != unavailable ]] || exit 1
mkdir -p vendor/composer vendor/maatify
cp -R expected vendor/maatify/php-product
[[ "$fault" != changed ]] || echo changed >> vendor/maatify/php-product/README.md
[[ "$fault" != missing ]] || rm vendor/maatify/php-product/LICENSE
sha=$(cat "$(dirname "$0")/sha"); version=9.8.7-rc.6; mode=dist
[[ "$fault" != source ]] || mode=source
[[ "$fault" != version ]] || version=9.8.7-rc.5
[[ "$fault" != reference ]] || sha=0000000000000000000000000000000000000000
printf '{"packages":[{"name":"maatify/php-product","version":"v%s","installation-source":"%s","install-path":"../maatify/php-product","dist":{"type":"zip","url":"https://example.invalid/a.zip","reference":"%s"},"source":{"reference":"%s"}}]}' \
    "$version" "$mode" "$sha" "$sha" > vendor/composer/installed.json
STUB
chmod +x "$work/bin/composer"
init; commit; git tag "v$target"; git rev-parse HEAD > "$work/bin/sha"
published_case() {
    echo "$3" > "$work/bin/fault"
    expect "$1" "$2" env PATH="$work/bin:$PATH" bash scripts/ci/verify-published-artifact.sh "$target" "${4:-$(git rev-parse HEAD)}"
}
published_case 'a published dist that matches the tag' PASS none
published_case 'an uninstallable version' 'CHANNEL FAULT' unavailable
published_case 'a source install' 'CHANNEL FAULT' source
published_case 'another installed version' 'CHANNEL FAULT' version
published_case 'another dist reference' 'CHANNEL FAULT' reference
published_case 'changed installed content' 'CONTENT FAULT' changed
published_case 'a missing installed file' 'CONTENT FAULT' missing
echo x >> src/A.php; commit
published_case 'a tag on another commit' 'does not identify the qualified' none
echo 'Release artifact gates self-test passed.'
