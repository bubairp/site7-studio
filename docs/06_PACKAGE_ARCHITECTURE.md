# 06 — Package Architecture

## 1. Purpose

Define what a SITE7 package physically is, the difference between package *source* and *installed* resources, and the complete lifecycle every other document in this set details one stage of.

## 2. What It Does

A package is a directory (`packages/{handle}/`) containing a `manifest.json` plus type-specific content. It is Site7 Studio's own managed, portable unit of reusable Craft content.

## 3. Current Status

**Implemented.**

## 4. Architecture

```
packages/{handle}/
├── manifest.json          # REQUIRED - single source of truth for metadata (07_PACKAGE_MANIFEST.md)
├── README.md               # Human-readable description (auto-generated for imports)
├── fields.yaml             # Section packages: captured field definitions
├── matrix.yaml             # Section packages: Entry Type/block definition
├── template.twig           # Section packages: REAL rendering Twig, mirrored from templates/_blocks/
├── preview/
│   ├── preview-data.yaml
│   └── preview.{png,jpg,...}
├── demo/                   # (Some package types) demo content
├── resources/               # (Some package types) additional bundled resources
└── frontend/                # ONLY present if the package explicitly owns frontend files (21_FRONTEND_FILE_OWNERSHIP.md)
                             # or captured whole-environment frontend config (Website/Starter Kit packages)
```

**Package source vs. installed resources — the core distinction**: everything under `packages/{handle}/` is Site7-owned authoring storage — safe to overwrite wholesale during import/sync/rollback, because no human hand-edits it directly outside the Package Editor/Import flows. What that source *produces* on the host site — Craft Fields, Entry Types, and `templates/_blocks/{handle}.twig` — is genuinely developer-editable live content, and is what every safety mechanism in this documentation set (baseline, three-way conflict, rollback protection) exists to protect. Confusing these two is the most common category of architectural mistake in this codebase's own history.

**Package types** (`src/models/packages/*.php`): `SectionPackage` (`'section'`), `TemplatePackage` (`'template'`), `StarterKitPackage` (`'starter-kit'`), `ThemePackage` (`'theme'`). All actual structure lives in `PackageManifest`, not these ~10-line subclasses.

**Patterns removed (2026-10-05).** The `pattern` type (a reusable group of Sections) was unused and is gone: `PatternPackage`, `PatternInsertionService`, the Pattern Builder (`pattern-builder.js`, `actionSavePattern`), the `get-pattern-blocks` action, and the page builder's "Insert Pattern" button. A Template now requires Sections only. Compatibility: a `requires.patterns` key in an older manifest is ignored (saving a Template in the Builder removes it); a leftover `pattern` package folder is skipped at discovery with a logged warning; `library?type=pattern` links land on Sections. The Content Browser keeps its file and class names (`pattern-browser.js`, `pattern-matrix.js`, `Site7PatternBrowser`, `PatternMatrixBundle`) to avoid churn - they now serve Sections and Templates only (`44`).

## 5. Execution Flow — the complete lifecycle

```
Create/Author (08_PACKAGE_AUTHORING.md)   or   Import (10_PACKAGE_IMPORT.md, 14, 15)
   ↓
Manifest written (07_PACKAGE_MANIFEST.md)
   ↓
First real Version — real archive + checksum (17_PACKAGE_VERSIONING.md)
   ↓
Build/Export (09_PACKAGE_BUILD_AND_EXPORT.md)
   ↓
Publish [optional] (23_MARKETPLACE_ARCHITECTURE.md)
   ↓
Install (11_PACKAGE_INSTALLATION.md)
   ↓
Installed-File Baseline recorded (16_INSTALLED_FILE_BASELINE.md)
   ↓
[developer edits installed files directly]
   ↓
Sync From Source (18_SYNC_FROM_SOURCE.md) — one new version if anything changed
   ↓
Update (19_UPDATE_AND_CONFLICT_HANDLING.md) — safe/conflict-aware
   ↓
Rollback [as needed] (20_ROLLBACK.md)
   ↓
Uninstall / Delete / Detach (12_PACKAGE_UNINSTALLATION.md)
```

