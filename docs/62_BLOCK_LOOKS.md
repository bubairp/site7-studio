# 62 — Block looks (style presets per block)

## 1. Purpose

A **look** is a named set of a block's style field values: Accordion "Bordered" = `accordionDisplayMode: simpleAccordion` + `accordionStyle.accordionDisplayStyle: borderedAccordion`. Looks let something that isn't a person clicking dropdowns pick how a section looks: the intake app (Agent 7) will choose a look per section, and the importer will set those values on the new block. Phase 0 (2026-12-08, this document) makes looks exist, validated, catalogued and previewable. Nothing sets them on real content yet.

## 2. Format: `packages/<handle>/looks.json`

One file per block package, beside `schema.json`. Unlike the rest of `packages/` (gitignored), `looks.json` is kept in the plugin's git (`.gitignore` exception); it reaches other sites through `library/publish` like the rest of the package, and adding or changing it changes the package checksum, so the next publish makes a new version.

```json
{
    "block": "accordion",
    "looks": [
        {
            "key": "simple",
            "label": "Simple",
            "description": "Flat list of questions with a thin line between them, one open at a time.",
            "default": true,
            "values": {
                "accordionDisplayMode": "simpleAccordion",
                "accordionStyle.accordionDisplayStyle": "flatMinimalAccordion"
            }
        }
    ]
}
```

- `block`: the package handle.
- `key`: slug (`^[a-z0-9]+(-[a-z0-9]+)*$`), unique in the file. Also the screenshot's file name.
- `label`, `description`: what the intake shows.
- `default`: exactly one look has `true` - the look a section gets when nothing else is chosen.
- `values`: field handle → value. The handle is **the block's name for the field** (the field layout's handle override when there is one: Products' `productPerRow`, whose field is `columnSlidePerRow`). A dotted path goes through nested Matrix fields to a field of the nested entry type: `blockStyle.background.themeDark`, `button.colorPalette` (set on every nested entry of that field that has the field).
- **Only style fields**: Dropdown, Radio Buttons, Button Group (value: one of the field's option *values* - `schema.json` keeps options in Craft's packed `__assoc__` form, unpacked with `ProjectConfig::unpackAssociativeArray()`), Lightswitch (value: `true`/`false`), and an Entries field that picks from the colour library (value: `{"colour": "darkest"}`, `"lightest"` or a colour entry's slug - an entry id differs per site; catalogue type `colour`). The colour is resolved on each site: the entry with that slug, else the darkest / lightest `colorcode` by luminance (`BlockLooks::colourId()`; Agent 7's build and Page Studio do the same). Text, assets and other relations can't be in a look - content stays the client's.

A look sets only the fields it names; anything else keeps the block's own value.

## 3. Validation (`services/blocks/BlockLooks`)

`BlockLooks::check($handle)` returns a list of error strings (never throws on bad data): missing/invalid `looks.json` or `schema.json`, a schema without its block entry type (format v2 needed), `block` ≠ package handle, empty `looks`, bad or duplicate keys, missing label, `default` not boolean, not exactly one default, empty `values`, a field the block doesn't have, a path through a field that isn't a Matrix, a non-style field, a dropdown value that isn't an option, a lightswitch value that isn't a boolean. Checked against the package's own `schema.json` only - no Craft or database needed (the unit test runs on `tests/fixtures/looks/demo-block`).

`resolveField($schema, $path)` walks the block entry type's field layout (and the allowed entry types of each Matrix on the path) and returns the field's type, options and default; the catalogue uses the same.

## 4. Commands (`console/controllers/BlocksController`)

```
ddev craft site7-studio/blocks/check                  # every looks.json; exit 65 (DATAERR) on errors
ddev craft site7-studio/blocks/catalog [--out=<path>] [--images=<dir>] # writes the catalogue (and copies its screenshots)
ddev craft site7-studio/blocks/preview-urls           # the preview URL of every look
```

Separate from `library/catalog` (the Commerce24 package catalogue).

**The catalogue**, `site7-blocks.json`, default `@storage/site7-studio/site7-blocks.json` (a generated file, outside the plugin and Git; `--out` writes anywhere): `{formatVersion: 1, blocks: [...]}`, one entry per **block package** (manifest `type: section` with a `schema.json`; since 2026-12-08 also those without looks), sorted by handle: `handle`, `entryType`, `name`, `category`, `description`, `version` (from the manifest), `preview` (`preview/preview.png` when the package has one, else null), `styleFields` (the fields any look sets, sorted by path: `path`, `handle`, `name`, `type`, `options` `[{value,label}]`, `default`) and `looks` (authored order; `values` sorted; `preview`: `preview/looks/<key>.png` relative to the package when that file exists, else null). Deterministic: the same files give the same bytes. A block whose `looks.json` has errors is listed with `looks: []` and the command exits non-zero. `--images=<dir>` copies every screenshot the catalogue points at to `<dir>/<handle>/<same path>`.

