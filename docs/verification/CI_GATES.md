# CI gates and local verification

This document maps every required CI gate to the local command that runs the same
verification contract. The governing contracts are `std-ci-workflow` (§2.1, §8,
§11, §16, §19), `std-testing` (§3.2, §3.4), and `std-composer-package` (§21), as
pinned in [`STANDARDS_MANIFEST.md`](https://github.com/Maatify-ltd/php-product/blob/f86f60f04078c648812a86a7f3afec6d3693d376/docs/php-engineering-standards/STANDARDS_MANIFEST.md).
The workflow is [`.github/workflows/ci.yml`](https://github.com/Maatify-ltd/php-product/blob/7d46d06e84ed83189f1e2e797d6dc6b2d087344f/.github/workflows/ci.yml); branch
protection should require only the stable `Final Gate` job.

## Prerequisites

A PHP patch admitted by `composer.json` with `pdo_mysql`, Composer 2.10 or later (the dependency-policy
model), Docker with the Compose plugin, `openssl`, and `bash`. Install development
dependencies once:

```bash
composer update --no-interaction --prefer-dist --no-progress
```

`composer.lock` is not committed. No credential is stored: every run generates a
random, run-scoped database password.

## Release artifact verification

Before a release, run the archive check against the exact committed tree and the exact release target:

```bash
bash scripts/ci/check-artifact-contents.sh "$(git rev-parse HEAD)" <release target>
```

The check generates Git and Composer archives from a clean checkout of that SHA.
It compares the distributed runtime, schema, examples, and required consumer
documents against the commit, and rejects unexpected paths and private keys. It then
checks the release documents inside each archive and prints the target, the SHA, the
archive hash, and a result for each identifier. Without a target the command checks the
archive contents only. The Composer Validate job runs it without a target while `main`
describes a published release, as it does now.

This is the mechanical part of Release Artifact Verification under
[CI Workflow §2.5](https://github.com/Maatify-ltd/php-product/blob/f86f60f04078c648812a86a7f3afec6d3693d376/docs/php-engineering-standards/standards/packages/CI_WORKFLOW_STANDARD.md#25-release-artifact-verification):

| Identifier | Mechanical check | Lead review |
|---|---|---|
| `RP-MANIFEST` | `composer.json` names this package and declares no other version | Not required |
| `RP-FILES`, `RP-DIST` | Required files match the commit and nothing unexpected is present, in both archives | Not required |
| `RP-ID-TARGET` | README, Package Reference, and `llms.txt` state this target and no other | Required |
| `RP-INSTALL` | Every README install command requires this exact version | Required |
| `RP-SEC-LIFECYCLE` | `SECURITY.md` states this target and lists it in no support table | Required |
| `RP-CL-STRUCT` | One undated section for the target, above the earlier releases and without a release link | Not required |
| `RP-NO-FALSE-PUB`, `RP-TIME-SCOPE`, `RP-CL-SEMANTIC` | None | Required |

After both archives pass, the command prints one `evidence file` line for each release-facing
file in each archive, with the target, the SHA, and the file hash. Keep the complete output
of the run on the qualifying `main` commit:

```bash
bash scripts/ci/check-artifact-contents.sh <qualified SHA> <release target> > release-evidence.txt
```

Post those lines in the release work record together with the CI run. Once the Lead has
recorded acceptance for that target and SHA, add the link to it as one more line:

```text
evidence acceptance target=<release target> sha=<qualified SHA> record=<link to the Lead acceptance>
```

A passing command does not qualify a release. Qualification needs the Lead's recorded
review on the same SHA and target, and Full Applicable CI on the actual `main` commit.
The change that prepares the next release passes its exact target to the command in the
Composer Validate job. The change that adds the publication date to the live changelog must
remove that target again, or move the check to the release tag as a historical check under
§2.5.4.

`bash scripts/ci/test-release-artifact-gates.sh` tests this command and the published
artifact command below in a throwaway package, offline: each wrong file, claim, or
installed artifact must be rejected for its own reason.

## Published artifact verification

Run the maintained command on a supported PHP runtime with Composer and the qualified Git tag
available in the clone. Pass the published version, its tag's qualified SHA, and the retained
evidence file described above. For `1.0.0-rc.2`, the evidence lines are in the
[qualification record](https://github.com/Maatify-ltd/php-product/issues/32#issuecomment-7999603015)
and the acceptance reference is the
[Lead acceptance](https://github.com/Maatify-ltd/php-product/issues/32#issuecomment-7999824285). Additional exact prerelease requirements of the
published version can follow:

```bash
bash scripts/ci/verify-published-artifact.sh 1.0.0-rc.2 1129c9255db4ec5f173c67a09f57c70f7b8619df release-evidence.txt
```

Packagist serves the GitHub archive of the tagged commit, so the qualified Git archive is the
expected representation. Before it installs anything, the command requires that:

- the tag identifies the qualified SHA;
- the evidence has every release-facing file of both archives for this target and SHA, and
  each hash matches the qualified Git archive;
- the evidence has one acceptance reference for the same target and SHA, and no conflicting line.
  The command checks that the reference is recorded. It does not judge the review.

It then installs through an isolated Composer home and cache, records the actual installation mode,
references, and installed file hashes, rejects symbolic links and other special files, and compares
the complete installed tree with the qualified archive. Keep its output with the publication
evidence and run the runtime Consumer Harness separately.

Every failure is NOT PASS. `observed` names the failed check. `cause` stays `UNDETERMINED` unless the
check itself proves it, as it does for a runtime that lacks the platform requirements
(`ENVIRONMENT`). Find the cause before acting, and record it with its evidence:

| Recorded cause | Evidence it needs | Action |
|---|---|---|
| Verification input or environment | The tag, the evidence file, the network, or the runtime was wrong | Correct it and repeat the command |
| Distribution channel | The tag and qualified archive are intact, and the metadata, cache, or mirror served something else | Correct the channel and repeat the command. No new release |
| Published content | The immutable published version itself carries the defect, shown apart from the failed install | A new exact release under CI Workflow §2.7 |
| Undetermined | None of these is shown | The result stays NOT PASS |

A file difference alone does not justify a new release.

`1.0.0-rc.1` was published before this evidence format. Its historical check uses the
[command of that time](https://github.com/Maatify-ltd/php-product/blob/239a0ccf2a855672021fd0396b644bca0bca7741/scripts/ci/verify-published-artifact.sh)
with SHA `40d2047b7f4228e8c80c131a790e43df9675ed76` and the additional requirement
`maatify/php-persistence:1.0.0-rc.1`.

## Persistence dependency verification

- **Library requirement.** Product `1.0.0-rc.2` requires `maatify/php-persistence`
  `^1.2`. The supported floor is [Persistence `1.2.0`](https://github.com/Maatify-ltd/php-persistence/releases/tag/v1.2.0)
  at `2b8c10cd4d969d104c424d87b6f5a9cb4425285c`. The published tag and the source
  and dist references in Packagist metadata identify that commit.
- **Consumer Harness.** Run `composer verify:consumer` from the checkout.
  The [Composer fixture](https://github.com/Maatify-ltd/php-product/blob/04dfc4a60c2b15437d191dae1b2e8c9d9a02f440/consumer-verification/composer.json.template)
  installs Product through a path repository and requests exactly Persistence
  `1.2.0` to exercise the floor. It verifies the installed version and revision,
  the absence of the legacy dependency, and the public pagination response from
  clean consumer roots. Both Composer manifests retain `minimum-stability: stable`
  and `prefer-stable: true`.
- **Dependency range.** Run the latest-compatible and lowest-supported dependency
  checks in the gates below. Record the resolved Persistence version with
  `composer show maatify/php-persistence` in each case.
- **Application upgrades.** An explicit Persistence RC pin in the application root
  can keep the old RC selected even with Product's `^1.2` requirement. Remove
  that pin if it was only needed for the trial, or replace it with a stable
  constraint such as `^1.2`. After updating the Product constraint, run
  `composer update maatify/php-product maatify/php-persistence --with-all-dependencies`
  in the application to update its lock file. Verify the resolved stable
  Persistence version with `composer show maatify/php-persistence`.
- **Earlier Product RC.** Product `1.0.0-rc.1` depends on
  Persistence `1.0.0-rc.1` at `34c3b874525d36ae064c162cdd553bc75d18772b`.
  To test that combination, use the install command and the Consumer Harness
  from the `v1.0.0-rc.1` tag.

### Ordering compatibility evidence

The comparison used Product RC.1 with Persistence RC.1, Product main at
`c76a8cece4e60bef577803b8f1356081d4fb8c44` with Persistence RC.2, and the
candidate with Persistence Stable 1.0.0. [R2 contains the comparison and probe](https://github.com/Maatify-ltd/php-product/pull/35#pullrequestreview-6102606536).

| Case | RC.1 and RC.2 | Stable 1.0.0 | Effect on the Product contract |
|---|---|---|---|
| Locked move reports zero affected rows and undo and release succeed | `ProductPersistenceException` | Same | Non-breaking |
| Locked move reports zero affected rows, undo succeeds, and the nested release throws or returns `false` | `ProductPersistenceException` | The original driver exception or `TransactionExecutionException`, respectively | Breaking in this failure path. Preserving the legacy exception type would hide or wrap the original settlement failure. [Host upgrade steps](../guides/USAGE_GUIDE.md#upgrading-ordering-to-persistence-stable) |
| Locking tail reads remain unstable through read 64 | Keeps reading for a stable tail | `OrderingExecutionException` with `TAIL_READ_LIMIT_EXCEEDED` | Breaking in this failure path. Product uses the bound for existing scopes. The first Variant of a new Product uses a plain read. [Ordering contract](../../PRODUCT_PACKAGE_REFERENCE.md#14-ordering) |

## Gates

| Gate | Local command | CI job |
|---|---|---|
| Composer validation | `composer validate --strict` | Composer Validate |
| Running PHP interpreter (a stable release of the expected minor; the installed patch is recorded) | `php scripts/ci/check-php-interpreter.php 8.4` (or `8.5` or `8.6` for the matching interpreter) | Each PHP job |
| Declared PHP constraint boundaries (technical range) | `bash scripts/ci/check-php-constraint.sh` | Composer Validate |
| Git and Composer archives (add the exact target before a release) | `bash scripts/ci/test-release-artifact-gates.sh` then `bash scripts/ci/check-artifact-contents.sh "$(git rev-parse HEAD)"` | Composer Validate |
| Platform requirements | `composer check-platform-reqs` | each dependency job |
| PHP syntax | `bash scripts/ci/check-php-syntax.sh` | PHP Syntax Check |
| Autoload (strict PSR-4) | `composer dump-autoload --optimize --strict-psr` | Static Analysis, Unit, Integration |
| Static analysis (PHPStan max over `src`, `tests`, and `examples`, no baseline or suppressions) | `composer analyse` | Static Analysis (PHPStan, PHP 8.4, 8.5, and 8.6) |
| Coding style (PHP CS Fixer with the non-risky `@PER-CS3x0` rule set, non-mutating) | `composer format:check` | PHP Coding Style |
| Unit suite (no Docker needed) | `composer test:unit` | Unit (PHP 8.4, 8.5, and 8.6) |
| Integration suite on real MySQL | `composer test:integration` (`composer test` runs Unit then the same Integration orchestration) | Integration (PHP x MySQL matrix) |
| Latest compatible dependencies on the actual PHP platform (`config.platform.php` is unset in the disposable CI workspace, so it cannot hide newer versions) | In a disposable copy: `composer config --unset platform.php`, `composer update`, then `composer analyse` and `composer test` | Static Analysis, Unit, and Integration on PHP 8.4, 8.5, and 8.6 |
| Lowest supported dependencies | `composer update --prefer-lowest --prefer-stable` then `composer analyse` and `composer test` | Lowest Supported Dependencies |
| Dependency-policy audit | `composer audit --no-interaction --abandoned=fail` | Composer Security Audit |
| Consumer Verification Harness | `composer verify:consumer` | Consumer Verification Harness |
| Workflow lint (pinned, checksum-verified actionlint) | `bash scripts/ci/install-actionlint.sh <dir>` then `ACTIONLINT_BIN=<dir>/actionlint bash scripts/ci/lint-workflows.sh` | Workflow Lint |
| Whitespace (tracked tree, Markdown included) | `bash scripts/ci/test-whitespace-gate.sh` then `bash scripts/ci/check-whitespace.sh` | Whitespace Verification |

## Integration infrastructure contract

One Compose definition ([`docker-compose.yml`](https://github.com/Maatify-ltd/php-product/blob/f86f60f04078c648812a86a7f3afec6d3693d376/docker-compose.yml)) serves the
Integration suite and the Harness through `scripts/ci/mysql-service.sh`:

- the image tag is the parameter `PRODUCT_TEST_MYSQL_VERSION` (default `8.0.16`, the
  supported minimum; CI also runs `8.0.46`), never a copied definition;
- readiness is the service health check (a TCP `mysqladmin ping`), not a `sleep`;
- there is no `container_name`; each run uses its own Compose project, a loopback-only
  dynamic host port, and `tmpfs` storage, so no state survives and no developer or
  Host database is touched;
- teardown is `docker compose down -v`, on success and on failure; a failed teardown is reported on
  stderr and fails the run, while a failed run keeps its own exit status (logs captured before a
  failed start are diagnostics only);
- the PHP runner stays on the host PHP runtime, so the PHP matrix is truthful;
- the suite runs twice against the same service and then asserts that no test
  database remains.

Integration variables are `PRODUCT_TEST_*` and are set by the orchestration; running
PHPUnit directly without them fails (nothing is skipped). Docker and Compose are
verification-time dependencies only, never consumer runtime dependencies.

## What the suites prove

**Unit** (`tests/Unit`, no infrastructure): command validation including whitespace-only and
encoding cases (Product, Option, Value, Role, Assignment, and reconfiguration commands, the Media Asset identity
contract, composition selections), the composition fingerprint vectors, the in-memory configuration validator,
DTO invariants, Service orchestration with test doubles,
the `ProductPersistenceException` consumer contract, identity stability (no package SQL statement sets an
identity column and no service method replaces one), the digit-string rule used for stored identities (equal to
the `ctype` digit check without requiring that extension) and its range check (a stored identity above
`PHP_INT_MAX` is rejected, not truncated), an unparsable stored timestamp keeping the parser's failure as
the previous exception, every `*DTO` type implementing `JsonSerializable`,
and the Package Reference conformity test, which fails when the "Implemented Public API" table and the code
disagree (a listed type or method that does not exist, an undocumented public method of a service or the
factory, or a public type that is neither listed nor internal) or when a capability row of the inventory names
no method or a method that does not exist.

**Integration** (`tests/Integration`, real MySQL, exact MySQL error numbers):
- `Schema/`: install shape; status casing; code, SKU, barcode, language, platform, and role-key
  uniqueness including soft-deleted history; whitespace-only rejection (space, tab, LF, CR, VT,
  FF, NBSP, U+3000); composite ownership foreign keys; NULL-safe Content and image-assignment identity;
  image-assignment target, scope, and default rules.
- `Runtime/`: the public use cases through the factory, each family through its separate Management
  and Consumer services:
  - Product creation (inactive Product plus one active empty-composition Variant, case-insensitive and
    soft-delete-reserved conflicts) and reconfiguration (transitions, explicit reuse, conflicts, restore,
    failure classes, full rollback), with reconfigured Variants placed after the highest live position of
    the Product, soft-deleted Variants excluded (`ProductCreationTest`).
  - Variant reads (consumer visibility evaluated by the database including the product-wide
    unrepresented-Value rule, management filters, ordering and bounds), composition resolution with its
    four failure classes, and Variant identifiers (SKU and barcode set, replaced, cleared, released,
    classified by the violated key).
  - The lifecycle contract of every family (soft-deleted row, soft-deleted owner chain, restore with the
    saved status and revalidation, inactivity blocking nothing), Option and Option Value creation,
    `updateStatus()`, and ordering commands; restore at the end of the live scope.
  - Content of Products, Options, and Option Values (identity including the unlocalized record and
    soft-deleted history, full-replacement update, the `INV-05` and `INV-06` rules on soft delete, exact
    language selectors, consumer visibility).
  - Consumer reads of Options, Option Values, and exact-scope Image Assignments; management lists,
    Product search under any Host `sql_mode`, business-key reads, and pagination; identity and
    uniqueness under the `utf8mb4_unicode_ci` collation.
  - Connection ownership (`PageReadOwnershipTest`): a second process commits while the filtered
    count is blocked, to verify the owned page keeps one read view. Owned page reads and owned writes
    leave the connection idle and usable under all three `completion_type` settings, on success and
    failure. Explicit and implicit Host transactions retain their ownership and isolation, and
    the server's autocommit state decides over a stale PDO attribute. Pages
    refuse a PDO subclass, a custom statement class, and a persistent connection.
  - Image Roles and Assignments (identity, target integrity, the scope key shared with the Ordering API,
    atomic default replacement, no promotion, `restoreAsDefault()`), and a Role status
    change, deletion, or restore that leaves every assignment column unchanged.
  - Timestamps use UTC `DATETIME(6)` for storage and the reading Clock's timezone in DTOs.
    `ClockTimestampTest` covers microseconds, chronological ordering across the repeated hour in
    `America/New_York`, and a MySQL session timezone different from the Host Clock's.
  - Transactions: rollback of a failed operation the package started; inside a caller-owned
    transaction, savepoint rollback of an operation that fails after its own writes (Product creation
    after both rows, `HostTransactionAtomicityTest`; `reconfigure()` after its status writes and the
    new Variant row, and `setDefault()` after it cleared the previous default,
    `HostTransactionSavepointTest`) and of an operation that fails on its write (Content create and
    soft delete, Variant `updateStatus()`, and `updateIdentifiers()` on a real duplicate key,
    `HostTransactionSavepointTest`), while a `reconfigure()` or `restoreAsDefault()` rejected before
    any write leaves nothing behind (`ProductReconfigurationTest`, `RestoreAsDefaultTest`); in every
    case the Host transaction stays active, the Host's other work is preserved, and the Host's commit
    or rollback decides the rest; locking reads
    that validate the latest committed state inside a Host transaction holding an older snapshot
    (`LockingReadSnapshotTest`);
    owner lookup for identities committed after a Host snapshot, and rollback on the main PDO
    (`OwnerLookupSnapshotTest`); and a real deadlock (driver error 1213) between two Host
    transactions, lost inside a package call, propagated as the original `PDOException` with the Host
    transaction ended on the server (`DeadlockPropagationTest`).
  - Transaction settlement failures (`TransactionSettlementFailureTest`): inject failures at the
    PDO savepoint boundary. Check whether operation writes are undone or remain pending,
    preserve the original exception, and prove that a confirmed full rollback clears pending work.
    Covers a failed package-owned rollback and a failed RELEASE followed by a failed local rollback.
  - `OrderingSettlementFailureTest` runs the real target UPDATE, substitutes a zero row count,
    and exercises the nested release success, driver exception, and false return. It checks
    exception type and identity, unchanged positions, and ownership of the outer transaction.
  - `OrderingTailLimitTest` substitutes changing tail values at the PDO result boundary
    while running the real locking query. It verifies the exception and its metadata after
    64 reads and the absence of a new Option or revision change. It also proves that the
    first Variant uses a single plain next-position read.
  - Real concurrent writers in separate processes and connections, released together by an explicit
    worker barrier and repeated in rounds: creation, reconfiguration of one Product, default
    replacement and restore-as-default within one scope, deactivation of two Variants that are each
    dispensable but not both (one winner, one `FC-INV`), moves of several Options of one Product
    (positions unique and contiguous), activation against deletion of the only Product name (never an
    active Product without a name), one SKU on two Variants (one winner, one typed conflict), and
    `setDefault()` against a move of the scope's current default within one Product (both succeed,
    serialized by the Product lock). Across Products, concurrent `reconfigure()` calls that each add
    a Variant to an already configurable Product, concurrent `restoreAsDefault()` calls, and
    concurrent `setDefault()` calls all succeed with no deadlock; each of these tests fails when its
    locking read is no longer keyed by the locked Product's own identities
    (`ConcurrentCrossProductLockTest`).

Every Runtime test rolls back a transaction left open on the shared connection in its `tearDown()`,
so no transaction leaks into the next test.

**Resolved regressions** each keep a recurrence test in the suites above; there is no separate
`test:regression` entry. Among them: Product creation stays atomic inside a Host-owned transaction
(`HostTransactionAtomicityTest`); the Product code search is escaped independently of the Host
`sql_mode` (the `NO_BACKSLASH_ESCAPES` case of `ManagementListTest`); the identity guard scans every
`UPDATE`, and duplicate keys are classified by key name only (`IdentityStabilityTest`,
`DuplicateKeyTest`, and `VariantIdentifiersTest::testTheConflictIsClassifiedByTheViolatedKeyNotByTheValue`);
the configuration snapshot and the live-default reads record-lock only the locked Product's own rows,
and the three cross-Product paths above no longer deadlock (`ConcurrentCrossProductLockTest`); and a stored
identity above `PHP_INT_MAX` is rejected instead of truncated (`RowHydratorTest`).

## Consumer Verification Harness

`composer verify:consumer` installs the package into an external Composer root (path
repository, copied, not symlinked), loads it only through the production PSR-4 autoloader
(asserting that the public classes resolve from the installed package and that test namespaces
are not autoloadable), installs the delivered `schema/product.sql`, and runs the workflow
`ProductFactory` -> create, name the Product through Content, activate, read the Content as a
consumer (exact language, no fallback), reject deleting the last name of an active Product, prepare
Options and Values with their Content labels, reconfigure, resolve a composition, assign images and
replace the default, soft-delete and restore, against a real MySQL service. It also runs one real
race: four processes of the same harness script, on the same consumer autoloader, released together
by a barrier on stdin, create one Product code; exactly one wins and every other gets the typed
conflict. It runs
twice from clean consumer roots, uses the same Compose lifecycle as Integration, and is part of
the stable `Final Gate`.

## Whitespace gate

`check-whitespace.sh` scans every tracked file in the checked-out tree, so it does
not depend on checkout depth or on the PR base. Non-Markdown files may not end a line
with a blank, and also pass `git diff --check` against the empty tree. Markdown is
scanned too: the only exemption is exactly two trailing spaces after text (a Markdown
hard line break); one space, three or more, a tab, or a whitespace-only line fail.
`test-whitespace-gate.sh` proves, in a throwaway repository, that each defect is
rejected and that clean and hard-break files are accepted.

## Current limits

Not covered, and not claimed:

- The Harness workflow in `consumer-verification/verify.php` exercises the main path only; the other public
  calls are exercised from the installed package by the examples it smoke-executes (`examples/01` to `08`),
  which check their own results. Edge cases and failure classes of those calls are proven by the
  Integration suite.
- There is no separate `test:regression` entry; recurrence tests live in the Unit and Integration suites.
- The deadlock proof covers one shape (two Host transactions locking two Product rows in opposite
  orders, the package call losing); other deadlock shapes are not provoked.
- A deadlock between concurrent operations on different Products is possible: under
  `REPEATABLE READ` the gap locks at the ends of a Product's index ranges can block an insert of a
  neighbouring Product, in particular the first Content of an owner and a change between simple and
  configurable. The Package Reference states it as a transient failure (driver error 1213, the
  `PDOException` propagated unchanged, no write left, the whole transaction retried by the caller or
  the Host); no test provokes it.
- The CI run covers the mechanical part of Release Artifact Verification only. Published
  Artifact Verification runs after the target is published and is not a CI job.

To verify the live branch protection and the required Final Gate, run:

```bash
gh api repos/Maatify-ltd/php-product/rules/branches/main
```
