# 65 — Site features (install / uninstall)

A new site starts with the default sections; the rest (Blog, Case Studies, Portfolio, People, Shop, Gallery,
Testimonials, Pricing) are **features**: library packages a site installs and can remove. Agreed 2026-12-22;
branch `feature/site-features` in every repo.

Decisions:
- Services is default.
- A feature with entries cannot be uninstalled.
- Features run on dev/staging (allowAdminChanges on), then deploy.
- Tests run on `kit-test`.

## 0. Standard names (step 0a, done)

Rules:
- Feature names are plain English in Title Case.
- Section names are plural ("Blog Posts").
- Entry type names are singular ("Blog Post").
- Handles are camelCase and plural for sections, with `<thing>Categories` / `<thing>Reviews`.
- URLs are lower case with hyphens.

| Feature | Section (handle) | URL | Entry type (handle) |
|---|---|---|---|
| Blog | Blog Posts (`blogs`), Blog Categories, Blog Reviews (`blogReviews`) | `blogs/{slug}` | Blog Post (`blogPost`) |
| Case Studies | Case Studies (`caseStudies`) | `case-studies/{slug}` | Case Study (`caseStudy`) |
| Portfolio | Portfolio (`portfolios`), Portfolio Categories | `portfolios/{slug}` | Portfolio Item (`portfolioItem`) |
| People | People (`people`), see §0c | `team/{slug}` (team), `authors/{slug}` (author only) | Person (`person`) |
| Services (default) | Services (`services`) | `services/{slug}` | Service |
| Shop | Products, Product Categories (`productCategories`), Product Reviews (`productReviews`) | `products/{slug}`, `products/category/{slug}` | Product (`product`), Book |
| Gallery | Galleries (`gallery`), Gallery Categories (`galleryCategories`) | `gallery/{slug}` | Gallery |
| Testimonials | Testimonials | — | Testimonial (`testimonial`) |
| Pricing | Pricing Plans (`pricingPlans`), Pricing Features (`pricingFeatures`), Pricing Feature Groups (`pricingFeatureGroups`) | — | Pricing Plan, Pricing Plan (Service), Pricing Feature, Pricing Feature Group |

Also changed:
- `pageMainteanance` → System Page (`systemPage`), used by Page Error / Not Found / Maintenance.
- `blogCompoment` → Blog Component.
- Templates `entries/channels/service.twig` and `entries/structures/teamMember.twig` (were plural).

Kept on purpose:
- `blogs`, `portfolios` (in many library files).
- The library `fits.block` keys and Agent 7 block keys (`casestudies`, `teams`…): they are block keys, not
  section handles.
- Field handles such as `productCategory`.

How:
- Sections, entry types and the section dropdown's options were changed with Craft's API (project config).
- Engine content migration `m261222_150000_standard_section_handles` rewrites the section dropdown
  (`builderListSection`: Content List section, Entry template "Template for", card preview section) in every
  elements_sites row, drafts and revisions too: `casestudies` → `caseStudies`, `packages` → `pricingPlans`.
- Code in the base theme, harbor/altitude, `modules/theme` (EntryTemplate, ContentList), Agent 7
  (ElementRecipes, AiLayout), Page Studio (Editor related bands) and `scripts/builder`.
- Library content.json files (section refs, `builderListSection`, `previewSection`, `templateFor`).
- `gallery.twig` reads the album from the URL's last segment.
- List pages' slugs `case-studies` and `team` match their entries.
- Old URLs are not redirected: no client site was live.

## 0b. Entries sidebar (done)

Headings: Pages, Content, Categories, Reviews, Pricing, Builder, Site Settings, Theme, SEO. Each source keeps its own
columns and sort; no empty headings.

## 0c. People (done)

Team members and authors are one section, **People** (`people`, entry type **Person** `person`). A person's **Roles**
(`personRoles`, checkboxes `team`, `author`; at least one) say what they are; someone can be both.

- Address: `team/{slug}` for anyone on the team, `authors/{slug}` for an author only. Template
  `entries/structures/person.twig` (the team or author look by role).
- The section dropdown (`builderListSection`: Content List, Entry template "Template for", card preview) keeps the
  values `teamMembers` ("People: Team") and `authors` ("People: Authors"): each is the People section with that role.
  So library content, Agent 7 recipes and saved pages did not change.
