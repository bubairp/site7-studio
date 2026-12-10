# 60. Design packages (switchable designs)

## 1. Purpose

A site keeps its content and CMS structure and can switch its whole look between installed **designs**, the way WordPress switches themes. A design is **frontend only**: templates, CSS/JS, fonts and images. It reads the same fields as every other design and never adds fields, sections or entry types; anything new in the CMS goes into the Theme (`49`) for every design.

The **default design** is the site's own `templates/` and `frontend/` (on Site7 Engine: "Editorial", handle `default`). It is never a package and is always there to fall back to.

Status (2026-10-22): phases 1 (loader, setting, preview links) and 2 (package type, build, catalog, versions endpoint) are built. Install/update, the Appearance screen and release steps follow (§7).

## 2. A design on disk

```
designs/<handle>/
  design.json      name, version, contract version, reference
  DESIGN.md        the design's rules (colours, type, components)
  templates/       only the files it changes, same paths as templates/
  frontend/src/    laid out like the theme package's frontend/src:
    css/<handle>.css   Tailwind entry: the site's app.css + the design's role tokens
    js/<handle>.js     optional: the design's own script, runs after the theme's JS
    images/            optional: images the CSS (url('../images/…')) or JS (import) uses
web/designs/<handle>/    the build (Vite manifest, CSS, JS, img, fonts)
```

Designs made before 2026-10-29 keep their sources in `src/` instead of `frontend/src/`; `vite.design.mjs`, `build-designs.mjs`, `DesignBuilder` and `scripts/design.sh` read `frontend/src/` first and fall back to `src/`, so those still build. Images reach the build only through the CSS or JS (Vite hashes their names into `img/`); a template can't point at them by path.

`contract` in `design.json` names the Theme template structure the design was written for, as a label; no code reads it. **Contract 1** (Theme 1.5.0+): detail pages are split into data (`entries/channels/<type>.twig`, not overridden) and markup (`_layouts/detail/<type>.twig`, overridable), with the shared `_components/page-style.twig` and `_components/listing-filter.twig` (Site7 Engine `DESIGN.md` §11 "Detail layouts" lists the variables a layout gets). Whether a design actually works on a site is checked file by file instead (§4c): overrides the site never renders (`DesignReachability::forSite()`) and templates the design includes that the site lacks (`missingForSite()`, Activate refused). Raise the number only when the Theme changes that structure in a way older designs can't follow, and say what changed here.

Built in `frontend/` with `DESIGN=<handle> npx vite build --config vite.design.mjs`: the same entries as the site's own build, with `./css/app.css` swapped for the design's CSS, so templates keep calling `craft.vite.script('src/index.js')`. When the design has `js/<handle>.js`, the site entry's import of the theme's `main.js` is swapped for a module that imports `main.js` and then the design's script (the `site7-design-script` plugin in `vite.design.mjs`), so it runs after the theme's JS in the same bundle. A design's script should keep to its own interaction; behaviour every design needs belongs in the theme. A site whose Theme predates this builds the design without its script.

Designs restyle through **role tokens** (Site7 Engine `frontend/src/css/theme.css`, `DESIGN.md` §2): `--surface`, `--surface-alt`, `--surface-dark`, `--line`, `--text-strong/-body/-muted`, `--on-dark`, `--primary` (CTA fill), `--on-primary`, `--accent` (accent text and strokes), heading weight/tracking/`<em>` style, `--quote-weight`. CMS library colours that are the default design's palette render as roles through the host's `|roleColor` Twig filter.

## 3. Which design a request renders

`services/design/DesignLoader::register()`, called from `Site7Studio::init()` after Craft has initialised. First match wins (`DesignLoader::resolve()`, unit-tested):

