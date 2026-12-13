# Portal Section Website Pages Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** HZK Admins attach published website pages to a portal section, and the section's members see them listed, each opening on the public site.

**Architecture:** A pivot table `portal_section_page` with `sort` links sections to existing `pages`. A small read service builds the visible list and the public URLs from a new `config('portal.site_url')`. In admin there's a relation manager on the Sections resource. In the portal, the section page shows the list instead of the placeholder when it has items.

**Tech Stack:** Laravel 12, Filament 4, Shield, Pest (SQLite in memory), Docker Compose.

**Spec:** `docs/plans/2026-12-13-portal-section-pages-design.md`

## Global Constraints

- Only **published** pages can be attached. Unpublished attached pages are hidden in the portal but stay attached.
- A page URL is `rtrim(site_url, '/').'/'.slug`, and the homepage (`pages.homepage = true`) is `site_url.'/'`.
- Links open in a new tab with `rel="noopener noreferrer"` and an external-link marker.
- The placeholder text "This application is under construction." shows only when the section has no visible pages.
- Admin actions are gated by `Update:PortalSection`, like the Members relation manager.
- Portal reads go through `App\Portal\Sections\SectionPages`, not Eloquent in the page.
- Backend tests: `docker compose exec -T backend php artisan test …` from the repo root.
- Docs stay generic. No organisation names.

## Review Focus

1. **A linked page is later unpublished or deleted:** hidden or removed in the portal, never a broken link or a 500. Tested in Task 1.
2. **The homepage is linked:** the URL is the site root, not `/<slug>`. Tested in Task 1.
3. **The same page is attached twice to one section:** rejected (unique), with a friendly message in admin. Tested in Task 2.
4. **`SITE_URL` with a trailing slash:** no double slash in URLs. Tested in Task 1.
5. **A non-member requesting the section page:** still a 404 (unchanged behaviour). Tested in Task 2.

---

### Task 1: Data, site URL and the read service

**Files:**
- Create: `backend/database/migrations/2026_12_13_100005_create_portal_section_page_table.php`, `backend/app/Portal/Sections/SectionPages.php`
- Modify: `backend/config/portal.php`, `backend/app/Models/PortalSection.php`, `backend/app/Models/Page.php`, `backend/phpunit.xml`, `docker-compose.yml`, `docker-compose.prod.yml`
- Test: `backend/tests/Feature/Portal/SectionPagesTest.php`

**Interfaces:**
- Produces:
  - Table `portal_section_page`:
    - `id`.
    - `portal_section_id` and `page_id` (FKs, cascade on delete).
    - `sort` (unsigned int, default 0).
    - Timestamps.
    - Unique (`portal_section_id`, `page_id`).
  - `PortalSection::pages(): BelongsToMany` (`->withPivot('sort')->withTimestamps()->orderByPivot('sort')`) and `Page::portalSections(): BelongsToMany`.
  - `config('portal.site_url')` = `env('SITE_URL', 'http://localhost')`. In phpunit.xml it's pinned via `<server name="SITE_URL" value="http://hzk.test" force="true"/>` (plus a matching `<env>`). Compose:
    - `x-laravel`: `SITE_URL: ${LOCAL_SCHEME:-http}://${APP_DOMAIN:-hzk.test}`.
    - Prod: `SITE_URL: https://www.${APP_DOMAIN:?set APP_DOMAIN}`.
  - `SectionPages::visibleFor(PortalSection $section): Collection<int, array{title: string, url: string}>`. Published pages only, in pivot `sort` order.
  - `SectionPages::urlFor(Page $page): string`.

- [ ] **Step 1: Write the failing tests.** Cover:
  - `visibleFor` returns `[['title' => 'Song list', 'url' => 'http://hzk.test/song-list'], …]` in sort order.
  - An unpublished attached page is excluded but still attached (`$section->pages()->count()` unchanged).
  - Deleting a page removes the pivot row.
  - A homepage page has URL `http://hzk.test/`.
  - With `config(['portal.site_url' => 'http://hzk.test/'])` there's no double slash.
  - Attaching the same page twice throws `UniqueConstraintViolationException`.