- `modules/theme/People.php` turns a value into a query (`People::query`) and a person into their kind
  (`People::kind`, Twig `personKind()`); ContentList, EntryTemplate, CustomCard and the templates use it.
- Pickers: Post Author and Select Author (book) offer people with the Author role; Project Lead those on the team.
- Fields merged into Person: an author's Highlight Text is the Role / Designation, their Short Description is the
  Description; Author Info Items and Biography (`editorFull`) were added.
- How it was moved: the `teamMembers` section and `teamMember` type were renamed (same UIDs, content untouched); the
  authors were moved with their drafts and revisions (`moveEntryToSection`), retyped to Person (content keys mapped to
  the Person layout), then the Authors section and Author type were deleted. Team members who write posts have both
  roles. Library picked entries now say `section: people`.

## 1. Feature packages and the Features page (step 1, done)

A feature is a folder `features/<handle>/` in the library:

| File | What | Made by |
|---|---|---|
| `manifest.json` | what it is (below) | by hand (step 1) |
| `schema.json` | its own sections, entry types and fields, and `needs` (the base parts it uses) | New feature / Update in library (step 2) |
| `content/` | every live entry of its sections and its list page, with their pictures (`SiteKitContent`) | step 2 |
| `preview.webp` | a picture for its card (800 × 450) | step 2 |

`manifest.json`:

```json
{
    "format": 1, "type": "feature", "handle": "blog", "version": "1.0.0",
    "title": "Blog", "description": "…",
    "sections": [{ "handle": "blogs", "heading": "Content" }, { "handle": "blogCategories", "heading": "Categories" }],
    "uses": ["people"],
    "listPage": { "slug": "blogs", "title": "Journal" },
    "menu": { "label": "Blog", "url": "blogs" },
    "entryTemplates": ["blog-post"],
    "elements": []
}
```

- `heading`: the Entries sidebar heading the section goes under (Content, Categories, Reviews, Pricing).
- `uses`: features it links to but works without (agreed: soft). Blog, Case Studies and Shop use People: without
  it the author / project lead picker stays empty.
- `listPage` and `menu` may be null (Testimonials, Pricing show in elements on any page).
- `elements`: the elements that need it (step 4).
- A section belongs to one feature only.

The 8 features: Blog, Case Studies, Portfolio, People, Shop, Gallery, Testimonials, Pricing. Services stays a
default section.

Site7 Studio → Library → **Features** (`site7-studio/features`): a card per feature with its state on this site
(Installed: all its sections are here; Partly; Not installed), entries, version and what it uses; a bad manifest
shows "Package has errors". Details (`site7-studio/features/<handle>`): its sections (sidebar heading, entries),
list page and menu link, Entry templates (installed, on / off), elements and which package files are made.
Code: `services/features/FeatureCatalog` (reads and checks manifests), `FeatureStatus`, `FeaturesController`,
`templates/features/`; tests `FeatureCatalogTest`.

## 2. Making a feature package (step 2, done)

Library makers only (`SITE7_LIBRARY_MAKERS`); Add / Update needs the library to be a git folder that can be
written (`SITE7_SECTION_LIBRARY`). Download .zip works anywhere.

