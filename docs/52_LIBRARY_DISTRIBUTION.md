# 52. Library Distribution through Commerce24

## 1. Purpose

The Library (Section v2 `14` §15, Theme `49`, Template v2 `50`, Library Starter Kit `51`) is authored on the dev site (Site7 Engine) and sold through Commerce24. Customers' sites download only what they need, signed, with Commerce24 deciding who may download what. A customer's fresh Craft install with Site7 Studio starts with an **empty Library**.

## 2. Flow

```
rp-craft                                   Commerce24                        customer site (empty Library)
library/publish ── one archive per ──> POST /marketplace/publish
                   package + metadata      stores archive + listing
                                           GET /marketplace/catalog <─────── Install screen / library/catalog
                                                                             Check: kit -> Theme + Templates -> Sections,
                                                                             entitlements, Craft version, fresh site
                                           GET /marketplace/download/{h} <── Install job: download missing packages,
                                           (signs, refuses unentitled)       verify signature, put in Library
                                                                             then the normal kit install (51 §5)
```

## 3. Author side (`LibraryDistribution::publish()`)

`php craft site7-studio/library/publish [handle,handle]` publishes every distributed Library package (`libraryHandles()`: section with a v2 `schema.json`, theme, template with `template.json`, starter-kit with `starter-kit.json`), or the ones named:

- **Each package alone** (`PackageExportService::exportPackage($handle, false)`). Its requirements are separate listings, so a site downloads each package once, and only if it needs it. A whole-kit archive would be 250 MB+.
- **Metadata** sent with each package (`metadata()`):
  - `name`, `description`, `category`, `pricingType`;
  - `requires`, limited to package keys: `themes`, `templates`, `sections`;
  - `formatVersion`;
  - `library`: the package's own `theme.json` / `template.json` / `starter-kit.json`, without `envKeys`.
- The publish is recorded in publish history. Exported archives stay in `storage/site7-studio/exports/` (archives are immutable, `17`).

**Prices.** `php craft site7-studio/library/pricing <handle> <free|premium|private|enterprise>` sets `pricingType` in `manifest.json`. The Theme, Template and kit builders keep an existing `pricingType` on rebuild (`ThemeBuilder::existingPricingType()`). Publish the package again for Commerce24 to sell it that way.

**Site7 Engine (2026-10-03):** 97 packages (27 Sections, 1 Theme, 68 Templates, 1 kit), 238 MB, published in 56 s.

## 4. Customer side

- **`catalog()`** reads `GET /marketplace/catalog`, keyed by handle. It is cached like every API GET (5 min, invalidated by any POST/PUT through the plugin).
- **`closure($handle, $catalog)`** returns the package plus everything it requires, transitively, and lists any handle missing from the catalog.
- **`check($kitHandle)`** fails on any of these:
  - the kit isn't a catalog Starter Kit;
  - a requirement is missing from the catalog;
  - a package has `entitled: false`;
  - the kit's `craftVersion` differs from this site's.

  It returns the packages to download and their total size.
- **`download($handles)`**, for each package not in the Library:
  1. `Commerce24MarketplaceRepository::fetchPackage()`;
  2. `PackageImportService::validatePackage($path, true)`: a signature is **required**, and checksums are verified (`47`);
  3. `importPackage(['install' => false])` puts it in the Library and records `signatureStatus`, `signatureKeyId` and `verifiedPricingType`;
  4. the downloaded archive is deleted.

  It stops at the first failure.

