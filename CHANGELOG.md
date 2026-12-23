# Changelog

All notable changes to this package are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Changed

- Widen the Composer PHP requirement to the technical range `^8.4`, and verify PHP 8.6 in CI. `1.0.0-rc.2` declared `>=8.4.27 <8.5.0 || >=8.5.12 <8.6.0`, whose patch bounds were security floors. Every PHP version it admits stays admitted. Composer no longer rejects older PHP 8.4 and 8.5 patches, so keep the PHP runtime on a current security patch.

## [1.0.0-rc.2] - 2026-12-23

### Changed

- Require published Persistence Stable `^1.2` and verify the `1.2.0` floor in the consumer harness. Update any application-level Persistence trial pin and re-resolve the application lockfile. See [application upgrades](docs/verification/CI_GATES.md#persistence-dependency-verification).
- Keep the pinned engineering standards out of the distributed Git and Composer archives.
- Evaluate Product visibility once per query and scope metadata-only writes to their owner and target rows.

### Compatibility changes

- This release candidate needs an empty database with its own `schema/product.sql`. Timestamp columns are now UTC `DATETIME(6)` and the Content and Image Assignment identity keys changed. Reading a `1.0.0-rc.1` timestamp raises `ProductPersistenceException`. There is no data migration. Keep the old database separately for a rollback. `1.0.0-rc.1` reads stored timestamps in the Host Clock's timezone, so with a timezone other than UTC it can read the UTC values of this version as different instants. See [Upgrading from 1.0.0-rc.1](docs/guides/USAGE_GUIDE.md#upgrading-from-100-rc1).
- A paginated read on an idle autocommit connection now runs in its own read-only transaction. Inside a Host transaction it uses that transaction and leaves it open.
- Paginated reads now accept only an exact `PDO` or `Pdo\Mysql` connection with the default statement class that is not persistent. A PDO subclass, a custom `PDO::ATTR_STATEMENT_CLASS`, or a persistent connection raises `InvalidPaginationQueryException` before any SQL. Give the factory a plain connection for services that paginate. Unconfirmed reads raise `PaginationExecutionException` instead of `ProductPersistenceException`. See [Page read ownership](PRODUCT_PACKAGE_REFERENCE.md#15-pagination-and-list-bounds).
- Paginated reads need serialized use of the PDO during the call and no pending `SET TRANSACTION` on an idle session. After any exception once the read has started, including a mapping failure, stop using the connection and its aliases until you independently settle the scope and establish safe reuse, or retire them. Product does not expose Persistence's settlement receipt. [Host upgrade steps](docs/guides/USAGE_GUIDE.md#upgrading-paginated-reads-to-persistence-12).
- Pagination keeps the `ASC`/`DESC` backing values and JSON. The actual PHP case names are now `Asc`/`Desc`. Switch case-name consumers to backing values and invalidate or migrate old PHP-native serialized pages before upgrading. See [Pagination](PRODUCT_PACKAGE_REFERENCE.md#15-pagination-and-list-bounds).
- After a mutation throws inside a Host-owned transaction, roll back the whole transaction unless you independently confirmed local undo and safe continuation. Update catch-and-commit paths to handle the error at the outer transaction boundary. In either ownership mode, retire the PDO when settlement or safe reuse cannot be confirmed and reconcile uncertain writes before retrying. See the [Host failure rule](PRODUCT_PACKAGE_REFERENCE.md#17-atomicity-locking-and-transactions).
- If a zero-row Ordering move cannot finish settling its nested savepoint, Persistence Stable forwards the original PDO exception or raises `TransactionExecutionException` when PDO returns `false`. With acknowledged settlement, the zero-row result still raises `ProductPersistenceException` in Product. Update callers that catch only `ProductPersistenceException` and follow the transaction failure rule before retry or connection reuse. [Host upgrade steps](docs/guides/USAGE_GUIDE.md#upgrading-ordering-to-persistence-stable).
- Ordering allocation through `getNextPositionForUpdate()` stops after 64 locking tail reads by default when no two consecutive reads agree. It raises `OrderingExecutionException` with reason `TAIL_READ_LIMIT_EXCEEDED`. The first Variant of a new Product uses the plain next-position read. Keep writers to the same Product under the aggregate lock and apply the transaction failure rule before retrying.

- Correct the documented guarantee of `updateDisplayOrder()` for Variants, Options, Option Values, and Image Assignments. The `1.0.0-rc.1` interface comments said that a move keeps positions contiguous. A move shifts only the rows in the affected range by one, and gaps left by soft deletion can remain. The runtime behavior is unchanged. Rely on the relative order, not on contiguous positions. See [Ordering](PRODUCT_PACKAGE_REFERENCE.md#14-ordering).

### Fixed

- Distinguish NULL and collated text in Content and Image Assignment identities.
- Preserve clock instants during repeated local hours using UTC `DATETIME(6)`, and reject malformed stored timestamps. Use the [fresh schema](schema/README.md#install) that ships with this release candidate.
- Preserve typed duplicate conflicts with localized MySQL diagnostics.
- Keep page counts and row selection consistent on autocommit connections, and bound concurrency-test worker waits.
- Finish Product-owned pagination reads and writes without starting a new transaction or closing the PDO session, including when the Host sets MySQL `completion_type` to chain or release. For writes this applies to an exact `PDO` or `Pdo\Mysql` object.

## [1.0.0-rc.1] - 2026-11-14

### Added

- Consumer pagination for visible Variants, Options, Option Values, and exact-scope Image Assignments.

- Build Consumer services from the same `ProductFactory::forHost()` configuration, using the Host connection for reads.

- Consumer Product lookup by code and management Variant lookup by SKU or barcode, with the existing visibility and deleted-state rules.

- `ProductFactory::forHost()` configures Management services together and opens one shared owner-lookup PDO on demand.

- Management builders that discover an owner by identity accept an optional same-primary `ownerLookupPdo` for mutations inside an older Host snapshot. The main PDO retains all locks, writes, and transaction control.

- Product reconfiguration requires the editor’s expected configuration revision. A stale save raises a typed conflict and leaves the newer configuration intact.

- MySQL schema `schema/product.sql`: ten `maa_product_` tables for Product, Variant, Option, Option Value, Content, Image Role, and Image Assignment, with foreign keys, case-sensitive status checks, exact-scope uniqueness, and a database-enforced rule that a soft-deleted Image Assignment is never the default.
- Separate Management and Consumer contracts for every capability: `{Capability}\Management\Service\*ManagementServiceInterface` for creation, lifecycle, and management reads, and `{Capability}\Consumer\Service\*ConsumerServiceInterface` for the consumer-visible reads, which write nothing; Image Roles have a Management contract only. Commands and management criteria live under `Management\Command` and `Management\Criteria`, consumer criteria under `Consumer\Criteria`, and result DTOs, enums, exceptions, and value objects stay at the capability level.
- Product creation: `ProductManagementServiceInterface::create()` writes an inactive Product and its single active empty-composition Variant atomically, including inside a Host-owned transaction (operation-local savepoint).
- Product reads: `ProductConsumerServiceInterface::getById()` (active, not deleted) and `ProductManagementServiceInterface::getByIdForManagement()` with `ProductDeletedStateEnum`.
- Variant reads: `VariantConsumerServiceInterface` (`getById`, `listByProductId`) and `VariantManagementServiceInterface` (`getByIdForManagement`, `listByProductIdForManagement`), `VariantDTO` with its composition pairs, bounded list criteria, and `VariantNotFoundException`; `ProductFactory::createVariantManagementService()` and `createVariantConsumerService()`. Consumer reads hide every Variant of a Product while an active Value of an active Option is represented by no active valid Variant.
- Variant composition resolution: `VariantConsumerServiceInterface::resolveByComposition()` with `VariantCompositionCriteriaDTO` and `OptionValueSelection`; a structurally invalid selection is `ProductInvalidArgumentException`, an invisible Product is `ProductNotFoundException`, a valid composition with no visible Variant is `VariantNotFoundException`, and a stored fingerprint that does not match its pairs is `ProductPersistenceException`.
- Product reconfiguration: `ProductManagementServiceInterface::reconfigure()` with `ReconfigureProductCommand`, `ReconfigureOptionTarget`, `ReconfigureVariantTarget`, and `ProductReconfigurationResultDTO`; one atomic Product-local operation over a complete target state, explicit reuse of historical and soft-deleted Variant identities, the simple/configurable transitions, and `VariantCompositionConflictException`.
- Lifecycle commands: Product `updateStatus`, `softDelete`, `restore`; Variant `updateStatus`, `softDelete`, `restore`; and `ProductBusinessRuleException` (`FC-INV`) for a soft-deleted row, a soft-deleted owner chain, or an invariant the operation would break.
- Options and Option Values: `OptionManagementServiceInterface` and `OptionValueManagementServiceInterface` (`create`, `softDelete`, `restore`, `getByIdForManagement`), their commands, DTOs, status enums, and named failures; `ProductFactory::createOptionManagementService()`, `createOptionConsumerService()`, `createOptionValueManagementService()`, and `createOptionValueConsumerService()`.
- Consumer reads (`OPT-R2`, `OVL-R2`, `IAS-R2`): `OptionConsumerServiceInterface::listVisibleByProductId()`, `OptionValueConsumerServiceInterface::listVisibleByOptionId()`, and `ImageAssignmentConsumerServiceInterface::listVisibleByExactScope()` with `OptionVisibleListCriteriaDTO`, `OptionValueVisibleListCriteriaDTO`, and `ImageAssignmentExactScopeCriteriaDTO`; Options and Values follow the Variant visibility rule from one shared SQL source, and images are read in one exact scope without inheritance or default selection.
- Management lists, search, and pagination: an unpaginated list (`maxResults` 1 to 100) and a `maatify/php-persistence` page (20 by default, at most 100) for Products, Variants, Options, Option Values, Image Roles, and Image Assignments, with their list criteria and collection DTOs; a literal substring search on the Product code; `getByCodeForManagement()` and `getByKeyForManagement()`; and exact image-assignment criteria (`ImageAssignmentTargetFilter`, `ImageAssignmentRoleFilter`, `ImageAssignmentLanguageFilter`, `ImageAssignmentPlatformFilter`) that keep an omitted dimension distinct from `NULL`. Every unpaginated list limit is bound as an integer parameter.
- Ordering commands (`VAR-05`, `OPT-05`, `OVL-05`, `IAS-06`): `updateDisplayOrder()` on the Variant, Option, Option Value, and Image Assignment Management services with `UpdateVariantDisplayOrderCommand`, `UpdateOptionDisplayOrderCommand`, `UpdateOptionValueDisplayOrderCommand`, and `UpdateImageAssignmentDisplayOrderCommand`, delegated to the shared `maatify/php-persistence` Ordering API within one scope. A restored Option, Option Value, Variant, or Image Assignment (including a Variant restored by reconfiguration) takes the end of its live scope, because a newer row may hold its old position; this differs from `php-category`.
- Variant SKU and barcode (`VAR-01`): `VariantManagementServiceInterface::updateIdentifiers()` with `UpdateVariantIdentifiersCommand` and `VariantIdentifierChange` (`unchanged`, `set`, `clear`), `VariantSkuAlreadyExistsException`, and `VariantBarcodeAlreadyExistsException`; values are unique across all Variants under the collation, reserved by soft-deleted Variants, and released when replaced or cleared.
- Content: `ProductContentManagementServiceInterface`, `OptionContentManagementServiceInterface`, and `OptionValueContentManagementServiceInterface` (`create`, `update`, `softDelete`, `restore`, `getByIdForManagement`, `listForManagement`, `paginateForManagement`) and the matching `*ContentConsumerServiceInterface` (`listVisible`), with their commands, DTOs, list criteria, `ContentLanguageFilter` and `ExactContentLanguage`, and named failures; a `create{Owner}ContentManagementService()` and `create{Owner}ContentConsumerService()` per owner on `ProductFactory`. The `(owner, language)` identity is unique across soft-deleted history, the last required name or label cannot be removed, and reads are exact with no fallback.
- Image Roles and Image Assignments: `ImageRoleManagementServiceInterface` (`create`, `updateStatus`, `softDelete`, `restore`, `getByIdForManagement`) and `ImageAssignmentManagementServiceInterface` (`create`, `setDefault`, `clearDefault`, `softDelete`, `restore`, `getByIdForManagement`), their commands, DTOs, and named failures; `ProductFactory::createImageRoleManagementService()`, `createImageAssignmentManagementService()`, and `createImageAssignmentConsumerService()`.
- Standalone Option and Option Value status changes (`OPT-02`, `OVL-02`): `OptionManagementServiceInterface::updateStatus()` and `OptionValueManagementServiceInterface::updateStatus()` lock the Product's whole configuration, reject a soft-deleted row or owner, treat the current status as a no-op, and reject with `ProductBusinessRuleException` any change that would break `INV-01` to `INV-07`, writing nothing.
- Restore as default (`IAS-07`): `ImageAssignmentManagementServiceInterface::restoreAsDefault()` restores a soft-deleted assignment as the default of its exact scope at the end of the scope's order, under the `setDefault()` preconditions, and raises `ImageAssignmentDefaultConflictException` instead of replacing a live default; a duplicate on the default-scope unique key maps to the same exception.
- `ProductFactory` as the framework-agnostic construction entry point, with a `create{X}ManagementService()` for every capability and a `create{X}ConsumerService()` for every capability with a consumer read.
- Public failures: `ProductCodeAlreadyExistsException`, `ProductNotFoundException`, `ProductInvalidArgumentException`, and `ProductPersistenceException`, all implementing `ProductExceptionInterface`.
- Consumer documentation: Usage Guide, runnable examples for every capability, and `llms.txt`.
- Approved Contract Inventory in the Package Reference: capability IDs, structural invariants, management and consumer behavior, collation evidence for every text identity, and the compatibility record with `maatify/php-category`.
- Verification: Unit and real-MySQL Integration suites, including concurrent reconfiguration and concurrent default replacement with separate processes, a Consumer Verification Harness that smoke-executes the examples, and the CI `Final Gate`.

### Changed

- Changed the Product package license from MIT to proprietary. The `LICENSE`, Composer metadata, and README now reflect the proprietary license.

[1.0.0-rc.2]: https://github.com/Maatify-ltd/php-product/releases/tag/v1.0.0-rc.2
[1.0.0-rc.1]: https://github.com/Maatify-ltd/php-product/releases/tag/v1.0.0-rc.1
