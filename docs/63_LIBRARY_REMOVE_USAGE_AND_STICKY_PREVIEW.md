# 63 — Library live search and Remove, Elements "In use", sticky design preview

Four small features (2026-12-22, branch feature/elements-only). Site7 Engine docs/28 describes the Library and the builder they work on.

## 1. Library live search

**Problem:** the Library's search only filtered after Enter (`GET ?q=`).

- `src/resources/js/library-search.js`, loaded by `LibraryBundle` (only the Library screen registers it, in `SectionLibraryController::actionIndex()`).
- `templates/sections/index.twig` marks what is searched with `data-site7-search`: the title, "For … entries", the elements line and the description (the server's `?q=` also looks at the description). Every typed word must match, case-insensitive.
- Hidden cards get Craft's `.hidden` class. The `hidden` attribute isn't enough, because `.card-grid` sets `display`. When nothing matches, the hidden copy of the empty state (`data-site7-library-nomatch`) is shown.
- Enter still submits `?q=`, so a search survives a reload.

## 2. Remove an installed package

**Problem:** an installed Saved Section, Custom Card or Entry template could only be deleted from Entries, with no check of where it is used.

- The card shows a **Remove** POST form beside Edit, only when `canInstall` is true. Action: `site7-studio/section-library/remove` (`type`, `handle`). It needs the `managePackages` permission, like Install. There is no confirm dialog.
- `services/sections/PackageUsage::usedOn()` decides whether the entry is used:
  - **section:** rows in `relations` with `fieldId` = `builderSavedPick` and `targetId` = the entry;
  - **card:** relations from any field;
  - **template:** relations from any field, plus the active template. If `modules\theme\EntryTemplate::forSection()` returns this template for its `templateFor` section, and that section has entries, Remove refuses ("all N Blog entries (it is their template; switch it off first)"). Without that module class, a *live* template counts as active. Installed templates start switched off, so they can be removed right away.
- Each related element is walked up to its page by `ElementOwners::roots()`, through `entries.primaryOwnerId`. The page is then described: drafts show as "(draft)", old revisions and trashed pages don't count, and the package's own entry is skipped.
- If the entry is used, nothing changes and the flash says "Not removed. Used on: Page A, Page B (draft)" (up to 8 names, then "and N more"). If not, `Elements::deleteElement()` soft-deletes it and the flash says "removed. It's in the trash…". The package stays in the library folder, so Install works again.

## 3. Sticky design preview with a bar

**Problem:** a signed preview link (`?site7Design=<token>`) only styled the one request. Clicking any link went back to the active design.

- `DesignLoader::register()` uses the pure function `previewChoice($param, $paramPayload, $cookie, $cookiePayload)`. The precedence is in the class docblock:
  - `exit` clears the cookie and redirects;
  - a valid link token wins and sets the cookie;
  - otherwise a valid cookie is used;
  - a cookie that no longer validates is cleared.
- The cookie is `site7Design`: HttpOnly, SameSite=Lax, path `/`, Craft's `cookieConfig()` (secure/domain). It expires when the token does (`previewPayload()` returns the `exp`). Yii signs the cookie value again. A forged cookie fails Yii's cookie validation, so the request never sees it.
- `?site7Design=exit`: `redirectOnExit()` cancels the request's action (`Application::EVENT_BEFORE_ACTION`) and redirects to `urlWithout()` the parameter.
- The bar is `services/design/DesignPreviewBar`. It is registered only for a signed preview (link or cookie) of a design that exists here. Dev Mode's `?design=` gets no bar.
  - It is inserted right after `<body…>` in `View::EVENT_AFTER_RENDER_PAGE_TEMPLATE`, so no theme template changes.
  - Its CSS is `resources/css/design-preview.css` (`DesignPreviewBundle`, registered in `EVENT_BEFORE_RENDER_PAGE_TEMPLATE`, so it lands in `head()`).
  - It is a small pill fixed at the bottom left (the Site7 Theme's header is absolute at the top and covered a bar there). On screens up to 720px wide it sits 64px higher, above Page Studio's launcher (bottom centre).
  - Colours are `CanvasText`/`Canvas`, so they work with any design. It has `role="region"` with a label, `role="status"` text and real links.
  - **Activate** is shown only to a logged-in user with `manageDesigns`. It links to the CP's Appearance screen.

## 4. Elements → In use

- `site7-studio/elements/usage?handle=elX` (`ElementsController::actionUsage()`, `templates/elements/usage.twig`, CP route in `Site7Studio.php`). The "N times" count on Elements links to it.
- It uses the same rows as the count: `ElementSwitch::usageQuery()`, which `usage()` now uses too. Each element is grouped under its top-level owner (`ElementOwners::roots()` / `countByRoot()`).
- Live entries come first, then drafts (marked), sorted by most uses. It shows at most 200 rows, with a note when there are more. Uses on entries in the trash are only counted, in a note.

## Known gaps

- **Preview pill and bottom widgets:** the pill is fixed at the bottom left, so it can sit over a cookie banner or chat button placed there; Exit is always one tap away.
- **Full-page caches:** a reverse proxy or a full-page cache that ignores cookies would serve one design to everyone. Preview responses send `Cache-Control: no-store`, but cached plain pages don't know about the cookie.
- **The usage count is approximate:** `usage()` only skips elements whose *direct* owner is a draft or revision. Nested entries copied into a page draft are counted, and the usage page shows them marked as drafts.
- **Not tested live:**
  - the "active template" refusal (every installed template on the test site is switched off);
  - the Remove POST through the CP (the logic was tested with a throwaway install, soft-delete and purge).
- **Restoring from the trash** after installing the same package again gives two entries with the same slug.

## For future work

- `ElementOwners` is the one place that walks nested builder entries up to their page. Reuse it rather than calling `getPrimaryOwner()` in loops: it is one query per nesting level.
- `previewChoice()`, `urlWithout()`, `exitUrl()`, `DesignPreviewBar::html()`/`inject()`, `ElementOwners`' pure methods and `PackageUsage::labels()`/`refusal()` are unit-tested (DesignLoaderTest, DesignPreviewBarTest, ElementOwnersTest).
