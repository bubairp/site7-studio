# 65 — Site features (install / uninstall)

A new site starts with the default sections; the rest (Blog, Case Studies, Portfolio, Team, Shop, Gallery,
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
| Team | Team Members (`teamMembers`) | `team/{slug}` | Team Member (`teamMember`) |
| Services (default) | Services (`services`) | `services/{slug}` | Service |
| Shop | Products, Product Categories (`productCategories`), Product Reviews (`productReviews`) | `products/{slug}`, `products/category/{slug}` | Product (`product`), Book |
| Gallery | Galleries (`gallery`), Gallery Categories (`galleryCategories`) | `gallery/{slug}` | Gallery |
| Testimonials | Testimonials | — | Testimonial (`testimonial`) |
| Pricing | Pricing Plans (`pricingPlans`), Pricing Features (`pricingFeatures`), Pricing Feature Groups (`pricingFeatureGroups`) | — | Pricing Plan, Pricing Plan (Service), Pricing Feature, Pricing Feature Group |
| (Blog + Shop) | Authors (`authors`) | `authors/{slug}` | Author (`author`) |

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

## 1. Plan (next steps)

| Step | What |
|---|---|
| 0b | Entries sidebar: PAGES, CONTENT, CATEGORIES, REVIEWS, PRICING, BUILDER, SITE SETTINGS, THEME, SEO; no empty headings |
| 1 | Feature package format (`features/<handle>/`: manifest, schema.json, sample content, preview), Features page (read-only) |
| 2 | On the engine (library makers): New feature, Check, Add / Update in library; the 9 feature packages |
| 3 | Install on a site: schema, list page, template, menu link, sample entries; section placed under its sidebar heading |
| 4 | Elements that need a feature are off without it; the Content List section dropdown shows installed sections only |
| 5 | Update: adds only (new fields, entry types, settings), never removes data |
| 6 | Uninstall: refused while there are entries or uses (Content Lists, menu links, a template that is on, the list page); else backup, then delete |
| 7 | Theme build with the default list as base sections, zip / Import, docs, tests |
