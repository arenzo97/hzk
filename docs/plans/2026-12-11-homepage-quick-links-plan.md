# Homepage Quick Links Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let admins add up to 8 quick links (label, URL, optional Heroicon) to the homepage, rendered as a frosted-glass dock overlapping the bottom of the homepage banner.

**Architecture:** Reuse the `featured_links` table. Add `sort` (fixing the bug where reordering isn't saved) and `icon` (a Heroicons outline name). The API returns the icon's SVG markup, rendered on the backend with blade-icons, so the Astro frontend needs no icon library. The admin featured-links repeater moves into its own section, shown for feature pages and for the homepage.

**Tech Stack:** Laravel + Filament 4 (Pest tests, run in Docker), `blade-ui-kit/blade-heroicons` (already installed through Filament), Astro 7 + Tailwind 4.

**Spec:** `docs/plans/2026-12-11-homepage-quick-links-design.md`

## Global Constraints

- Icons: Heroicons **outline** set only (`heroicon-o-*`). The default is no icon. No new backend or frontend dependency.
- Homepage cap: **8** quick links. Feature pages: no cap (unchanged).
- Feature-page pill buttons keep their current look. Their only change is that saved order is respected.
- The dock renders **nothing** (no panel, margin or gap) when the homepage has no usable links. It does not depend on Highlights.
- External links: `target="_blank" rel="noopener noreferrer"`, a ↗ marker and screen-reader text "(opens in a new tab)". Internal links (starting with `/`, or same host as the request) open in the same tab.
- Backend tests run via `docker compose exec -T backend php artisan test …`. Ignore the host PHP.
- **No git writes.** Each task ends with a pause for the user to commit with their own message.
- Docs and copy stay generic. Never mention the organisation's name.

## Review Focus

1. **Existing links with `sort` = 0:** after the migration, older feature-page links must keep their creation order (tie-break on `id`). Tested in Task 1.
2. **A stored icon name that isn't a real Heroicon** (old data, or a package update removed it): the API returns `icon_svg: null` instead of a 500. Tested in Task 1.
3. **Internal paths like `/events`:** must save through the admin (the current `->url()` rule rejects them), and `javascript:` URLs or bare text must be rejected. Tested in Task 2.
4. **A link with an empty label or URL** (both columns are nullable): the dock skips it, and if no usable links remain the dock is not rendered. Checked in Task 3.
5. **Long labels** ("Prayer requests & pastoral care"): the tile clamps to 2 lines and doesn't stretch the dock. Checked manually in Task 3.

---

### Task 1: Ordered featured links with icons in the API

**Files:**
- Create: `backend/database/migrations/2026_12_11_000000_add_sort_and_icon_to_featured_links_table.php`
- Create: `backend/app/Support/Heroicons.php`
- Modify: `backend/app/Models/FeaturedLink.php`, `backend/app/Models/Page.php:153-156`, `backend/app/Http/Controllers/Api/Pages/FeaturedLinkController.php`
- Test: `backend/tests/Feature/FeaturedLinkApiTest.php`

**Interfaces:**
- Produces:
  - `featured_links.sort` unsigned int, default 0; `featured_links.icon` nullable string.
  - `App\Support\Heroicons::exists(?string $name): bool`, true only for `heroicon-o-<file>` where `vendor/blade-ui-kit/blade-heroicons/resources/svg/o-<file>.svg` exists.
  - `App\Support\Heroicons::svg(?string $name, string $class = ''): ?string` returns `svg($name, $class)->toHtml()` or null when `!exists($name)`.
  - `FeaturedLink` fillable gains `sort` and `icon`; appended attribute `icon_svg` (`Heroicons::svg($this->icon)`).
  - `Page::featuredLinks()` is ordered by `sort` then `id`.
  - `GET /api/pages/{id}/featured` returns `[{label, url, icon, icon_svg, …}]` in that order.

- [ ] **Step 1: Write the failing tests** in `FeaturedLinkApiTest.php` (namespace `Tests\Feature\FeaturedLinkApiTest`, use `Page::factory()` and `$page->featuredLinks()->create([...])`):

```php
it('returns featured links ordered by sort then id', function () {
    $page = Page::factory()->create();
    $page->featuredLinks()->create(['name' => 'b', 'label' => 'B', 'url' => '/b', 'sort' => 2]);
    $page->featuredLinks()->create(['name' => 'a', 'label' => 'A', 'url' => '/a', 'sort' => 1]);
    $page->featuredLinks()->create(['name' => 'c', 'label' => 'C', 'url' => '/c', 'sort' => 2]);

    $this->getJson("/api/pages/{$page->id}/featured")->assertOk()
        ->assertJsonPath('0.label', 'A')->assertJsonPath('1.label', 'B')->assertJsonPath('2.label', 'C');
});

it('keeps creation order for links that all have the default sort', function () { /* three links, no sort → labels in insert order */ });

it('returns the icon name and its svg markup', function () {
    // icon 'heroicon-o-calendar' → json 0.icon === 'heroicon-o-calendar', 0.icon_svg starts with '<svg'
});

it('returns a null icon_svg when no icon is set', function () { /* icon null → 0.icon_svg null */ });

it('returns a null icon_svg for an unknown icon name instead of failing', function () {
    // icon 'heroicon-o-not-a-real-icon' and icon 'heroicon-s-calendar' (solid, not allowed) → assertOk, icon_svg null
});
```

- [ ] **Step 2: Run them and confirm they fail**

Run: `docker compose exec -T backend php artisan test --filter=FeaturedLinkApiTest`
Expected: FAIL (unknown column `sort` / `icon`)

- [ ] **Step 3: Implement** the migration (`sort` after `url`, default 0; `icon` nullable, with a column comment in the style of the original migration), `Heroicons::exists` / `Heroicons::svg`, the `FeaturedLink` fillable, `$appends = ['icon_svg']` with its accessor, and `->orderBy('sort')->orderBy('id')` on `Page::featuredLinks()`. Make the controller use `Page::findOrFail($pageId)->featuredLinks` so the order is in one place. An unknown page id returning 404 instead of `[]` is acceptable; the frontend already treats a failed fetch as `[]`.

- [ ] **Step 4: Run the tests and confirm they pass**

Run: `docker compose exec -T backend php artisan migrate && docker compose exec -T backend php artisan test --filter=FeaturedLinkApiTest`
Expected: PASS (5 tests)

- [ ] **Step 5: Run the full suite** with `docker compose exec -T backend php artisan test`. Expected: all green.

- [ ] **Step 6: Pause.** Report the changes, then stop so the user can commit.

---

### Task 2: Admin "Quick links" editor with icon picker

**Files:**
- Modify: `backend/app/Filament/Resources/PageResource.php:106-170` (move the repeater out of "Page options" into its own section), `backend/app/Support/Heroicons.php`
- Test: `backend/tests/Feature/PageFeaturedLinksFormTest.php`

**Interfaces:**
- Consumes: `Heroicons::exists`, `Heroicons::svg` and the `sort` and `icon` columns from Task 1.
- Produces:
  - `Heroicons::search(string $query, int $limit = 50): array<string,string>` returns `heroicon-o-*` names whose readable name contains the query (case-insensitive), mapped to the HTML option label (`Heroicons::svg($name, 'size-5 inline')` plus the readable name).
  - `Heroicons::label(string $name): string`: readable name from the file name, e.g. `heroicon-o-academic-cap` → "Academic cap".
  - `PageResource::FEATURED_LINKS_HOMEPAGE_MAX = 8`.

- [ ] **Step 1: Write the failing tests** in `PageFeaturedLinksFormTest.php`. Copy the `beforeEach` from `PageEmbedTest.php`, using permissions `ViewAny:Page`, `View:Page` and `Update:Page`. Test through `Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])`:

```php
it('shows the featured links editor for the homepage and labels it Quick links', function () {
    // homepage page → assertFormFieldExists('featured_links') and assertSee('Quick links')
});
it('shows the featured links editor for feature pages', function () { /* type FEATURE, homepage false → field visible */ });
it('hides the featured links editor for basic pages', function () { /* type BASIC → assertFormFieldHidden('featured_links') */ });
it('saves the dragged order of featured links', function () {
    // fill featured_links with two items in order [B, A] → call('save') → $page->featuredLinks->pluck('label') === ['B','A']
});
it('saves an icon and leaves it empty by default', function () { /* one item with icon heroicon-o-calendar, one without → icons ['heroicon-o-calendar', null] */ });
it('rejects an icon that is not a heroicons outline icon', function () { /* icon 'heroicon-s-calendar' → assertHasFormErrors */ });
it('accepts internal paths and full urls but rejects other values', function () {
    // '/events' and 'https://example.com/give' save; 'javascript:alert(1)' and 'events' → errors
});
it('caps the homepage at 8 quick links but not feature pages', function () {
    // homepage with 9 items → error on featured_links; feature page with 9 items → saves
});
it('finds icons by readable name', function () {
    expect(Heroicons::search('calen'))->toHaveKey('heroicon-o-calendar');
    expect(Heroicons::label('heroicon-o-academic-cap'))->toBe('Academic cap');
});
```

Repeater items are edited via the "Edit details" slide-over action. Where driving that action is awkward, fill the repeater state directly with `fillForm(['featured_links' => [...]])` and assert on the saved records.

- [ ] **Step 2: Run them and confirm they fail**

Run: `docker compose exec -T backend php artisan test --filter=PageFeaturedLinksFormTest`
Expected: FAIL (field hidden on the homepage, no `icon` field, `/events` rejected)

- [ ] **Step 3: Implement**
  - Move the repeater into a new `Section::make(fn (Get $get) => $get('homepage') ? 'Quick links' : 'Featured links')`, placed after "Page options". It's visible when `homepage` is true **or** `type === FEATURE`. On the homepage, add a description: "Shown as icon shortcuts at the bottom of the homepage banner."
  - On the repeater: `->orderColumn('sort')`, `->maxItems(fn (Get $get) => $get('homepage') ? self::FEATURED_LINKS_HOMEPAGE_MAX : null)`.
  - Add an `icon` field to both the slide-over form and the read-only fieldset (so the value is in the repeater state): a `Select::make('icon')`, nullable, `->searchable()`, `->allowHtml()`, `->getSearchResultsUsing(fn (string $s) => Heroicons::search($s))`, `->getOptionLabelUsing(fn ($v) => Heroicons::svg($v, 'size-5 inline').' '.Heroicons::label($v))`, and a rule that fails unless `Heroicons::exists($value)`. Placeholder: "No icon".
  - URL field: remove `->url()` and `->prefix('https://')`. Validate with a rule that passes only for a value starting with a single `/` (not `//`), or a valid URL whose scheme is `http` or `https`. Helper text: "A page on this site (e.g. /events) or a full web address."

- [ ] **Step 4: Run the tests and confirm they pass**

Run: `docker compose exec -T backend php artisan test --filter=PageFeaturedLinksFormTest`
Expected: PASS (9 tests)

- [ ] **Step 5: Run the full suite** with `docker compose exec -T backend php artisan test`. Expected: all green.

- [ ] **Step 6: Check manually in the admin.** Open the homepage edit screen. Confirm the "Quick links" section appears, searching "heart" shows the heart icon with a preview, reordering persists after save and reload, and a 9th link can't be added.

- [ ] **Step 7: Pause.** Report the changes, then stop so the user can commit.

---

### Task 3: Glass dock on the homepage

**Files:**
- Create: `frontend/src/components/Sections/QuickLinks.astro`
- Modify: `frontend/src/lib/api.ts:91-94` (`FeaturedLink` type and a link helper), `frontend/src/pages/index.astro`

**Interfaces:**
- Consumes: `GET /api/pages/{id}/featured` from Task 1 (`label`, `url`, `icon`, `icon_svg`, already in `sort` order).
- Produces:
  - `FeaturedLink` gains `icon?: string | null; icon_svg?: string | null;` and its `label`/`url` become `string | null`.
  - `isExternalLink(url: string, current: URL): boolean` in `api.ts` returns false for paths starting with a single `/` and for absolute URLs whose host equals `current.host`; true otherwise.
  - `<QuickLinks links={FeaturedLink[]} />` renders nothing when no link has both a label and a URL.

There is no frontend test runner, and adding one is out of scope (no new dependencies). This task is verified with the build plus manual checks.

- [ ] **Step 1: Update the types and add `isExternalLink`** in `api.ts`.

- [ ] **Step 2: Build `QuickLinks.astro`**, matching the approved mockup (`.superpowers/brainstorm/*/content/quick-links-style.html`, option A, and `dock-mobile.html`, option 1):
  - Filter to links with a non-empty `label` and `url`. If none are left, output nothing.
  - `<nav aria-label="Quick links">` wrapping `<ul>`, inside a `Container`. The panel uses `relative z-10 -mt-16 sm:-mt-20 rounded-3xl bg-surface/70 backdrop-blur-xl ring-1 ring-white/60 shadow-[0_10px_30px_-10px_rgb(22_32_31/0.35)]` (tune it to the mockup; dark mode works through the tokens).
  - Grid: `grid-cols-3 min-[420px]:grid-cols-4 lg:grid-flow-col lg:auto-cols-fr lg:grid-cols-none` (one row on desktop, wraps on phones).
  - Tile `<a>`: a flex column, centred, `min-h-11`, rounded, a visible focus ring, `hover:bg-surface` and a transform-only hover lift. The icon box is a `size-11 rounded-xl bg-linear-135 from-primary-light to-primary text-white` square holding `<Fragment set:html={link.icon_svg} />` (class it with `[&>svg]:size-6`, `aria-hidden`). Without an icon it shows `label.trim().charAt(0).toUpperCase()` in the serif font. The label is `text-sm font-semibold line-clamp-2`.
  - External links (`isExternalLink(link.url, Astro.url)`) get `target="_blank" rel="noopener noreferrer"`, a small ↗ after the label (`aria-hidden`) and `<span class="sr-only">(opens in a new tab)</span>`.

- [ ] **Step 3: Wire it into `index.astro`.** Fetch `homepage ? getFeaturedLinks(homepage.id) : []` alongside the Facebook feed, and render `<QuickLinks links={quickLinks} />` immediately before `<Highlights …/>`. Nothing else on the page changes.

- [ ] **Step 4: Build**

Run: `docker compose exec -T frontend npm run build`
Expected: completes with no errors.

- [ ] **Step 5: Check manually** at 360px, 768px and 1280px widths, in light and dark themes, with both the gradient hero and a banner photo, using:
  - 6 links (a mix of icon and no-icon, internal `/events`, external `https://…`): one row on desktop and a 3- or 4-column grid on phones. External tiles show ↗ and open a new tab; internal tiles don't.
  - 1 link, and 8 links with one long label: the dock stays tidy and the label clamps at 2 lines.
  - 0 links, and 1 link with an empty label: there is no dock and no gap, and the page looks identical to before.
  - A feature page with links: the pills display in the saved order, with no visual change.
  - Keyboard Tab through the dock: the focus ring is visible on every tile.

- [ ] **Step 6: Pause.** Report the changes and any screenshots, then stop so the user can commit.