**The intake** imports it with `php artisan site7:catalog <site7-blocks.json> --images=<dir>` (its `resources/data/site7-blocks.json` and `public/images/site7-blocks/`); a section there saves the block's layout name and a look key.

## 5. Preview route (`controllers/LookPreviewController`, `services/blocks/LookPreview`)

```
/actions/site7-studio/look-preview?block=<package handle>&look=<key>[&layout=sliderLayout1|2|3][&instance=<block id>]
```

For screenshots. **Dev Mode and an admin only**; anyone else, and an unknown block/look or a block with no instance on the site, gets a 404 (the action allows anonymous requests so a logged-out visitor gets the 404, not a login redirect).

- **Instance**: the first enabled block of that entry type in the page builder field (`Settings::getMatrixFieldId()`, else `matrixContent`) on the **Block library** page - the entry whose UID is in `packages/template-standard-pages-blocks/template.json` (`entryUid`), else slug `blocks` - else on any page. `heroBannerItem` is the exception: its style field (`themeDark`) only takes effect in the home hero, so it's the home page's `heroBannerSlider` item, rendered as `home.twig` does (`_includes/hero-banner/index`), with the page's Banner Layout set in memory to layout 1 unless `layout=` says otherwise (layout 3 is always dark). `instance=<block id>` shows that block instead (when it is of the block's entry type, else 404): the Image Gallery shots use the library's gallery with its own eight images (`27997` locally), as the first one shows gallery entries by category, the same in every view.
- **Values**: set on the block **in memory only - nothing is saved**. Nested values go on the nested entries (an unsaved one is made when the block has none), handed to the block as its eager-loaded field value; `matrix-container.twig`'s own `.with([...])` would reload them from the database, so that eager-load is skipped for the previewed block while it renders (`Elements::EVENT_BEFORE_EAGER_LOAD_ELEMENTS`, removed afterwards). Template caching is off for the request.
- **Rendering**: the normal path, `_includes/matrix-container.twig` → `_blocks/{handle}.twig` (`13`, invariant #1), inside the site's `_layouts/entry` (its CSS, JS and `generalEntry` etc.) with the header, footer, breadcrumbs and chat left out. Action requests render the site's default design (`60`: `DesignLoader` applies a design to page requests only).
- **Screenshots** go in `packages/<handle>/preview/looks/<key>.png` (they ship with the package and the catalogue points at them; not in git). Phase 0 shots: Chrome at a 1568 px wide viewport, the first screen of the preview, scrollbar cropped, saved at 1200 px wide.

**Image Gallery (2026-12-08):** `grid` (default), `slider`, `thumbs` and `collage`, its four views (`galleryDisplayView`; `galleryPerRow` 3 for grid and slider). The intake's older Advanced Slider, Carousel and Gallery layouts use them (intake `config/site7.php` `legacy_looks`).

## 6. Phase 0 looks (22)

| Block | Looks (default first) |
|---|---|
| accordion | simple, bordered, cards, with-image |
| services | grid-3, grid-4, slider, list |
| products | grid-3, grid-4, grid-2, slider (`listView` renders as the grid in `products.twig`, so no list look) |
| image-with-text | image-left, image-right, image-left-square |
| cta-banner | centred-primary, left-light |
| hero-banner-item | light, dark (no field centres the hero copy) |
| contact | layout-1, layout-2, layout-1-dark-form |

## 7. Notes and known gaps

- **Dark looks:** CTA Banner `dark` (box `ctaBoxBackgroundColor` darkest, `blockStyle.background.themeDark`) and Image with Text `on-dark` (`blockStyle.background.colorLibrary` darkest plus `themeDark`). On a site whose colour library has no colour with a `colorcode`, the colour stays empty: Agent 7's build adds a to-do, Page Studio lists it to set by hand. The theme's `.split-text` takes the light text colour in a dark section (sections.css).

- A look only shows what the instance's content allows: Accordion "with-image" on a block with no image shows no image; a CTA whose colour-library background entry has "Theme dark" on stays dark in the "light" looks (the template reads that before `blockStyle`).
- `_blocks/heroBannerItem.twig` (a hero item placed in the page builder) ignores the item's `themeDark`; only the home hero layouts 1-2 use it.
- Adding `looks.json` changes a package's checksum, so the next `library/publish` makes a new version of those blocks - intended: looks ship with the block.

## 8. Later

- The intake reads `site7-blocks.json` (labels, descriptions, screenshots) and stores a look key per section.
- The importer sets the chosen look's `values` on the block it creates (same path rules as §2; nested entries created where missing), then saves.
- More blocks get looks; screenshots get taken from `blocks/preview-urls`.
