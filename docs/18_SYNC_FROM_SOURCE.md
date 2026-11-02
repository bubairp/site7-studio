# 18 — Sync From Source

## 1. Purpose

Document how a Section/Page package's stored content is refreshed from its live Craft origin, and why this is the ONLY direction sync flows (never live→package→live in one action).

## 2. What It Does

`SectionUpdateService::diff()`/`updateInPlace()` (Section packages) re-reads the live Craft resource the package was originally imported from, compares it against the package's stored copy, and — only if different — overwrites the package's stored copy and creates exactly one new version.

`PageUpdateService::diff()`/`updateInPlace()` (Page packages) gives the same guarantee since 2026-10-05 — see §5a.

## 3. Current Status

**Implemented.**

## 4. Architecture

```
Live Craft Entry Type (Section package) / Entry (Page package)
   ↓
diff(): detectFields() + diffTwig() [Section] / field-value diff [Page]
   ↓
   ├── no differences → no-op, no version created
   └── differences found →
         updateInPlace():
           overwrite package's fields.yaml/matrix.yaml/template.twig (or field-value store)
           ↓
           VersionManagerService::createVersion() (bump base resolved via its private resolveBumpBaseVersion()) → exactly ONE new version,
           even if multiple things changed (fields AND Twig AND owned files)
```

## 5. Execution Flow

1. `SectionUpdateService::diff($package)`:
   - `detectFields($entryType)` (reused verbatim from `MatrixEntryTypeImportService`) vs. package's stored `fields.yaml`.
   - `diffTwig()` — live `_blocks/{handle}.twig` checksum vs. package's `template.twig` checksum (`PackageArchiveHelper::computeFileChecksum()`).
   - `diffOwnedFiles()` (Step 8.2) — for each `manifest.ownedFiles` entry, live target file checksum vs. package's stored source-file checksum.
   - Returns a structured diff result; caller decides whether to proceed.
2. `updateInPlace($package)` — only called if `diff()` reported changes:
   - Rewrites `fields.yaml`/`matrix.yaml` if fields changed.
   - `copyTemplateTwigFromLiveSource()` (shared with import) if Twig changed.
   - `syncOwnedFilesFromLiveSource()` (Step 8.2) if any owned file changed.
   - All three checked together — **one combined "did anything change" decision**, so multiple simultaneous changes still produce exactly one version, never one-per-file.
   - `VersionManagerService::createVersion()` + `recordVersion()`.

**`PageUpdateService` does NOT mirror this shape — see §5a.**

## 5a. Page Packages (aligned 2026-10-05)

**Fixed.** `PageUpdateService::updateInPlace()` now mirrors `SectionUpdateService`:

- It first recaptures read-only (no asset files copied) and compares with the stored copy (`compare()`: entryFields + demoContent key by key, plus the `requires.sections` list, key order ignored). Nothing changed → it returns without writing anything: no file, no asset copy, no source-hash update, no version.
- On a change it recaptures again with asset copying, writes the manifest, and creates **one** version through `VersionManagerService::createVersion()` — a semver bump (keys added/removed = minor, values changed = patch) with an archive, so it can be rolled back.
- The recapture now captures values exactly like the import (`TemplateGeneratorService::extractFieldValues()`): Assets as descriptors, relation queries skipped. `EntrySourceHasher::extractScalarFieldValues()` stored `"craft\elements\db\ElementQuery"` for every relation field, so the first sync after an import always looked changed and wrote those class names into the package. Repeated blocks are no longer de-duplicated in `requires.sections`, matching the import.
- Verified live on Site7 Engine with a temporary import of Home: no difference right after import, two unchanged syncs → no version and no file change, a stale stored value → exactly one version (1.0.1, with archive), then unchanged again. Test package removed.

Version rows written by the old code before this fix still have no `archivePath` and can't be rolled back.

The old behaviour, for reference — `PageUpdateService::updateInPlace()` was a structurally different, non-conformant path:

- **No change-detection gate.** Unlike `SectionUpdateService::updateInPlace()`, it does not call `diff()` internally and has no early-return when nothing changed. It unconditionally overwrites `manifest.json`'s `entryFields`/`demoContent`/`requires`/`dependencies`/`excludedFields` on every invocation (lines 86-100).
- **Always creates a version row**, even when the recaptured content is byte-identical to what's already stored (lines 110-116) — there is no "did anything change" branch.
- **Bypasses `VersionManagerService` entirely.** It constructs `new PackageVersionRecord()` directly rather than going through `VersionManagerService::createVersion()` or `MarketplaceService::recordVersion()`. Concretely:
  - `version` is set to the package's *current* version string, unchanged — no semver bump logic runs.
  - Because `MarketplaceService::recordVersion()`'s dedup check is never invoked on this path, and `(packageId, version)` has no DB-level uniqueness (see `17_PACKAGE_VERSIONING.md` §7), **repeated syncing of an unchanged Page produces a new duplicate `site7_package_versions` row every time**, all sharing the same version string.
  - `archivePath` is never assigned, so it's `NULL`. `PackageRollbackService::rollback()` requires a non-null, existing `archivePath` or throws — meaning **every version row a Page sync creates is permanently un-rollback-able**, silently.
  - `checksum` is `EntrySourceHasher::computeHash($entry)` — a hash of the live entry's field values — not the sha256 archive/directory checksum (`PackageArchiveHelper::computeDirectoryChecksum()`) used by every other version record in the system.
