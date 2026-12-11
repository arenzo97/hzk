# HZK-59 Hide/show pages in navigation Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let admins keep a top-level page live but out of the header menu, reachable only by its link.

**Architecture:** A `nav_show` boolean on `pages` (default `true`), edited in the Filament page form and shown in the pages table. The API is unchanged (it already returns all columns); the Astro header filters out `nav_show === false`.

**Tech Stack:** Laravel + Filament 4 + Pest (backend), Astro + TypeScript (frontend).

**Spec:** `docs/plans/2026-12-11-hide-pages-from-nav-design.md`

## Global Constraints

- Column name: `nav_show`, boolean, not null, default `true`.
- Form label: "Show in menu"; helper text: "Hidden pages are still reachable by their link."
- No `noindex`, no API endpoint changes, entries untouched.
- User commits themselves — stop after each task for review instead of committing.

## Review Focus

- A page with `nav_show = false` is still served by `GET /api/pages/{slug}` (200) — the whole point of the feature.
- A hidden page still appears in `GET /api/pages` (the homepage and future uses rely on the full list); only the header filters.
- Frontend receives an older/absent `nav_show` (undefined) → page is shown (filter on `=== false`, not falsy).
- Creating a page without touching the toggle → `nav_show` is `true`.
- A draft page with `nav_show = true` stays out of the menu and 404s (existing `live()` scope still applies).

---

### Task 1: Backend — `nav_show` column, model, admin form and table

**Files:**
- Create: `backend/database/migrations/2026_12_11_120000_add_nav_show_to_pages_table.php`
- Modify: `backend/app/Models/Page.php` (`$fillable`, `$casts`)
- Modify: `backend/app/Filament/Resources/PageResource.php` (Page options section ~line 77; table columns ~line 234)
- Test: `backend/tests/Feature/PageNavShowTest.php`

**Interfaces:**
- Produces: `pages.nav_show` boolean in every `/api/pages` and `/api/pages/{slug}` JSON object.

- [ ] **Step 1: Write the failing tests** in `PageNavShowTest.php` (namespace `Tests\Feature\PageNavShowTest`, same `beforeEach` admin/role setup as `PageBannerTest`, with `Create` added to the permissions):

```php
it('shows new pages in the menu by default', function () {
    $page = Page::factory()->create(['slug' => 'about']);

    expect($page->fresh()->nav_show)->toBeTrue();
    $this->getJson('/api/pages/about')->assertJsonPath('nav_show', true);
});

it('still serves a page hidden from the menu by its link', function () {
    Page::factory()->create(['slug' => 'secret', 'nav_show' => false]);

    $this->getJson('/api/pages/secret')->assertOk()->assertJsonPath('nav_show', false);
});

it('keeps hidden pages in the page list with their flag', function () {
    Page::factory()->create(['slug' => 'secret', 'nav_show' => false]);

    $this->getJson('/api/pages')->assertOk()
        ->assertJsonPath('0.slug', 'secret')
        ->assertJsonPath('0.nav_show', false);
});

it('does not serve a hidden draft page', function () {
    Page::factory()->draft()->create(['slug' => 'secret', 'nav_show' => false]);

    $this->getJson('/api/pages/secret')->assertNotFound();
});

it('lets an admin hide a page from the menu', function () {
    $page = Page::factory()->create();

    Livewire::actingAs($this->admin)
        ->test(EditPage::class, ['record' => $page->getRouteKey()])
        ->fillForm(['nav_show' => false])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->fresh()->nav_show)->toBeFalse();
});
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `cd backend && php artisan test --filter=PageNavShowTest`
Expected: FAIL (no `nav_show` column / unknown form field).

- [ ] **Step 3: Migration** — `Schema::table('pages', ...)` adds `$table->boolean('nav_show')->default(true)->comment('Show this page in the header menu; hidden pages stay reachable by link')`; `down()` drops it. Adding a plain column doesn't rebuild the table on SQLite, so no `restorePartialIndexes()` needed — but run the full suite in Step 6 to confirm the partial unique indexes survive.

- [ ] **Step 4: Model** — add `'nav_show'` to `$fillable` and `'nav_show' => 'boolean'` to `$casts` on `Page`.

- [ ] **Step 5: Filament** — in the **Page options** section add `ToggleButtons::make('nav_show')` mirroring the `homepage` toggle style (`->label('Show in menu')->boolean()->grouped()->options([true => 'Yes', false => 'No'])->default(true)->helperText('Hidden pages are still reachable by their link.')`). In the table, add after `published`: `IconColumn::make('nav_show')->label('In menu')->boolean()->trueIcon('heroicon-o-eye')->falseIcon('heroicon-o-eye-slash')->trueColor('success')->falseColor('gray')->tooltip(fn (bool $state) => $state ? 'Shown in menu' : 'Link only')`.

- [ ] **Step 6: Run tests to verify they pass**

Run: `cd backend && php artisan test --filter=PageNavShowTest && php artisan test`
Expected: all PASS.

- [ ] **Step 7: Stop for review; user commits.**

---

### Task 2: Frontend — filter hidden pages out of the header

**Files:**
- Modify: `frontend/src/lib/api.ts:24-42` (`Page` interface)
- Modify: `frontend/src/components/Layout/Header.astro:12`

**Interfaces:**
- Consumes: `nav_show: boolean` on each page from `GET /api/pages` (Task 1).

- [ ] **Step 1: Type** — add to `Page`: `/** False for link-only pages, left out of the header menu. */ nav_show?: boolean;`

- [ ] **Step 2: Header** — change the filter to `page.homepage !== true && page.nav_show !== false` (strict `!== false` so an absent flag still shows the page).

- [ ] **Step 3: Verify**

Run: `cd frontend && npx astro check`
Expected: 0 errors.
Manual: with the stack running, hide a page in admin → it disappears from desktop and mobile menus; visiting `/<slug>` still renders it.

- [ ] **Step 4: Stop for review; user commits.**