- **New feature** (Features page) and **Update in library…** (a feature's page) open one form: title, handle (fixed
  once made), version (next patch on update), description, its sections and their sidebar headings (a section
  another feature has is shown "in X" and can't be picked), uses, list page, menu label, Entry templates.
- **Check** builds the package in a temp folder (no pictures copied) and says what goes in: entry types, sections,
  fields, entries and pictures, the list page, how many base parts it needs, and "Nothing changed since the
  library's version" when the fingerprint matches. Errors: a bad manifest, a handle that's already there, a section
  missing or another feature's, a version not newer.
- **Add / Update in library** builds into `features/.<handle>.new`, then swaps it in (the old one is kept as
  `.<handle>.old` until the swap is done). **Download .zip** gives `features/<handle>/…` as a zip.
- **Preview picture**: Make preview takes the top of its list page (in a 1280 px iframe, 16:9), or upload a
  picture; it waits in `storage/site7-studio/feature-previews/<handle>.webp` and goes in on Add / Update / Download.
  Alpine's short attributes (`:class`, `@click`) are taken out of the iframe first: they made the picture blank.

How it's built (`services/features/FeatureBuilder`):

1. `ThemeSchemaService::capture()`, then `FeatureSchema::split()`: what is reached only from its sections is
   **own** (goes in `schema.json` items); what other sections, globals, category groups, volumes or the page
   builder also use is **needs** (the base theme has it; a site needs it first).
2. `SiteKitContent::exportToDir()` with its section UIDs and the list page: every live entry (nested ones too),
   their pictures (original files), folders, links.
3. Fingerprint = md5 of the schema items, needs and the content signatures (timestamps ignored), kept in the
   manifest: "Nothing changed" compares it with the library's.
4. Pictures over 400 KB are scaled to 1600 px wide (JPEG / PNG / WebP, quality 80), and `assets.json` gets the new
   size. Packages over `PackageZip` limits (400 files, 80 MB) are refused.

Console: `php craft site7-studio/features/check <handle>`, `build <handle> [--version=]`, `build-all` (skips
unchanged packages, gives changed ones the next patch). Tests: `FeatureSchemaTest`.

The 8 packages at 1.0.0: Blog 3.3 MB, Case Studies 3.1 MB, Gallery 16 MB (a 10 MB video), People 1.9 MB,
Portfolio 5.4 MB, Pricing 0.2 MB, Shop 15 MB, Testimonials 2.3 MB. Pricing has no list page: its preview was taken
from /price.

## 3. Installing a feature on a site (step 3, done)

Admins, where admin changes are allowed (dev / staging; deploy brings it live). A feature's page → **Install…**
(shown while it isn't installed) → a check screen: what it adds, notes, what stops it, and **With sample entries**
(on by default; off: only its list page comes and its sections start empty). Install runs in the background
(`site7-studio/features/install`, the job page shows each step). Console:
`php craft site7-studio/features/install <handle> [--samples=0] [--dry-run]`.

The check (`FeatureInstaller::check`, nothing changes) stops it when: the package has no schema / content, admin
changes are off, it (or some of its sections) is here already, the site lacks a part it `needs` from the theme
(update the theme first), or a handle is taken by something else. Notes (not stopping it): a feature it uses isn't
installed (that part stays empty), the site has its own page at the list page's slug (kept; the package's isn't
added), an Entry template isn't in the library.

Install, in order:

1. Backup: `storage/site7-studio/feature-backups/<date>-<handle>/` (database + `config/project`); a failed step puts
   it back (`restore()`; tested on kit-test).
2. Its own sections, entry types and fields (`ThemeSchemaService::install`).
3. Its sections in the Entries sidebar, after the last item under their heading (heading added when missing; a
   section listed already is moved with its columns).
4. Content, in a process of its own (`features/import-content`, so the new sections are loaded):
   `SiteKitContent::import` with only the IDs that should come: the list page (unless the site has one) and, with
   samples, its sections' entries, with everything nested in them and the pictures, categories and tags they
   use. Links to another feature (a post's author in People) go in when both ends are here, so installing People
   after Blog fills in the authors.
5. Main menu (`headerMenu`) link to the list page, when the manifest has a menu label. The same link also goes in
   the footer's second column (the menu the footer entry picks in `footerMenuCol2`, else `support`, "Explore";
   2026-12-23): a new site's footer menus start empty, and the footer hides a links column whose menu has no links.
6. Entry templates from the library: installed when missing, switched on.
7. Record: project config `site7Features.<handle>` (version, fingerprint, samples, menu item, footer menu item) for
   Update (step 5). Uninstall removes every link to the list page, in any menu.

**Base theme without a feature.** Twig's `entry.industry ?? null` throws on a site where no layout has an
`industry` field. Shared templates read feature fields through `fieldValue(element, 'handle')` (null when the
element's layout lacks it): `elEntryBanner` (categories, industry, author / lead), `elFeatureGrid`
(productDiscription). A feature's own templates only render its entries and read fields directly.

Tested on kit-test (a copy of the engine as a client site: no library makers, library read-only, with the 8
features taken off): all 8 installed (Portfolio without samples), 87 pages answer 200, menu and sidebar right,
blog authors and case study leads linked as on the engine. Tests: `FeatureInstallerTest`.

## 4. Elements and lists follow the features (step 4, done)

A feature's manifest lists the elements that need it (`"elements"`): Pricing → `elPricingTable`; People →
`elPersonProfile`, `elAuthorBox`; Shop → `elProductDetails`, `elProductReviews`. Testimonial stays on (it has its
own text). `FeatureElements::NEEDS` holds the same map (a test checks they match).

- **Hidden without the feature.** `ElementSwitch::hidden()` = switched off ∪ `FeatureElements::missing()`; used by
  the Add lists, the Library and Agent 7. Elements page: such a row shows "Needs X (not installed)" instead of the
  switch; saving keeps the old setting of rows that weren't sent.
- **Content List section dropdown** (`builderListSection`): `BaseOptionsField::EVENT_DEFINE_OPTIONS` keeps only
  sections the site has (People aliases: teamMembers, authors → people). The value already saved stays in the list.
  Only the input is filtered; validation still knows all values.
- **Library packages** that use such an element: the card says "Needs X: install it first", no Install button;
  `PackageInstaller::install` refuses with the same text.
- **Agent 7** (`ListSections`): offers a Content List only for sections the site has (drops it when none), and the
  build notes say "Install the X feature first" when a recipe or library section lists a missing one.
- **A saved Content List whose section is gone** (`ContentList::missingSection`, Twig `builderListMissing`):
  visitors see nothing; Page Studio and preview show a short note to install the feature or pick another section.

Tested on kit-test with Pricing, Shop and Testimonials taken off and put back (hidden elements, dropdown, Agent 7
choices, Library refusal, 86 → 68 → 87 pages all 200). Tests: `FeatureElementsTest`, `ListSectionsTest`,
`AiLayoutTest`.

## 5. Updating a feature (step 5, done)

When the library has a newer version than the one installed (`site7Features.<handle>.version`), the Features page
shows **Update available** and the feature's page **Update to X…**; otherwise an installed feature has **Check for
changes…** (also where there's no record: a site that had the feature before step 3). Console:
`php craft site7-studio/features/update <handle> [--new-layouts=1 [--drop-own=1]] [--dry-run]`.

`FeatureUpdater` adds, and never changes or removes what the site has, except a layout (below):

- new sections, entry types and fields (`ThemeSchemaService::install`; new sections go in the Entries sidebar and
  start empty: an update brings no entries);
- **entry type layouts.** Install and update keep the package's `schema.json` as the feature's baseline
  (`@storage/site7-studio/feature-baselines/<handle>/schema.json`). A layout still the same as the baseline's (tabs,
  and per tab its elements: UID, field, handle, label, width, required) is one the site never changed: it becomes the
  new version's layout, its tabs, order, moves and removals too (`replaceLayout`; elements whose field isn't on the
  site are left out). A layout the site changed, or one on a site without a baseline (installed before 2026-12-23),
  only gets the fields the package added: matched by element UID, or by field UID **and** handle (one field can be
  in a layout twice under other handles, like the default-off switch as Hide H1 title and Hide Footer Newsletter),
  each goes after the element before it in the package, in the tab with the same UID or name; the site's own order
  and fields stay;
- **Use the new layout** (admins): the check screen lists the layouts still unlike the new version's after that
  (*Layouts unlike the new version's*, with the site's own fields in each). Ticked, they get the package's layout
  (`newLayout`): a field both have keeps the site's element UID, so what its entries hold stays; the site's own
  fields go at the end of the tab of the same name (a new tab when the package has none), or are left out with
  **Leave out this site's own fields** (their values stay in the database; adding the field back shows them). The
  site's own tips, headings and lines are left out;
- dropdown options the package added, at the end, never the default;
- entry types the package added to a section;
- Entry templates not installed yet (installed and switched on).

Settings the package has otherwise (a name, a field setting, a URL format, an option the site removed) are listed
under **Kept as this site has it** and stay as they are (the user chose a list, not overwrite). The check stops it
when the feature isn't installed, admin changes are off, the theme lacks a part it needs, or a handle is taken.
Backup first, put back when a step fails; the record gets the new version, fingerprint and `updated`.

Tested on kit-test: Pricing made "older" (a field out of a layout, an option dropped, a field deleted, the record
at 0.9.0, a field renamed on the site): the update put the field back in its place, added the option (the site's
default kept), re-created the field, kept the rename, recorded 1.0.0, and the 4 plans stayed; a second check shows
nothing to add; 87 pages answer 200. On the engine every feature shows nothing to add and nothing kept. Tests:
`FeatureUpdaterTest`.

## 6. Uninstalling a feature (step 6, done)

A feature's page → **Uninstall…** (admins, where admin changes are allowed; not on the library's own site, where
the packages are made: `authorSite`). Console: `php craft site7-studio/features/uninstall <handle> [--trash=1] [--dry-run]`.