1. a **signed preview link**, `?site7Design=<token>` (`DesignLoader::previewUrl()`, console `site7-studio/design/preview-url <handle> [--hours=24]`): `Security::hashData()` over the handle and an expiry. Works without Dev Mode or a login, so a client can look before anything is activated;
2. `?design=<handle>` in **Dev Mode** (`?design=default` previews the site's own templates while another design is active, caches off like any preview);
3. the **`activeDesign` setting** (project config). `SITE7_DESIGN` in `.env` overrides it through `config/site7-studio.php`; `default` means the site's own templates;
4. the default design.

A handle must match `^[a-z0-9][a-z0-9-]{0,63}$`; a design without `designs/<handle>/templates` renders the default.

With a design chosen:
- `designs/<handle>/templates` becomes the site templates path **and** the `@templates` alias, and `templates/` is registered as a site template root without a prefix, so a missing file falls back to the site's own. Setting only the path is not enough: Craft resets it to `@templates` on every template-mode change, and a plugin rendering a CP template mid-page (the SEO plugin, in `<head>`) would switch the rest of the page back. Where a plugin registered a template root that `templates/` also has as a folder (`payment-gateway` → `templates/payment-gateway/`), the site's folder goes first in that root (`DesignLoader::siteRootsFirst()`): Craft tries longer root keys before `''`, so the plugin's bare templates would otherwise replace the site's own while a design is active.
- The Vite plugin is pointed at `web/designs/<handle>/.vite/manifest.json` (dev server off).
- Previews switch template caching off for the request and send `Cache-Control: no-store`: `{% cache %}` keys don't know the design.

**Only page requests.** Console, CP and action requests keep `templates/`, because installs and updates write into `@templates` / `getSiteTemplatesPath()` there (`LibraryUpdater::applySection`, owned files, `PackageUpdatePlanner::resolveAbsolutePath`).

**Base theme package (2026-10-27, Theme in vendor phase 1, branch `feature/theme-vendor`).** When the Composer package `site7/theme` is installed, its `templates/` (`extra.site7.templates` in its composer.json; `DesignLoader::themeTemplatesPath()`, through `Composer\InstalledVersions`) is the last site template root on **every** request, CP and console included, so emails and previews find it too. Lookup order: `designs/<active>/templates` → `templates/` → `vendor/site7/theme/templates`. `siteRootsFirst()` takes the bases in that order, so a plugin root such as `payment-gateway` also loses to the theme's folder of that name. A site without the package renders as before. Installs and updates still write into `templates/` (bought extra blocks stay there). Verified on Site7 Engine: 154 templates moved to the package, 77 pages in Default and Harbor render the same HTML, built CSS identical. **Frontend (phase 2):** the package's `frontend/src` holds the base CSS (`css/site7.css` entry, which also adds the theme's templates and JS as Tailwind sources) and all theme JS (`js/main.js`). The site's `frontend/src` keeps the entries templates load by path (`src/index.js`, `src/icons.js`, `src/js/pages/*.js`, one-line imports through the `@site7-theme` Vite alias), `css/app.css` (`@import 'tailwindcss'`, then the theme, then site rules) and the safelist. The theme's npm imports resolve from the site's `node_modules` (`resolve.dedupe` = the site's package.json dependencies). `DesignBuilder` counts the theme's `frontend/src` in its "build older than sources" check and in `frontendHash` (prefix `site7-theme/`). Site and Harbor builds came out byte-identical. **Core blocks and delivery (phase 3):** the 22 core blocks stay Section packages, for their fields. Their template is the theme's: `DesignLoader::blockTemplate()` gives the site's own `templates/_blocks/<handle>.twig`, else the theme package's, and Sync From Source, imports and the Tailwind safelist read it from there. On a site with the package, installing a core block writes no copy into `templates/_blocks/` (`CraftResourceService`), and a Library update leaves it out and drops an old tracking row (`PackageFileUpdater`); a site's own copy is updated as before. The Theme package carries `site7/theme` as a bundled path repository (`themes/site7-theme`, docs/49 §2d), so customers get it with the Theme and no other Composer source; its locked reference is the theme's git commit, and `vendor/` is reinstalled when that changes. A Theme install or update reloads Composer's `InstalledVersions` after Composer runs (`DesignLoader::reloadInstalled()`), so blocks installed in the same process see the new package. On Site7 Engine `themes/site7-theme` is a git submodule (deploy and CI check it out); Vite's `@site7-theme` alias falls back to it when `vendor/` has no package. **Overrides and designs (phase 4):** a design's base is the site's own template, else the theme's (`DesignLoader::baseTemplateDirs()`/`firstFile()`): `DesignBuilder::overrides()` records that file's checksum, `DesignReachability::includedBy()`/`forSite()` read includers from both layers (the site's copy hides the theme's), and `DesignService::changedBases()` compares against both. Before this, Harbor built on Site7 Engine recorded all 10 overrides without a base and no includers. A site changes one theme file with `php craft site7-studio/theme/override <path>` (`ThemeOverrides`): it copies the package's file into `templates/<path>` (never over an existing one) and records its checksum and the theme version in `templates/_site7/overrides.json`, which goes into git with the copy. `theme/overrides` lists each override as current, changed (the theme changed the file since: the copy hides that), removed (the theme dropped it) or untracked (a copy not in the ledger); the CP Updates screen shows the ones to review. **Existing sites (phase 5):** the Theme update that brings the package already removes the Theme-shipped templates a site didn't edit; `php craft site7-studio/theme/migrate [--dry-run]` (`ThemeMigration`) handles the rest. Per site file at a path the theme has (recorded overrides left alone): same bytes as the theme's, deleted with its `site7_installed_files` row; as installed (its row's checksum) but older than the theme's, kept until a Library update brings it level, since the newer template may use fields the site's block lacks (run Library updates first, then migrate); anything else, an edit, kept and recorded as an override of the theme's file as it is now. It backs up the database and `templates/` first. `release.sh` runs it on site7-qa after the updates. Verified on site7-qa: 13 block copies deleted and pages unchanged; with 3 edits added, 11 deleted, the 3 edits kept as overrides and still rendered.

Activating a design (phase 4) must clear template caches: with caching on, a switch without clearing shows a mix of both designs (verified 2026-10-22).

## 4. Decisions (2026-10-22)

- Designs are installed, updated and **activated on the development site** and deployed; servers stay content-only (`CRAFT_ALLOW_ADMIN_CHANGES=false`), so on them the Appearance screen lists designs and preview links only.
- Package handle: `design-<handle>` (e.g. `design-canopy`).
- Customers get designs from the Library (Commerce24, signed, plan check, priced like packs). `.s7pkg` upload is for the team only: admin + Dev Mode, signature required.
- Designs don't count toward a plan's package limit. After a downgrade an active paid design keeps working without updates, but can't be activated again once switched away.
- Built output: servers build `web/designs/<handle>` at deploy, like the main frontend (`DESIGN=<handle> npx vite build --config vite.design.mjs`), so `web/designs/` stays out of git; the package still ships a build so a design works on the development site right after install. This also keeps a design's JS current with the Theme's.

## 4a. The package (phase 2, 2026-10-22)

`site7-studio/design/build <handle>` (`services/design/DesignBuilder`) builds `packages/design-<handle>/` from `designs/<handle>/` and `web/designs/<handle>/`, in a staging folder swapped in at the end (`ThemeBuilder::startStaging()` / `commitStaging()`, keeping version, name and price):

```
manifest.json   type "design", requires {themes: [<the Theme on this site>]}
design.json     the design's design.json + formatVersion, theme {handle, version},
                frontendHash (frontend/src JS), overrides {path: checksum of
                templates/<path> now, or null for a file only the design has},
                includedBy {override: [templates that include it by its literal
                name]} (DesignReachability::includedBy(); overrides reached only
                through a computed name - blocks, card variants - have none)
README.md       the design's DESIGN.md
files/designs/<handle>/       templates, frontend/src (or src), design.json, DESIGN.md
files/web/designs/<handle>/   the build
```

The build refuses: an invalid handle; a `design.json` with another handle; no `templates/`; no build, or a build older than `designs/<handle>/frontend/src` (or `src`) or `frontend/src`; a build missing entries the site's own manifest has; any file that could run as code or reconfigure the server (`.php` and friends anywhere in the name, `.htaccess`, `.user.ini`, `web.config`, shell scripts) or a symlink (`DesignBuilder::forbiddenFiles()`). It never runs npm. `version` in the design's `design.json` is only the first version; `library/publish` raises it from then on.

Distribution: `design` is a `LibraryDistribution::KINDS` type (marker `design.json`), its `design.json` goes into the catalog metadata as `library` (Theme version, overrides), it downloads right after the Theme, and `LibraryDistribution::versions($handle)` lists the published versions (`GET /marketplace/versions/{handle}`, `52` §5; console `site7-studio/design/versions <package>`).

A Canopy package is about 4.6 MB, mostly the bundled icon font.

## 4b. Install, update, version, remove (phase 3, 2026-10-22)

All of these run on the development site only (`allowAdminChanges`, `DesignInstaller::assertCanChangeFiles()`), then the result is deployed.

- **Install** (`DesignInstaller::install()`, through `PackageManagerService::installPackage()`; console `site7-studio/design/install <package>`, which downloads it first when it isn't in the Library): `files/designs/<h>` → `designs/<h>`, one `InstalledFileBaselineService` row per file with the package's checksum. A file of the same name already here with other content is the site's: kept and reported, never overwritten. `files/web/designs/<h>` replaces `web/designs/<h>` whole (written next to it, then swapped). Status `installed`.
- **Never `enabled`.** `enablePackage()` refuses designs: which design is live is the `activeDesign` setting, and a plan change disables enabled packages, which must never change a live site's look.
- **Update** (`LibraryUpdater` → `DesignUpdater::apply()`, order: right after the Theme): each design file through `LibraryUpdater::decide()` with the baseline row's checksum (it travels with the database; the previous Library copy is the fallback). Untouched here → the new version's; edited here → kept ("kept your version"); gone upstream → deleted if untouched, else kept. The build is replaced whole. Any failure puts `designs/<h>` and `web/designs/<h>` back from a copy taken first.
- **Any version** (`LibraryUpdater::changeVersion()`, console `site7-studio/design/version <package> <version>`): checks the version is published (`versions()`), then the same path with that version (`updatePackage()` now downloads `$update['to']`), so going back works with the same rule.
- **Remove** (`DesignInstaller::remove()`, through `uninstallPackage()` / `removePackage()`; console `site7-studio/design/remove <package>`): refused for the active design. Untouched files are deleted, edited ones kept and reported, the build deleted, baseline rows removed, status `available` (it stays in the Library).
- **Signed only.** `PackageImportService::checkSignature()` refuses any archive containing a `design` that isn't signed by a trusted key, on every path in (download, upload, local repository). Uploading one (`MarketplaceController::actionImportUpload()`) also needs an admin in Dev Mode.
- **A design that only restyles** has no `templates/` after install (archives drop empty folders): the loader recognises a design by `designs/<h>/design.json` and then only swaps the CSS/JS.
- **Minimum Theme (2026-10-29).** A site builds its designs with the `frontend/` tooling its Theme brought (§4d), so a design that needs newer tooling names the lowest Theme with it: `design.json` `minimumThemeVersion`. `DesignBuilder` sets it to `ThemeVersion::DESIGN_FRONTEND_LAYOUT` (`1.9.0`, raised by hand) for a design with `frontend/src`, the first layout older `vite.design.mjs` / `build-designs.mjs` can't build (they'd skip it at the next deploy). Install (`DesignInstaller::install()`) and update / any version (`DesignUpdater::apply()`) refuse an older installed Theme through `DesignInstaller::assertThemeVersion()`, before any file changes ("needs the Theme 1.9.0 or newer; … Update the Theme first."). `LibraryUpdater::availableUpdates()` marks such an update `needsTheme`, unsupported, and the run skips it, as with `needsStudio`; it compares against the Theme as it will be after the Theme update in the same run (updates apply the Theme first), so Theme and design update together. A site without a Library Theme has nothing to compare and isn't gated. Commerce24 doesn't filter by Theme version (it isn't sent); the site's check is what stops it, so the same design also gets `minimumSite7Version` `1.2.0` (`StudioVersion::DESIGN_THEME_GATE`) in its manifest: Commerce24 never offers it to a Site7 Studio from before the check (docs/52 §5). `ThemeVersion` mirrors `StudioVersion` (docs/52 §5); test `ThemeVersionTest`.

Verified 2026-10-22 on site7-qa (Theme 1.3.1, the stand-in): versions listed; installed from Commerce24 (signature `c24-local`, 3 + 35 files, 3 baseline rows); a preview link renders Canopy, 14 pages 200; remove kept an edited `DESIGN.md` and deleted the rest; reinstall kept it again; an unsigned design archive is refused. With 0.1.1 published (a changed `canopy.css` and `DESIGN.md`): `library/updates` lists it; the update changed `canopy.css` and the build and kept the edited `DESIGN.md` ("kept your version"); `design/version … 0.1.0` went back with the same result, and forward again; no backup folder left behind.

## 4c. Appearance screen (phase 4, 2026-10-22)

Site7 Studio → **Appearance** (`site7-studio/appearance`, `AppearanceController`, permission `manageDesigns`, template `appearance/index.twig`, model `DesignService::designs()`): one card per design: the default first, then designs in the Library (installed, or authored here in `designs/<handle>`), then designs the Commerce24 catalog offers. A Library record of a design Commerce24 no longer offers, not installed and not authored here, gets no card (`DesignService::isWithdrawnLeftover()`; nothing is hidden while the catalog can't be reached). Each card shows the version (installed / latest), plan status, and warnings: built on another Theme version (for an installed design its own build; for one that isn't installed the catalog's latest, since that's what Install brings, not an older copy left in the Library); base templates that changed since the design was built (`DesignService::changedBases()` over `design.json` `overrides`, the design's copy hides those changes); overrides this site never renders because none of their recorded includers still includes them, e.g. a customer's older or edited `entries/channels/blog.twig` from before the detail-layout split (`DesignReachability::forSite()` over `includedBy`, includers resolved as the loader renders them, design first; packages without `includedBy` aren't checked; `design/install` and `design/version` print the same lines); templates the design's own files include by name that this site lacks, e.g. `_components/page-style` from a newer Theme (`DesignReachability::missingForSite()`: the design's file, else Craft's site template resolution, so plugin template roots count; names built with `~` are skipped) - **Activate is refused** while any is missing (`DesignService::activate()`, the card hides the button, console `design/activate` fails), Preview still works; `designs/<handle>` missing.

Actions:
- **Preview**: `appearance/preview` redirects to a signed 24-hour preview link (works on read-only servers).
- **Activate** (immediate, `DesignService::activate()`): refused when admin changes are off, when `SITE7_DESIGN` overrides the setting, when the design isn't on disk, and for a paid design no longer in the plan unless it's already the active one. Saves `activeDesign` with `Settings::mergeWithStored()` and clears template caches (`TagDependency::invalidate(cache, 'template')` + element caches), then fires `DesignService::EVENT_AFTER_ACTIVATE_DESIGN`. `DesignService::registerProjectConfigListener()` clears the same caches when a deploy (`craft up`) applies a changed `activeDesign`.
- **Install / Update to … / Use version / Remove**: background jobs (`siteKitJobs->start()` with the console commands of §4b) with the live progress page, like Library updates. Install shows only when the design isn't on disk, so a design authored on this site is never overwritten; on the authoring site (it has `scripts/design.sh`) such a card says so and names the script that builds and publishes it.
- Read-only environments show the list and Preview, with "install and activate on your development site, then deploy".

Verified 2026-10-22 on Site7 Engine in headless Chromium (logged in with `users/impersonate`): the screen renders; Activate on Canopy saved `activeDesign: canopy` and the site switched to Canopy's build; Activate on Default switched back.

## 4d. Release and deploy (phase 5, 2026-10-22)

- **Every server builds its designs.** The site's `frontend/package.json` `build` script runs `build-designs.mjs` after its own build: every `designs/<handle>` with `frontend/src/css/<handle>.css` (or `src/css/<handle>.css`) is built with `vite.design.mjs` into `web/designs/<handle>`. A deploy that runs `npm run build` (Site7 Engine's `pipelines/deploy.sh`, customer servers) builds the designs installed there with the JS it has, so no deploy script needs to know about designs. `npm run build:designs` builds only the designs. Both files are in `frontend/`, so they reach customer sites with the Theme.
- **Never in git.** `DesignInstaller` writes `web/designs/.gitignore` (`*`, `!.gitignore`) the first time it installs a design, so a customer repository never tracks built output whatever its root `.gitignore` says; Site7 Engine also ignores `/web/designs`. `designs/<handle>` (the design's source and the customer's edits) is tracked and deployed.
- **`scripts/release.sh`** (Site7 Engine): `check` validates each `designs/*/design.json`; `build` runs `npm run build` (designs included) and `design/build` per design; `publish` publishes design packages like the others; `test` (existing customer) installs each design on site7-qa from Commerce24, opens every page through a preview link, activates it, activates the default again and removes it (`qa_designs`). Console `site7-studio/design/activate <handle|default>` exists for this.

## 4e. Default colours and fonts in Theme Settings (2026-12-10)

A design names its own colours and fonts in `design.json`, the same values its CSS sets on `:root`:

```json
"defaults": {
  "colours": {"primary": "#2142e7"},
  "fonts": {"body": "\"Inter Variable\", \"Inter\", system-ui, sans-serif", "heading": "…", "button": "…"}
}
```

Roles: colours `primary`, `secondary`, `info`, `success`, `warning`, `danger`, `light`, `dark`, `bodyBg`, `bodyText`, `link`, `linkHover`; fonts `body`, `heading`, `button` (the Theme Settings fields `colorPrimary` … `fontButton`, `ThemeDefaults::COLOURS`/`FONTS`). `DesignBuilder` keeps the key in the package's `design.json`.

Theme Settings (the Single `themeSettings`) relate each role to a Color Library or Font Library entry, and the Theme's `_dynamic-css.twig` puts them over the design's CSS. So `ThemeDefaults::apply($old, $new)` moves a role to the new design's default only when nobody chose it (`ThemeDefaults::plan()`):
- empty, or still the previous design's default: set to the new default, or emptied when the new design has none (switching to the default design empties them all, so the default's CSS shows);
- already the new default: nothing;
- anything else was chosen on the site: kept, and said so.

A colour is the library entry with that hex, a font the one with that `fontFamily`; one is added when the library has none ("Harbor primary"; "Inter", or "Josefin Sans (Meadow)" when the title is taken). The library sections come from the Theme Settings fields' sources. Fonts are stored without quotes (`Inter Variable, Inter, system-ui, sans-serif`) because `_dynamic-css.twig` HTML-escapes the value; a family keeps its quotes only when it needs them. Theme Settings is saved once, with a revision note, so a revision brings the old values back. A site without Theme Settings (or without these fields) is left alone.

It runs in `DesignService::activate()` before the switch is saved (the Activate flash message and `design/activate` say what changed and what was kept: `ThemeDefaults::summary()`), and in the project-config listener after a deploy applies a changed `activeDesign`, since content isn't deployed (after the request, logged; a no-op where activate() already ran; not when `SITE7_DESIGN` sets the design).

For the look not to change, `_dynamic-css.twig` sets only what the CSS reads as variables: since 2026-12-10 it no longer sets `--swiper-theme-color` (theme.css makes it `var(--primary)`, a design may point it elsewhere) and its heading rule covers h1–h4 and `.block-heading-title`, not h5/h6 (the body font in `base/typography.css`).

Verified 2026-12-10 on Site7 Engine: harbor, meadow, altitude, default in turn, then harbor and default through `project-config/apply`; the dynamic CSS matched each design's `:root` values and was empty again on the default. Tests: `tests/unit/services/design/ThemeDefaultsTest`.

## 5. Important classes

`services/design/DesignLoader` (`register()`, `resolve()`, `validHandle()`, `previewUrl()`, `previewHandle()`), `services/design/DesignService` (`designs()`, `activate()`, `clearCaches()`, `changedBases()`), `services/design/ThemeDefaults` (`forDesign()`, `read()`, `plan()`, `apply()`, `summary()`), `controllers/AppearanceController`, `services/design/DesignInstaller` (`install()`, `remove()`, `replaceBuild()`), `services/design/DesignUpdater` (`apply()`), `LibraryUpdater::changeVersion()`, `services/design/DesignBuilder` (`build()`, `forbiddenFiles()`, `isAllowedFile()`, `overrides()`, `entries()`, `frontendHash()`), `models/packages/DesignPackage`, `models/Settings::$activeDesign`, `console/controllers/DesignController` (`preview-url`, `build`, `versions`), `LibraryDistribution::versions()`, `services/support/ThemeVersion` (`satisfies()`, `installed()`, `DESIGN_FRONTEND_LAYOUT`). Tests: `tests/unit/services/design/DesignLoaderTest`, `DesignBuilderTest`, `tests/unit/services/support/ThemeVersionTest`.

## 6. Known limitations

- A design's build contains the site's frontend JS as it was when it was built. Servers rebuild designs with `npm run build` at deploy (§4d), so this only matters between installing on the development site and the next build there; `design.json` `frontendHash` records which JS a published build has.
- A design's copy of a template hides later Theme or block updates to that file.

## 7. Planned phases

2. ~~Package type `design`~~ (done, §4a). Still open: the versions endpoint in the Laravel Commerce24 app.
3. ~~`DesignInstaller` / `DesignUpdater`, signature required~~ (done and verified, §4b).
4. ~~Appearance screen~~ (done, §4c).
5. ~~Release and deploy~~ (done, §4d).