```mermaid
flowchart LR
    A["Create/Author\n08"] --> M["Manifest written\n07"]
    B["Import\n10, 14, 15"] --> M
    M --> V1["First Version\n17"]
    V1 --> BX["Build/Export\n09"]
    BX --> P["Publish (optional)\n23"]
    BX --> I["Install\n11"]
    P --> I
    I --> BL["Baseline recorded\n16"]
    BL --> E["developer edits installed files"]
    E --> SY["Sync From Source\n18"]
    SY --> UP["Update\n19"]
    UP --> RB["Rollback (as needed)\n20"]
    RB --> UP
    UP --> UN["Uninstall / Delete / Detach\n12"]
```

## 6. Important Classes

**`PackageManagerService`** — `src/services/PackageManagerService.php`. Package registry; install/enable/disable/remove/delete orchestration. See `11_PACKAGE_INSTALLATION.md`/`12_PACKAGE_UNINSTALLATION.md` for full detail.

**`PackageReader`** — `src/services/engine/PackageReader.php`. Reads `manifest.json` off disk into a `PackageManifest` + the correct `Package` subclass.

**`PackageDiscovery`** — `src/services/engine/PackageDiscovery.php`. Scans a directory for `manifest.json`-bearing subdirectories and populates an in-memory `PackageRegistryInterface` registry (`MemoryPackageRegistry`) — it does NOT touch the database itself. `PackageManagerService::discoverPackages()` then persists that registry's contents into `PackageRecord` rows and clears it — DB persistence is one layer up from `PackageDiscovery`.

## 7. Data Model

`site7_packages` (registry) + `site7_components`/`site7_templates` (type-specific CP metadata). Full detail: `05_DATABASE_ARCHITECTURE.md`.

## 8. Filesystem Impact

**Where the Library is** (2026-10-08): `@packages`, set once from `Site7Studio::getLibraryPath()`. Every path to a package goes through it (`PackageManagerService::getPackagePath()`, the builders, the installers).

| The plugin is… | Library |
|---|---|
| in its own folder (author sites: `plugins/site7-studio`, also when `vendor/` links to it) | `plugins/site7-studio/packages/` |
| installed by Composer in `vendor/` (customer sites) | `storage/site7-studio/packages/` - a Composer update of the plugin never replaces it or refuses because of it |
| any, with the `libraryPath` setting (`config/site7-studio.php`, aliases and `$ENV` work) | that folder |

Packages left in `vendor/site7/studio/packages` by an earlier version are copied to the Library once (marker file `.site7-library`). The plugin's repository doesn't contain `packages/` (`.gitignore`): a site's Library starts empty and every package comes from Commerce24; on Site7 Engine the files stay in `packages/` and are published from there.

**Created**: `packages/{handle}/` and its contents, at creation/import time.
**Modified**: by sync, authoring edits, import overwrite, rollback restore.
**Deleted**: on permanent delete only (`12_PACKAGE_UNINSTALLATION.md`).
**Never touched by this layer directly**: `templates/_blocks/`, owned-file targets — those are the *installed* side, a different concern (`11_PACKAGE_INSTALLATION.md`).

## 9. Events

`ResourceImportedEvent`, `PackageImportedEvent`, `PackageExportedEvent` — see `27_EVENTS_AND_HOOKS.md`.

## 10. Validation and Safety

See each lifecycle-stage document for its own validation layer — there is no single "package validator" covering the whole lifecycle; validation is deliberately scoped per stage (`31_SECURITY_AND_VALIDATION.md`).

## 11. Failure Scenarios

See the specific stage document (e.g. `10_PACKAGE_IMPORT.md` §11, `19_UPDATE_AND_CONFLICT_HANDLING.md` §11) — failure handling is stage-specific, not centralized.

## 12. Developer Change Guide

If you're not sure which document covers the change you want to make, start here and follow the lifecycle diagram in §5 to the matching stage document.

## 13. Related Features

Every other document in this set is, in some sense, "related" — this document is the index for the package lifecycle specifically.

## 14. Known Limitations

See `43_KNOWN_ISSUES_AND_TECHNICAL_DEBT.md` for the consolidated list.
