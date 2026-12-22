# 64 — Add to library (from the control panel)

A Saved Section, Custom Card or Entry template goes to the section library from its own edit page, without the
console. Step 1 of 4 is built (this file); preview pictures, zip for live sites and Update on client sites follow.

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