- [ ] **Step 2: Run them and check they fail.** Run `docker compose exec -T backend php artisan test tests/Feature/Portal/SectionPagesTest.php`. Expected: FAIL (`SectionPages` not found).
- [ ] **Step 3: Implement the migration, relations, config, compose, phpunit pins and `SectionPages`.**
- [ ] **Step 4: Run them and check they pass, then run the full suite once.**
- [ ] **Step 5: Commit**: `feat: link website pages to portal sections`.

### Task 2: Admin relation manager and the portal section page list

**Files:**
- Create: `backend/app/Filament/Resources/PortalSections/RelationManagers/PagesRelationManager.php`
- Modify: `backend/app/Filament/Resources/PortalSections/PortalSectionResource.php` (`getRelations()` adds `PagesRelationManager` after `MembersRelationManager`), `backend/app/Filament/Portal/Pages/SectionPage.php`, `backend/resources/views/filament/portal/section.blade.php`, `backend/public/css/portal.css`, `README.md` (Portal section: one line on website pages and `SITE_URL`)
- Test: `backend/tests/Feature/Portal/Admin/SectionPagesRelationManagerTest.php`, `backend/tests/Feature/Portal/PortalPagesTest.php`

**Interfaces:**
- Consumes: `PortalSection::pages()` and `SectionPages::visibleFor()` (Task 1).
- Produces:
  - `PagesRelationManager` (relationship `pages`, title "Website pages"):
    - Columns: title, slug, published, and an open-on-site link via `SectionPages::urlFor`.
    - `->reorderable('sort')`.
    - `AttachAction`, whose searchable select is limited to `published = true` pages (`recordSelectOptionsQuery`) and preloads the list.
    - `DetachAction` and `DetachBulkAction`.
    - `canViewForRecord` and every action gated by `Update:PortalSection`, the same way as `MembersRelationManager`.
    - Attaching a page that's already attached shows a friendly notification. Filament's AttachAction already excludes attached records from the options, so verify that and test it.
  - `SectionPage` exposes the visible pages to its view. The view renders a **Website pages** list (title, ↗ marker, `target="_blank" rel="noopener noreferrer"`) when non-empty, otherwise the existing placeholder.

- [ ] **Step 1: Write the failing tests.**
  - Admin (Livewire, admin panel, super_admin):
    - Attaching a published page creates the pivot row.
    - An unpublished page isn't offered.
    - Detach works.
    - Reordering updates `sort`.
    - A role with `View`/`ViewAny:PortalSection` but not `Update` can't see the relation manager (`canViewForRecord` false).
  - Portal (`http://portal.hzk.test/sections/{slug}` as a member):
    - Linked published pages appear in order, with the correct `href`, `target="_blank"` and no placeholder.
    - With only unpublished linked pages, the placeholder shows.
    - A non-member still gets 404.
- [ ] **Step 2: Run them and check they fail.**
- [ ] **Step 3: Implement it.**
- [ ] **Step 4: Run them and check they pass, then run the full suite once.**
- [ ] **Step 5: Commit**: `feat: show linked website pages on portal sections`.

### Task 3: Show page contents as cards (revision, owner feedback)

The owner expected the section to **display** the selected pages, not list links. The spec section "Portal section page (revised)" is binding. This task replaces Task 2's link list on the portal side only. The admin relation manager is unchanged.

**Files:**
- Modify: `backend/app/Portal/Sections/SectionPages.php`, `backend/app/Filament/Portal/Pages/SectionPage.php`, `backend/resources/views/filament/portal/section.blade.php`, `backend/public/css/portal.css`
- Create (if it keeps the view small): `backend/resources/views/filament/portal/partials/page-card.blade.php`
- Test: `backend/tests/Feature/Portal/PortalPagesTest.php`, `backend/tests/Feature/Portal/SectionPagesTest.php`

**Interfaces:**
- Consumes: `PortalSection::pages()`, `SectionPages::urlFor()`, `SectionPages::linkableQuery()` rules (live and top-level).
- Produces:
  - `SectionPages::visibleFor(PortalSection $section): Collection<int, Page>` now returns the **Page models** (live, top-level, in pivot sort then pivot id order), with `banner`, `assets` and `featuredLinks` eager-loaded. Update its callers and tests.
  - Each card has:
    - Title.
    - Banner image (when set).
    - `content` HTML rendered unescaped (trusted editor HTML, as the website does) inside a `fi-prose` wrapper.
    - Attachments as download links (use the same public asset URL the API uses).
    - Featured links on Feature pages (label, URL, icon SVG via the existing `icon_svg`).
    - On Collection pages, or pages with an embed or Facebook page, the line "See the full page on the website" linking to `urlFor()`.
    - A footer link "View on website ↗" (`target="_blank" rel="noopener noreferrer"`).
  - Layout: one column on mobile, a 2-column grid from `md`, 3 from `xl` (plain CSS in `portal.css`, media queries, no build step).