The check screen lists what goes, what stays and the pages that will show nothing of it. Its sections' entries stop
it unless **Move its N entries to the trash** is ticked (the user chose a checkbox, default off). Pages that still use
the feature don't stop it (the user chose "off"): its elements (`FeatureElements::NEEDS`) and Content Lists of its
sections stay on their pages, visitors see nothing, Page Studio and preview show a note (`builderElementMissing`,
`builderListMissing`); installing the feature again brings them back as they were.

`FeatureUninstaller`, in order: backup; menu links to its list page or entries removed (sub-links move up); its
entries to the trash (when ticked); its list page to the trash (Pages stays, so it can be brought back there); its
Entry templates switched off (kept); its sections out of the Entries sidebar (a heading left empty goes too); its
sections, entry types, fields and category / tag groups removed, except the ones something outside the feature uses
(`usedElsewhere`: the project config without the feature's own items and the parts that only name UIDs: users,
elementSources, graphql, meta); the record removed. Pictures and volumes stay. A failed step puts the backup back.

**Installing again.** The sections come back with their old IDs (Craft restores them by UID), so their trashed
entries belong to them again. Install then offers **Bring back its N entries from the trash** (default on) instead of
the samples (which carry the same UIDs and can't come over them); off: they stay in the trash and the sections start
empty. A list page in the trash comes back either way, and with it the menu link.

Tested on kit-test: Pricing (12 entries, Pricing Table on 3 pages) and People (8 entries, Team page and menu link,
2 templates, a Content List on About): refused without the trash box; with it, everything above happened, /price
answers 200 without the table, 76 pages 200; installed again: entries, Team page, menu link and templates back, the
table shows its plans, 87 pages 200, no project config left over. On the engine: refused (library's own site).
Tests: `FeatureUninstallerTest`.

## 7. The Theme without features (step 7, done)

The Theme never carries a site feature (the user chose this): a new site gets the default sections, and Blog, People,
Shop… come only from Library → Features, so each has one way in and out (`ThemeFeatures`).

- **Build** (`theme/build`, new `--version`): the library's features with sections on this site are left out. Each
  feature's own parts (`FeatureSchema::split`, one feature at a time) leave `schema.json`; parts two features share,
  or a feature shares with the base, stay (they are what the features "need", so a feature installs on a fresh
  site). Feature sections' settings content (testimonials, pricing plans, categories) stays out of `content/`.
  `theme.json` gets `features` (handle → version) and `featureSectionUids`. Every other section is base; a
  `--base-sections` list can't name a feature's section. The Entries sidebar stays whole (Craft skips a section that
  isn't there; an installed feature keeps its place when the Theme updates).
- **Update** (`ThemeUpdater`): the content of feature sections, with what is nested in it and the pictures it uses,
  is never compared, so an update from a Theme that still carried it (1.12.1) doesn't trash it. Structure updates
  only add and change, so the features' parts missing from the new Theme stay.
- **`addSections`** (older Themes' optional sections) skips a feature's sections.

Theme `rp-craft-theme` **2.0.0** (handles renamed in §0, features out): 20 sections (Home, Contact, Standard Pages,
Services, Sitemap, the system pages, General / Header / Footer / Theme settings, colours, fonts, CSS & JS, structured
data, LLMs text, Saved Sections, Custom Cards, Entry Templates); 47 feature parts left out. Built into the engine's
Library (gitignored; publishing it to Commerce24 is a separate step).

Tested on **kit-fresh** (`~/my-project/sites/kit-fresh`, a new DDEV site: fresh Craft 5.12.6, Site7 Studio, Theme
2.0.0 from the engine's Library, no Commerce24, the library mounted read-only): the Theme installed with the 20
sections and no feature; all 8 features installed from Library → Features (People first) with their samples,
list pages, menu links and Entry templates, authors linked as on the engine (7 of 9 posts); 63 pages answer 200;
Testimonials uninstalled (to the trash) and installed again (brought back). On kit-test (the engine copy with
Theme 1.12.1): the structure and content update 1.12.1 → 2.0.0 trashed nothing; 50 elements of feature content in
the old Theme were left alone (then put back from a snapshot). Tests: `ThemeFeaturesTest`.

### Page Style removed (2026-12-23)

The entries' `pageStyle` field (a Matrix of one "Page Style": container width, background, title, text and block
colours, Theme Dark, button colour) is gone from Standard Pages, Contact, Sitemap, Blog, Case Study, Portfolio,
Product, Book and Person. Only 3 of 59 entries had one, all with default values; its title, text and block colours
aimed at the old blocks' classes, so they did nothing on element pages; and builder sections already carry their own
background, colours and dark. The field and its entry type were deleted on the engine (the fields inside it stay:
other layouts use them). Templates: `_macros/page-style.twig` removed; `_components/page-style.twig` kept as a plain
`<div class="{{ pageClass }}">` because designs embed it; Harbor and Altitude no longer read the field. The features
that had it (Blog, Case Studies, People, Portfolio, Shop) were rebuilt, all 8 as 1.0.1 (their content also carries
the Contact link as the section's UID), and the Theme as 2.0.2. A site updated from an older Theme or feature keeps
the field (updates never remove), unused. Tested: engine 87 URLs and kit-fresh (Theme 2.0.1 → 2.0.2, the 8 features
→ 1.0.1) 63 URLs answer 200; Harbor and Altitude previews of blog, case study, portfolio, product, person and contact.

### Page Style, H1 and Banner on every page (2026-12-23)

A new **Page Style** field (`builderPageStyle`, the BuilderStyle field with kind `page`: the same options and
dropdowns as the elements' style) on all 13 page entry types: content width, background colour, text on it, text
and heading colour, title align (per device). Every page type has the tabs **Page | Banner | Content | Style | SEO**
(Gallery and Sitemap without Content): Page has Title, Page H1 Title, Hide H1 title (keeps the h1 for screen readers
and search engines only), the short description and Feature Image first; Banner has Banner Layout, Hide Banner and
the banner slides (Home: its hero); Style has Page Style and Hide Footer Newsletter. Banner rules on every page:
Hide Banner → no banner and no cover, the title band; slides → the banner; else a Feature Image → the banner with
it; else the title band. One h1 and one breadcrumb either way. The Theme went to **2.0.3**, the 8 features to
**1.0.2**, and the designs (Altitude 0.3.3, Harbor 0.8.3, Meadow 0.2.3, Folio 0.1.0) were rebuilt on it; all
published to Commerce24 (the features through the library repo). Tested on kit-fresh: Theme 2.0.2 → 2.0.3 and the
features 1.0.1 → 1.0.2, then Use the new layout: its 13 layouts the same as the engine's, 63 URLs answer 200; the
engine 87 URLs; the 7 Entry templates and the 4 designs on 8 page types (one h1, one breadcrumb, no errors).

### Retired Theme parts (2026-12-23)

A Theme update never removes what a site has, so a site updated from an older Theme keeps the parts the Theme
dropped (the old `pageStyle` Matrix and its entry type), unused. The library makers list them in the base theme's
`themes/site7/retired.json` (path `fields.<uid>` / `entryTypes.<uid>`, label, `retiredIn`, note; never a part the
Theme still has: the build stops); `theme/build` puts it in the package as `retired.json` (`theme.json`
`retiredParts`: how many). `RetiredParts`:

- **Updates → Retired Theme parts** (admins, where admin changes are allowed) lists the ones this site still has:
  the field layouts a field is still in (the retired parts' own layouts don't count), how many nested entries go
  with a Matrix, and what stops one: the installed Theme or an installed feature still has it, or something else
  (a section, a field) uses an entry type. **Remove retired parts** runs `site7-studio/theme/retired` in the
  background: backup first; with **Take them out of those layouts** a field leaves them first, without it a field
  still in a layout stops it; then the fields, then the entry types; a failed step puts the backup back.
- Console: `php craft site7-studio/theme/retired [--out-of-layouts=1] [--dry-run]`.
- After a Theme update its report notes the retired parts the site still has; it removes nothing.
- The old Page Style's inner "fields" are shared fields under other handles (Single Container Width, Color
  Library, Switch Default Off, Color Palette): not retired, they stay.

Theme **2.0.4** carries the list. Tested on kit-fresh: Theme 2.0.3 → 2.0.4 noted the 2 parts; removed from Updates
(the field with its 1 nested entry, then the entry type); the shared fields stay, the 13 page layouts still match
the engine's, 63 URLs answer 200. On the engine there is nothing to remove (Updates shows no pane). Tests:
`RetiredPartsTest`.

## 8. Next (not started)

| What |
|---|
| Agent 7's site build installs the features a brief needs (Blog, Shop…) on the new site |