- **The controller doesn't close the gap either.** `ResourceImportController::actionUpdatePagePackage()` calls `updateInPlace()` directly whenever `confirmed=1` is posted; the `diff()`-backed preview endpoint (`actionDiffPageUpdate()`) is independent and nothing forces the two calls together.

Net effect (before the fix): only Section packages satisfied this document's "no-op unless changed, exactly one version via `VersionManagerService`" guarantee. Both package types do now.

## 5b. Many blocks at once, and template-only changes (2026-10-15)

- **Console:** `php craft site7-studio/library/sync-sections <handle,handle...> | --all [--dry-run]` runs `updateInPlace()` for each imported block package (one with a `SectionImportSourceRecord`). `--dry-run` reports what would change through `SectionUpdateService::pendingChanges()` and writes nothing. `updateInPlace()` and `pendingChanges()` share one detection, `detectChanges()` (fields, `schema.json`, `template.twig`, owned files), so a dry run reports exactly what a sync writes.
- **CP:** Review & Update shows when `PackageAuthoringService::getSectionImportStatus()` reports `updateAvailable`. That used to compare only the Entry Type source hash, so a block whose `_blocks/<handle>.twig` or owned files changed (a restyle) showed no button and could not be synced at all (`43` #50). It now also checks `SectionUpdateService::filesChanged()` (checksums only). The Starter Kit reference resolver (`StarterKitReferenceResolverService`) reads the same flag, so kit drift now includes template changes too.
- **Publish:** `library/publish` (console) warns which imported blocks still differ from the site before publishing, because no build step refreshes blocks.

## 6. Important Classes

**`SectionUpdateService`**
`src/services/import/SectionUpdateService.php`
Important methods: `diff()`, `updateInPlace()`, `diffTwig()`, `diffOwnedFiles()` (added Step 8.2).
Called by: `ResourceImportController::actionSyncSection()` (or equivalent CP action).

**`PageUpdateService`** — `src/services/import/PageUpdateService.php`. `diff()`, `updateInPlace()`. **Non-conformant — see §5a.**

## 7. Data Model

No dedicated table — reads/writes `site7_packages`/`site7_package_versions` (via `VersionManagerService`) and the package's own files on disk.

## 8. Filesystem Impact

**Modified**: `packages/{handle}/fields.yaml,matrix.yaml,template.twig`, and any owned-file source paths — ONLY the package's own stored copies.
**Never touched**: the live `templates/_blocks/*.twig` or any installed owned-file target — sync reads FROM the live site, never writes TO it. Writing to the live site only happens later, via a separate explicit Update action (`19_UPDATE_AND_CONFLICT_HANDLING.md`).

## 9. Events

None dispatched directly by sync (distinct from import, which dispatches `ResourceImportedEvent`).

## 10. Validation and Safety

**No-op guarantee (Section packages only)**: `diff()` returning no changes means `updateInPlace()` is never called — verified live: syncing an untouched Entry Type produces zero new version rows. **This guarantee does not extend to Page packages — see §5a.**

**Single-version guarantee for multi-file changes** (Step 8.2 addition): before Step 8.2, only fields+Twig were part of the combined decision; owned files were bolted on afterward but folded into the SAME `diff()`/`updateInPlace()` decision rather than a parallel one, so a Section with both a Twig edit and a CSS edit still produces one version, not two — live-verified.

**Directionality**: sync is strictly read-from-live, write-to-package. It never writes to the live site. This is a deliberate asymmetry with Update (`19_UPDATE_AND_CONFLICT_HANDLING.md`), which is write-to-live, and exists specifically so a developer's live edits are never silently lost by a sync action — only an explicit Update can push changes live, and even then only through the three-way conflict check.

## 11. Failure Scenarios

| Scenario | Behavior |
|---|---|
| Live Entry Type was deleted since import | `diff()`/`updateInPlace()` would fail loading the source — no specific graceful-degradation code found beyond the standard not-found exception |
| Live `_blocks/*.twig` file deleted since import | `diffTwig()` treats this as a difference (empty/missing vs. stored content) — surfaces as a detected change |
| Sync called on a package with no `SectionImportSourceRepository` provenance row | Not directly supported — sync depends on knowing the live source, which only exists for imported (not hand-authored) packages |

## 12. Developer Change Guide

If adding a new syncable file type: add its diff to `SectionUpdateService::diff()`'s combined decision (mirror `diffOwnedFiles()`'s pattern) — do not create a separate sync action/version per file type.

## 13. Related Features

`13_TEMPLATE_ARCHITECTURE.md`, `14_IMPORT_EXISTING_SECTION.md`, `17_PACKAGE_VERSIONING.md`, `19_UPDATE_AND_CONFLICT_HANDLING.md`, `21_FRONTEND_FILE_OWNERSHIP.md`.

## 14. Known Limitations

Sync depends on the original import provenance row still existing and the live source still existing — no fallback if either was removed.

**Page-package sync (§5a) is architecturally incomplete**: no change-detection gate, no version bump, no `archivePath` (blocks rollback), and a non-standard checksum scheme. Bringing it in line with `SectionUpdateService`'s guarantees is open work, not a documentation gap.