- [ ] **Step 1: Write the failing tests.**
  - A member sees one card per visible page in order.
  - Each card shows the content HTML (an `<h2>` and a `<ul>` from the page content render as HTML, not escaped).
  - An attachment's download link and filename are shown.
  - A Feature page shows its featured link labels and URLs.
  - A Collection page shows "See the full page on the website" with the correct URL.
  - Each card has a "View on website" link with `target="_blank"` and `rel="noopener noreferrer"`.
  - The placeholder shows only when no pages are visible.
  - A non-member still gets 404.
  - `visibleFor` returns Page models with the relations loaded (no N+1: assert the query count stays constant with 1 vs 3 pages, or `relationLoaded`).
- [ ] **Step 2: Run them and check they fail.**
- [ ] **Step 3: Implement it.**
- [ ] **Step 4: Run them and check they pass, then run the full suite once.**
- [ ] **Step 5: Commit**: `feat: show website page contents on portal sections`.

### Task 4: Render every page part in the portal, with posts in a pop-up (revision 2, owner feedback)

The owner doesn't want any "See the full page on the website" or "View on website" links. Cards render every part the website shows, and collection posts open in a large pop-up ("like a mini browser"). The spec section "Portal section page (revised)" is binding.

**Files:**
- Modify: `backend/app/Portal/Sections/SectionPages.php`, `backend/app/Filament/Portal/Pages/SectionPage.php`, `backend/resources/views/filament/portal/partials/page-card.blade.php`, `backend/resources/views/filament/portal/section.blade.php`, `backend/public/css/portal.css`
- Create: a post pop-up view partial (`backend/resources/views/filament/portal/partials/post.blade.php`)
- Test: `backend/tests/Feature/Portal/PortalPagesTest.php`, `backend/tests/Feature/Portal/SectionPagesTest.php`

**Interfaces:**
- `SectionPages::visibleFor()` also eager-loads `embed` and `facebookPage`.
- `SectionPages::latestPosts(Page $collection, int $limit = 12): Collection<int, Page>`: the live entries of a Collection page, newest first (`published_at` desc, then `id` desc), with `banner` and `author` loaded. Same rule as `Api\Pages\EntryController::index`.
- `SectionPages::facebookPostsFor(Page $page): array`: the feed from `App\Integrations\Facebook\FacebookPosts::for($page->facebookPage)`. Empty when there's no Facebook page or the service fails, and never throws.
- `SectionPages::findPost(PortalSection $section, int $postId): Page`. It throws a 404 unless the post is a live entry whose parent is a visible (live, top-level, linked) Collection page of that section.
- `SectionPage`: a Filament `Action` named `openPost` (argument `post`, the id), shown as a large modal (`->modalWidth(Width::FiveExtraLarge)` or `Screen`, slide-over off, no submit button, close only). Its content is the post's banner, title, date, author, `contentHtml()`-rewritten content and attachments. It resolves the post through `findPost()` on every call.
- Card order: banner, content, embed, Facebook posts, attachments, featured links (Feature), posts list (Collection). Remove "See the full page on the website" and the "View on website" footer.

- [ ] **Step 1: Write the failing tests.**
  - The card shows the embed code HTML.
  - The card shows Facebook post text from a faked `FacebookPosts` binding, and stays empty without failing when the service throws.
  - A Collection card lists its 12 newest live posts. Drafts, future posts and posts beyond 12 aren't listed.
  - No "View on website" or "See the full page" text appears.
  - `openPost` on a listed post shows its title and content in the modal.
  - `openPost` with the id of a post from an unlinked collection, a draft post, or a post from another section's page is refused (404 or no modal) and shows no content.
- [ ] **Step 2: Run them and check they fail.**
- [ ] **Step 3: Implement it.**
- [ ] **Step 4: Run them and check they pass, then run the full suite once.**
- [ ] **Step 5: Commit**: `feat: render full page contents and posts in portal sections`.