**Kits** (`KitInstaller`, `51`):
- `validateKit()` on a kit that isn't in the Library runs `validateRemoteKit()`: `check()` plus the fresh-site check. The Theme's own checks run after download.
- `installKit()` downloads first (logged per package in the job), checks the kit again locally, then installs as in `51` §5.
- The Install screen lists Commerce24's Library kits that aren't in the Library (`remoteKits()`): source, price, "Not in your plan". **Check** shows the download count and size.
- Console: `library/catalog`, `library/download <handle>` (download only; `--all`: every package the site is entitled to, theme → sections → templates → kits, skipping what's already in the Library - how a deployed copy of the author site fills its Library), `starter-kit/validate|install <handle>`, which work the same for Commerce24 kits.

**Licence gate** (`commerce/PackageService::canInstallOrEnable()`, `24` §10): it still applies when packages are installed. A downloaded package counts as paid by its **signed** `verifiedPricingType`. Since 2026-10-03 a free Commerce24 package installs without an active plan; it used to need one.

## 5. Commerce24 API (contract for the Laravel app)

All requests send `Authorization: Bearer <api key>`, `X-Site7-Environment`, `X-Site7-Store` and (since 2026-10-27) `X-Site7-Studio-Version` (§5b).

**`POST /marketplace/publish`**. Body: `{handle, type, version, metadata, contentsBase64}`, where `metadata` is as in §3. Store the archive as a file, not in a database column (Templates are tens of MB). Response: `{id, listingUrl}`.

**`GET /marketplace/catalog`**. Response: `{packages: [...]}`, one entry per published package:

```json
{"handle": "rp-craft-starter-kit", "type": "starter-kit", "version": "1.0.0",
 "checksum": "<sha256 of the archive>", "size": 16494,
 "name": "RP Craft", "description": "…", "pricingType": "premium",
 "requires": {"themes": ["rp-craft-theme"], "templates": ["template-contact", "…"]},
 "metadata": {"formatVersion": 2, "library": {"craftVersion": "5.10.8.1", "theme": "rp-craft-theme", "templates": 68, "content": {…}}},
 "entitled": false}
```

`entitled` is computed **for the requesting account**. It is true for free packages; otherwise the package must be purchased or in the current active plan.

**`GET /marketplace/download/{handle}`**. The server must enforce `entitled` (paid and not entitled → `403 {"error": …}`; unknown handle → 404). Sign the archive before serving it (`47` §4, `signature.json` over `bundle-manifest.json`). The response is one of:
- with `Accept` including `application/zip`: the raw archive, `Content-Type: application/zip` (preferred; the plugin sends this `Accept` and streams to disk);
- otherwise: `{"contentsBase64": "…"}`, the original envelope, still accepted.

**`GET /marketplace/versions/{handle}`** (2026-10-22, `60`). Every published version, newest first: `{"handle", "latest", "versions": [{"version", "releaseNotes", "publishedAt", "size", "checksum"}]}`, with the same entitlement rule and 404 as download. `GET /marketplace/download/{handle}?version=` already serves any of them. Implemented in the stand-in (`rp-craft/commerce24/src/Commerce24.php::versions`); the Laravel app still needs it. Read by `LibraryDistribution::versions()`.

**`GET /packages/entitlements`**. `free` should list every free published package; `purchased` and `premium` (plan) as before.

### 5b. Site7 Studio version gate (2026-10-27, required before the site7/theme rollout)

A Theme built on the `site7/theme` package (`49` §2e) removes the core templates from a site; a Site7 Studio from before it can't find them in `vendor/` and the site breaks. So a package version can name the lowest Site7 Studio it works with, and **Commerce24 never offers or serves a version to a site whose Site7 Studio is older**.

- **Request header** `X-Site7-Studio-Version: 1.1.0` on every call: `Site7Studio::RELEASE`, a constant raised by hand (Craft's own plugin version is the Git branch, `dev-main`, so it can't be used). **Missing, or not `MAJOR.MINOR.PATCH`: treat it as `0.0.0`.** Every Site7 Studio from before this sends none, so it never gets a gated version.
- **Publish:** `metadata.minimumSite7Version` (e.g. `"1.1.0"`; absent or empty = no minimum). Store it per version. The Theme and Starter Kit builders set it to `StudioVersion::THEME_PACKAGE` when built on a site with the package.
- **A version is allowed** for a request when it has no minimum, or `version_compare(header, minimum) >= 0` (semantic version order: `1.10.0` > `1.9.0`).
- **`GET /marketplace/catalog`:** per package, the **newest allowed** version (its `version`, `checksum`, `size`, `requires`, `metadata`), not simply the latest. When a newer one isn't allowed, add `"newer": {"version": "1.8.0", "minimumSite7Version": "1.1.0"}`; older plugins ignore the field. A package with no allowed version is left out.
- **`GET /marketplace/download/{handle}`:** without `?version=`, serve the newest allowed version. With `?version=` of a version that isn't allowed: `409 {"error": "<handle> <version> needs Site7 Studio <minimum> or newer; …"}`. Checked after the 404 and entitlement (403) checks.
- **`GET /marketplace/versions/{handle}`:** add `minimumSite7Version` to each version that has one.
- **Packages without a minimum** (every one published before this) are unaffected for every site.

Reference implementation and tests: the stand-in, `rp-craft/commerce24/src/Commerce24.php` (`studioVersion()`, `allows()`, `offeredVersion()`, `catalog()`, `download()`, `versions()`) and `rp-craft/commerce24/tests/gate-test.php` (25 checks: no header, `dev-main`, `1.0.0`, `1.1.0`, `2.0.0`). The Laravel app must pass the same cases before a gated Theme is published to it.

A design can also name the lowest **Theme** it builds with (`metadata.library.minimumThemeVersion`, docs/60 §4b). Commerce24 isn't told the site's Theme version and doesn't filter on it; only the site checks it (`ThemeVersion`), and only from Site7 Studio 1.2.0. So such a design is also published with `minimumSite7Version` `1.2.0` (`StudioVersion::DESIGN_THEME_GATE`, `RELEASE` raised to 1.2.0 on 2026-10-29): the gate above never offers it to an older plugin that would skip the Theme check.

The site checks it too, for archives that arrive another way or a Commerce24 without the gate (`StudioVersion`): import refuses a package whose `minimumSite7Version` is above `RELEASE`, so do the Theme install check and the Theme update, and Updates lists such an update as "update Site7 Studio first" and skips it.

## 5a. Local Laravel Commerce24 (`~/my-project/commerce24`, since 2026-10-05)

A real Laravel 13 implementation of §5 and every endpoint the plugin's commerce services call, for local testing. It's its own DDEV project with a local git repo, and its README explains setup, demo data and how it decides access. Craft sites reach it at `http://ddev-commerce24-web/api` (set through `COMMERCE24_*` in each site's `.env`, read by `config/site7-studio.php`):
- **Site7 Engine** uses the author account. Its key may publish, and the account has the Enterprise plan and licence `C24-AUTHOR-0001`.
- **site7-fresh** uses the Demo Customer account, which starts with no plan.

Unlike the mock, it stores every version, enforces API keys per site, plan website limits and publish rights, refuses a changed re-publish of a version (409), and has an `/admin` area for plans, purchases, licences, keys and prices.

**Verified end to end (2026-10-05):**
- **Author (Site7 Engine):** connection, licence activation and validation, a key from another account refused, plan and customer data. Publishing the whole Library took 35 s for 97 packages (237 MB); changing the kit's `pricingType` to premium released 2.0.2.
- **Customer (site7-fresh), no plan:** the catalog lists 97 packages, the premium kit isn't entitled, and its download is refused (403). A free download's signature checks out (`c24-local`).
- **Customer, Business plan:** the kit downloads and its signature is verified. After cancelling it's refused again. Renew, downgrade, licence transfer and refusing an unknown plan all work.
- **Library update on site7-fresh:** `library/update --all` updated 31 packages (Theme 1.1.0→1.1.1, kit 2.0.0→2.0.2, 29 Templates) in 29 s, all signature-verified, and the kit's `verifiedPricingType` is premium. The pages return 200, and afterwards no updates are left.
- **Plugin screens on Site7 Engine:** all five Account & License tabs, the Marketplace Repository and Settings → Test Connection show live data.
- **Automated tests:** the Laravel app's feature tests (12) cover what's hard to trigger from a site: revoked keys, publish rights and conflicts, purchases, older versions and signatures, website limits.

The mock below is no longer used; the Laravel app replaces it.

## 6. Mock (`rp-craft/mock-commerce24`, local only, git-ignored)

Implements §5:
- archives in `mock-commerce24/archives/<handle>.s7pkg`;
- the Business and Enterprise plans include `rp-craft-starter-kit`.

Start it inside Site7 Engine's web container on all interfaces, so other DDEV sites can reach it at `http://ddev-site7-engine-web:8090` (both sites are on `ddev_default`):

```
ddev exec "nohup php -d memory_limit=-1 -S 0.0.0.0:8090 mock-commerce24/router.php > /tmp/mock-commerce24.log 2>&1 &"
```

## 7. Verified (2026-10-03)

**Setup.** site7-fresh: fresh Craft 5.10.8.1 + Site7 Studio. The Library was emptied (no package files or records). `config/site7-studio.php` was set from `.env`: endpoint `http://ddev-site7-engine-web:8090`, the mock's signing public key.

**Free kit, installed from the CP** (Install → Check → Install, watched in a browser):
- 91 packages (249 MB) downloaded, all `signatureStatus = verified`;
- whole site in 94 s;
- 550 entries, 62 menu items;
- all 68 pages return 200, 57 with Site7 Engine's exact text; the other 11 differ only in related-list order (`51` §6).

**Paid kit** (`premium`), account on Professional:
- the mock refuses the download (403);
- `starter-kit/validate` fails with "'RP Craft' is a paid package that isn't in your plan or purchases";
- after upgrading to Business it installs (1m27s, 91 signed packages), and the kit records `verifiedPricingType = premium`.

## 8. Known limitations

- **Updates** of installed packages (Section, Template, Theme, Library Starter Kit): see `53`.
- **Publishes always send the full archive** (no delta), and the archive versions recorded on publish keep piling up under `exports/`. Only changed packages are published (`53` §3).
- **No retries.** The first failed download stops the install; packages already downloaded stay in the Library, so running the install again only downloads the rest.
- **The real Laravel Commerce24** must implement §5. The mock is not a security reference.

## 9. Important classes

`services/library/LibraryDistribution`, `console/controllers/LibraryController`, `services/commerce/CommerceClient::download()`, `repositories/marketplace/Commerce24MarketplaceRepository::fetchPackage()`, `services/starterkit/KitInstaller::validateRemoteKit()`. Tests: `tests/unit/services/library/LibraryDistributionTest`.

**2026-10-06:** plans (`GET /plans`, `GET /account/plan`) also carry `packageLimit` - packages a site may install beyond its Starter Kit, null = unlimited (`24` §10a).
