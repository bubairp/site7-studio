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
| `schema.json` | its sections, entry types and fields (`ThemeSchemaService` capture, only its sections) | New feature / Update in library (step 2) |
| `content.json` + `images/` | sample entries | step 2 |
| `preview.webp` | a picture for its card | step 2 |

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

## 2. Plan (next steps)

| Step | What |
|---|---|
| 2 | On the engine (library makers): New feature, Check, Add / Update in library; schema and sample content for the 8 features |
| 3 | Install on a site: schema, list page, template, menu link, sample entries; section placed under its sidebar heading |
| 4 | Elements that need a feature are off without it; the Content List section dropdown shows installed sections only |
| 5 | Update: adds only (new fields, entry types, settings), never removes data |
| 6 | Uninstall: refused while there are entries or uses (Content Lists, menu links, a template that is on, the list page); else backup, then delete |
| 7 | Theme build with the default list as base sections, zip / Import, docs, tests |
