# 64 — Add to library (from the control panel)

A Saved Section, Custom Card or Entry template goes to the section library from its own edit page, without the
console. All 4 steps are built (this file).

## 1. Who sees it

Only the library team: an **admin** whose email is on `SITE7_LIBRARY_MAKERS` in the server's `.env`
(`services/sections/LibraryMakers.php`). Comma separated; `@domain` lets a whole email domain in.

```
SITE7_LIBRARY_MAKERS=@example.com,someone@other.example
```

Without the line (every client site) nobody sees the Library box, and `site7-studio/library/add/<id>` answers 403.
Being an admin is not enough: a client may be an admin of their own site.

## 2. Where it writes

`LibraryFolder::path()`: `SITE7_SECTION_LIBRARY`, else `storage/site7-library`. On a developer machine point it at
the site7-library repo, so the package lands in the repo and only needs a commit. With DDEV:

- `.ddev/docker-compose.site7-library.yaml` mounts `../../site7-library` at `/var/www/site7-library`
  (`.ddev/` is not in git: each developer adds it);
- `.env`: `SITE7_SECTION_LIBRARY=/var/www/site7-library`.

## 3. The Library box and page

In the entry's sidebar (Site7Studio `EVENT_DEFINE_SIDEBAR_HTML`, `templates/library/_sidebar.twig`):

- "Not in the library yet" or "In the library: handle version";
- **Changed since it was added** when the entry differs from the package (§4);
- **Add to library** / **Update in library** → `site7-studio/library/add/<entryId>`;
- **Open in library** → its card in Library.

The page (`LibraryPublishController`, `templates/library/publish.twig`): handle (fixed once in the library), title,
version (the next patch by default, `PackageVersion`), description and category (shown on the library card).

- **Check** (`PackageCheck`) makes the package in a scratch folder and reports. Errors stop it: a bad handle, a
  version not after the library's, nothing in it, no elements, a handle another package has. Warnings don't:
  links that point nowhere (#), pictures that go with it (only ours or free ones may be handed on), files left
  out (over 2 MB), no preview picture.
- **Add / Update** runs the same check, then `PackageWriter::write()` into the library folder.

The published entry goes, not a draft. The package is found by the entry's slug (= the handle, as installing makes
it); the page warns when the package was made from another entry (`manifest.source.uid`).

## 4. Fingerprint

`PackageWriter::fingerprint()` hashes what the package would hold (own fields and rows; pictures as asset + last
change; not the title) without writing anything. Export writes it in `manifest.json` (`fingerprint`); the box
compares. Packages exported before this have none: the box shows no badge until they are updated once.

## 5. Preview picture

The Add/Update page has a **Preview picture** part under the form.

- **Make preview**: the page loads the entry in a hidden 1280×800 frame from the site URL
  `site7-studio-preview/<entryId>` (logged in, library makers only, no-store, not indexed).
  - card: the card template; the picture is taken of `.builder-cl-items`;
  - section: `_site/section-preview.twig` (plugin site root `site7-studio-site`); the picture is taken of
    `[data-site7-preview]`;
  - template: the whole `main`, cut to 16:9 below the "Entry template" bar.

  The picture is made in the browser with modern-screenshot 4.7.0 (MIT, `resources/lib/modern-screenshot`).
  `<picture><source>` is flattened to a plain `img` first, or photos come out blank.
- **Upload picture**: webp, png or jpg up to 8 MB.
- Either way the server scales it to 800 px wide and saves it as webp (quality 80).
- Where it goes: `<package>/preview.webp` if the entry is in the library already; otherwise
  `storage/site7-studio/library-previews/<entryId>.webp`, moved into the package on **Add to library**.
- Check warns when there is no preview.

## 6. Live sites: zip and Import package

`LibraryFolder::isRepo()`: the library folder is the library repo when it has `.git` and can be written to.

- **Repo** (a team machine): Add/Update writes to the folder as above; **Download .zip** is there too.
- **Not the repo** (a live site, whose library copy comes with deploy): nothing is written to the folder. The
  button is **Download package (.zip)**; Add is refused if posted anyway. A preview made there waits in
  `storage/site7-studio/library-previews/` and goes in the zip.
- The zip (`PackageZip::build`) holds `<sections|cards|templates>/<handle>/` with manifest.json, content.json,
  images/ and preview.webp.
- **Library → Import package** (makers only, button on the Library screen) puts a zip into the folder
  (`PackageZip::import`):
  - only files of one package, at `<type folder>/<handle>/` (manifest.json, content.json, preview.webp,
    images/*.webp|png|jpg|jpeg|gif|svg|mp4|webm); anything else, `..` or a second package refuses the whole zip;
  - at most 400 files and 80 MB unpacked;
  - manifest handle/type must match the folder, version must be valid, every picture it lists must be there;
  - a package already in the library is replaced only by a newer version;
  - unpacked into `.import-*` next to the library, SVGs cleaned (Craft's SVG sanitizer), then moved in; the old
    folder is moved aside first and put back if the move fails.
- After an import on a team machine: commit it in the library repo.
- Later, with Commerce24, a live site can send the package there instead of a zip.

## 7. Installs, Update, Turn on

- Table `site7_library_installs` (migration m261222_140000, schemaVersion 1.0.10): entryId (cascade), type,
  handle, version, fingerprint, dates. `LibraryInstalls` reads and writes it.
- Install and Update record the package version and the entry's fingerprint right after saving
  (`PackageInstaller::install()`, in one transaction with the save).
- Entries installed before the table got a row with the library's version at migration time and no fingerprint.
- Library cards: "Installed 1.0.0"; "1.0.1 in the library" and **Update to 1.0.1** when the library is newer;
  templates show On / Off. **Details** (or **Turn on… / Turn off…**) opens the package page
  `site7-studio/sections/<type>/<handle>` (permission managePackages, like Install).
- **Update** (`PackageInstaller::install($dir, $entry)`): the same entry gets the package's title, fields and rows
  (old rows go to the trash), so pages that use it show the new version; a template stays on or off. The page warns
  first, no dialog:
  - the site changed it since it was installed (fingerprint differs), or that is not known (no fingerprint);
  - where it is used (`PackageUsage`).
- **Turn on / Turn off** (Entry templates, `TemplateSwitch`): Turn on switches the other templates that are on for
  the same section off (the theme draws with the newest live one, so one on per section); the page names them
  first.
