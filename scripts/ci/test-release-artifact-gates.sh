#!/usr/bin/env bash
# Negative and positive tests for check-artifact-contents.sh (with check-release-documents.php) and
# verify-published-artifact.sh. Everything runs offline in a throwaway package with its own target,
# tag, and a stub Composer for the published install, so no live release document is an input.
set -euo pipefail

scripts="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
work="$(mktemp -d "${TMPDIR:-/tmp}/maatify-artifact-test.XXXXXX")"
trap 'rm -rf -- "$work"' EXIT
# The one source of the fixture identity, also for the stub Composer. Other versions below are faults.
package=maatify/php-product
target=9.8.7-rc.6
repo="$work/repo"

init() {
    rm -rf -- "$repo" && mkdir -p "$repo"/{src,schema,examples,docs/guides,tests,scripts/ci} && cd "$repo"
    git init -q . && git config user.email t@example.invalid && git config user.name t && git config commit.gpgsign false
    printf '%s\n' '/tests export-ignore' '/scripts export-ignore' '/.gitattributes export-ignore' > .gitattributes
    printf '{"name":"%s","description":"Fixture.","license":"proprietary"}\n' "$package" > composer.json
    printf 'This artifact targets `%s:%s`. Once published:\n\ncomposer require %s:%s\n' "$package" "$target" "$package" "$target" > README.md
    printf '# Changelog\n\n## [Unreleased]\n\n## [%s]\n\n- Change.\n\n```\n## [%s] - 2020-01-01\n```\n\n## [9.8.7-rc.5] - 2020-01-01\n' "$target" "$target" > CHANGELOG.md
    printf 'This artifact targets `%s:%s`, unpublished at qualification.\n' "$package" "$target" > SECURITY.md
    printf 'This reference describes release target `%s`.\n' "$target" > PRODUCT_PACKAGE_REFERENCE.md
    printf 'This artifact targets release candidate `%s`.\n' "$target" > llms.txt
    echo License > LICENSE; echo Guide > docs/guides/USAGE_GUIDE.md; echo '<?php' > src/A.php
    echo 'SELECT 1;' > schema/product.sql; echo '<?php' > examples/01.php; echo '<?php' > tests/T.php
    cp "$scripts/verify-published-artifact.sh" "$scripts/release-evidence.php" scripts/ci/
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
document_case 'another package name' 'RP-MANIFEST mechanical FAIL' composer.json "$package" maatify/other
document_case 'a README for the previous version' 'RP-ID-TARGET mechanical FAIL' README.md "targets \`$package:$target" "targets \`$package:9.8.7-rc.5"
document_case 'an install command for the previous version' 'RP-INSTALL mechanical FAIL' README.md "require $package:$target" "require $package:9.8.7-rc.5"
document_case 'an install command without a version' 'RP-INSTALL mechanical FAIL' README.md "require $package:$target" "require $package"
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
here=$(dirname "$0")
if [[ "$1" == check-platform-reqs && "$(cat "$here/fault")" == platform ]]; then exit 1; fi
[[ "$1" == update ]] || exit 0
fault=$(cat "$here/fault"); package=$(cat "$here/package"); version=$(cat "$here/target"); sha=$(cat "$here/sha")
[[ "$fault" != unavailable ]] || exit 1
mkdir -p vendor/composer vendor/maatify
cp -R expected "vendor/$package"
[[ "$fault" != changed ]] || echo changed >> "vendor/$package/README.md"
[[ "$fault" != missing ]] || rm "vendor/$package/LICENSE"
[[ "$fault" != symlink ]] || { mv "vendor/$package/LICENSE" outside; ln -s "$PWD/outside" "vendor/$package/LICENSE"; }
mode=dist
[[ "$fault" != source ]] || mode=source
[[ "$fault" != version ]] || version=9.8.7-rc.5
[[ "$fault" != reference ]] || sha=0000000000000000000000000000000000000000
printf '{"packages":[{"name":"%s","version":"v%s","installation-source":"%s","install-path":"../%s","dist":{"type":"zip","url":"https://example.invalid/a.zip","reference":"%s"},"source":{"reference":"%s"}}]}' \
    "$package" "$version" "$mode" "$package" "$sha" "$sha" > vendor/composer/installed.json
STUB
chmod +x "$work/bin/composer"
init; commit; git tag "v$target"; git rev-parse HEAD > "$work/bin/sha"
echo "$package" > "$work/bin/package"; echo "$target" > "$work/bin/target"
qualified=$(git rev-parse HEAD)
retained="$work/evidence"
archive_gate "$target" > "$retained"
echo "evidence acceptance target=$target sha=$qualified record=https://example.invalid/acceptance" >> "$retained"
published_case() {
    echo "$3" > "$work/bin/fault"
    expect "$1" "$2" env PATH="$work/bin:$PATH" bash scripts/ci/verify-published-artifact.sh "$target" "$(git rev-parse HEAD)" "${4:-$retained}"
}
published_case 'a published dist that matches the tag' PASS none
published_case 'an uninstallable version' 'observed=installation cause=UNDETERMINED' unavailable
published_case 'a source install' 'observed=identity cause=UNDETERMINED' source
published_case 'another installed version' 'observed=identity cause=UNDETERMINED' version
published_case 'another dist reference' 'observed=identity cause=UNDETERMINED' reference
published_case 'changed installed content' 'observed=content cause=UNDETERMINED' changed
published_case 'a missing installed file' 'observed=content cause=UNDETERMINED' missing
published_case 'a symbolic link with the same bytes' 'observed=file-type cause=UNDETERMINED' symlink
published_case 'a runtime without the platform requirements' 'observed=environment cause=ENVIRONMENT' platform

# Retained evidence: each defect stops the check before the (faultless) install.
evidence_case() {
    php -r '[, $from, $to, $a, $b] = $argv; $s = preg_replace($a, $b, file_get_contents($from), 1, $n); if ($n !== 1) { exit(9); } file_put_contents($to, $s);' \
        "$retained" "$work/broken" "$2" "$3"
    published_case "$1" 'observed=qualification-input cause=UNDETERMINED' none "$work/broken"
    ! grep -q 'channel=Packagist' "$work/output" || { echo "FAIL: installed despite $1" >&2; exit 1; }
}
published_case 'a missing evidence file' 'observed=qualification-input' none "$work/absent"
evidence_case 'evidence without the Lead acceptance reference' '/^evidence acceptance.*\n/m' ''
evidence_case 'an acceptance reference for another target' '/^(evidence acceptance target=)\S+/m' '${1}9.8.7-rc.5'
evidence_case 'an acceptance reference for another commit' '/^(evidence acceptance \S+ sha=)\S+/m' '${1}0000000000000000000000000000000000000000'
evidence_case 'evidence for one archive only' '/^(evidence file .* archive=composer .*\n)+/m' ''
evidence_case 'a missing file hash' '/^evidence file .* path=README.md\n/m' ''
evidence_case 'another file hash' '/(archive=git sha256=)[0-9a-f]{8}/' '${1}00000000'
evidence_case 'a conflicting extra hash' '/^(evidence file .* sha256=)[0-9a-f]{8}(.*\n)/m' '$0${1}00000000$2'
echo x >> src/A.php; commit
published_case 'a tag on another commit' 'observed=qualification-input' none
echo 'Release artifact gates self-test passed.'
