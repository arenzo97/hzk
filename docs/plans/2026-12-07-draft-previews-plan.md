# Draft previews and page row actions: implementation plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Admins who are signed in to the CMS see draft pages and posts at their real URLs on the public site, any admin can hand out an expiring preview link for a draft, and the Pages list (and Posts list) collapse their row actions into one three-dot menu.

**Architecture:** The CMS (`admin.<domain>`) and the site (`<domain>` / `www.<domain>`) live on different hosts, and the site renders server side through the internal `API_URL`, so the browser's Filament session never reaches the API. A small encrypted **draft token** bridges that gap. Two kinds exist: a **session token**, set by the CMS as a cookie on the parent domain while an admin is signed in, and a **link token**, put in a `?preview=` query string by a "Share preview link" action. Astro reads either one and forwards it to the API as an `X-Draft-Token` header. The API then serves a draft only if the token allows that page. Draft responses are marked `is_draft`, are never cached and are never indexed.

**Tech Stack:** Laravel 12, Filament 4, PHP 8.4, PHPUnit 11 (SQLite in memory), Astro 7 (SSR, node adapter), Tailwind 4.

**Spec:** none written separately. The decisions below are the spec.

## Decisions

- **Draft** = `! Page::isLive()`, meaning `published = false` or `published_at` in the future (the same rule as `scopeLive`).
- **What gets draft access:** only the *detail* endpoints: `GET /api/pages/{slug}`, `GET /api/pages/{slug}/entries/{entry}`, and the collection lookup behind `GET /api/pages/{slug}/entries`. Listings (`GET /api/pages` for the nav and homepage, the entries list) stay live-only, so the nav and post lists look the way visitors will see them.
- **Session token:** issued only to users who pass `can('viewAny', Page::class)`. The permission is checked again on every API call, so a deleted user or a revoked role stops working straight away. It expires after `session.lifetime` minutes and is refreshed on every authenticated panel request. It is removed on logout.
- **Link token:** covers one page; for an entry it also covers that entry's collection, so the URL resolves. It is valid for 7 days, needs no sign-in, and is meant for sharing with reviewers.
- Only the frontend server reads the cookie (HttpOnly). The value is a Laravel `Crypt::encryptString` payload that the frontend never decodes.
- Draft homepages are out of scope: the homepage comes from the live-only `/api/pages` listing, so the row's view/preview action is hidden for a draft homepage.

## Global Constraints

- Run backend tests with `docker compose exec -T backend php artisan test --filter=<Name>` from the repo root. Frontend check: `docker compose exec -T frontend npx astro check`.
- Cookie name `hzk_draft`; header `X-Draft-Token`; query parameter `preview`.
- Cookie attributes: `Domain` = `config('drafts.cookie_domain')`, `Path=/`, `HttpOnly`, `SameSite=Lax`, `Secure` only when `config('drafts.site_url')` is https.
- Link token lifetime: 7 days (`config('drafts.link_ttl_days')`, default `7`).
- New env vars: `PUBLIC_SITE_URL` (local `http://hzk.test`, prod `https://www.${APP_DOMAIN}`) and `DRAFT_COOKIE_DOMAIN` (default `.` + host of `PUBLIC_SITE_URL` minus a leading `www.`, e.g. `.hzk.test`).
- Every response that served a draft carries `Cache-Control: private, no-store` and `X-Robots-Tag: noindex`, from both the API and the Astro page.
- Docs say "Project Hezekiah" only: no organisation names or real domains.
- No commits by the agent: each task ends by stopping for the user to commit.

## Review Focus

1. **Link token for page A used on page B** (or on another entry in the same collection): must 404. Test in Task 2.
2. **Admin's role loses `ViewAny:Page`, or the user is deleted, while the cookie is still valid:** drafts 404 on the next request. Test in Task 2.
3. **Scheduled page (published, `published_at` tomorrow):** treated as a draft: hidden without a token, shown with `is_draft: true` with one. Test in Task 2.
4. **Expired or tampered token (garbage string, edited ciphertext, token signed with an old APP_KEY):** behaves like no token (404 for drafts, live pages still 200), never a 500. Test in Task 1 and Task 2.
5. **Draft responses getting cached or indexed:** API and Astro responses for drafts send `no-store` and `noindex`, while live pages viewed by a signed-in admin do not. Test in Task 2 (API); manual check in Task 4 (Astro).

---

### Task 1: Draft token

**Files:**
- Create: `backend/config/drafts.php`
- Create: `backend/app/Support/DraftAccess.php`
- Modify: `backend/app/Models/Page.php` (add `isLive()`, `is_draft` accessor and append)
- Modify: `backend/app/Providers/AppServiceProvider.php` (request-scoped binding)
- Modify: `docker-compose.yml`, `docker-compose.prod.yml`, `backend/.env.example`, `README.md` (env vars from Global Constraints)
- Test: `backend/tests/Unit/DraftAccessTest.php` (uses `Tests\TestCase` + `RefreshDatabase`)

**Interfaces:**
- Produces:
  - `config('drafts.site_url')`, `config('drafts.cookie_domain')`, `config('drafts.cookie_name')` (`'hzk_draft'`), `config('drafts.header')` (`'X-Draft-Token'`), `config('drafts.link_ttl_days')` (`7`).
  - `DraftAccess::issueForUser(User $user): string`: payload `{kind: 'session', uid, exp: now + session.lifetime min}`.
  - `DraftAccess::issueForPage(Page $page): string`: payload `{kind: 'link', page: id, parent: parent_id|null, exp: now + link_ttl_days}`.
  - `DraftAccess::fromToken(?string $token): DraftAccess`: never throws; a bad, expired or missing token gives a grant that allows nothing.
  - `DraftAccess::fromRequest(Request $request): DraftAccess`: reads `config('drafts.header')`.
  - `DraftAccess::allows(Page $page): bool`: a live page → `true`; a session grant → the user still exists and `can('viewAny', Page::class)`; a link grant → `$page->id` is `page` or `parent`.
  - `DraftAccess::isEmpty(): bool`.
  - `Page::isLive(): bool`, and the `is_draft` attribute (appended, so it is in API JSON).
  - Container binding: `DraftAccess::class` resolves to `DraftAccess::fromRequest(request())`.

- [ ] **Step 1: Write the failing tests** in `DraftAccessTest`:
  - `test_session_token_allows_any_draft_for_page_viewers`: a user with `ViewAny:Page`, `issueForUser` → `fromToken(...)->allows($draft)` is true for two different drafts.
  - `test_session_token_denied_once_permission_revoked`: revoke the permission (or delete the user) after issuing → `allows($draft)` false.
  - `test_link_token_allows_only_its_page_and_parent`: an entry under a draft collection → allows the entry and the collection; does not allow a sibling draft entry or another draft page.
  - `test_expired_token_allows_nothing`: `travel(8)->days()` after `issueForPage` → false; `travel(121)->minutes()` after `issueForUser` → false.
  - `test_garbage_token_allows_nothing_but_live_pages`: `fromToken('nope')` and `fromToken(null)` → `isEmpty()` true, `allows($draft)` false, `allows($live)` true.
  - `test_scheduled_page_is_draft`: `published = true`, `published_at = tomorrow` → `isLive()` false, `is_draft` true.

- [ ] **Step 2: Run them to see them fail:** `docker compose exec -T backend php artisan test --filter=DraftAccessTest` → FAIL (class not found).

- [ ] **Step 3: Implement** `config/drafts.php`, `DraftAccess`, `Page::isLive()` / `is_draft`, and the binding. Use `Crypt::encryptString(json_encode($payload))`; catch `DecryptException` and JSON errors in `fromToken`. `isLive()` mirrors `scopeLive`: `published && (published_at === null || published_at <= now())`. Add the env vars to both compose files' `backend.environment` and to `.env.example`, and add a short "Draft previews" paragraph to the README.

- [ ] **Step 4: Run the tests:** same command → PASS.

- [ ] **Step 5: Stop for the user to commit.** Suggested message: `feat: draft access tokens`

---

### Task 2: API serves drafts to valid tokens

**Files:**
- Modify: `backend/app/Http/Controllers/Api/PageController.php` (`show`)
- Modify: `backend/app/Http/Controllers/Api/Pages/EntryController.php` (`show`, `collection()`)
- Modify: `backend/app/Http/Resources/CollectionEntryResource.php` (add `'is_draft' => $this->is_draft`)
- Test: `backend/tests/Feature/DraftPreviewApiTest.php`

**Interfaces:**
- Consumes: `DraftAccess` (injected), `Page::isLive()`, `is_draft`.
- Produces: `/api/pages/{slug}` and `/api/pages/{slug}/entries/{entry}` include `is_draft: bool`. When the returned record (or the entry's collection) is a draft, the response sends `Cache-Control: private, no-store` and `X-Robots-Tag: noindex`.

- [ ] **Step 1: Write the failing tests** (send the token with `withHeader('X-Draft-Token', $token)`):
  - `test_draft_page_404s_without_token`
  - `test_draft_page_served_with_session_token`: 200, `is_draft` true, headers `Cache-Control` contains `no-store` and `X-Robots-Tag: noindex`.
  - `test_live_page_with_session_token_is_cacheable`: 200, `is_draft` false, no `X-Robots-Tag`.
  - `test_link_token_for_other_page_404s` (Review Focus 1)
  - `test_draft_entry_in_draft_collection_served_with_entry_link_token`: 200. With the same token, `GET /api/pages/{collection}` → 200, and a sibling draft entry → 404.
  - `test_session_token_stops_working_after_role_revoked` (Review Focus 2)
  - `test_scheduled_entry_hidden_then_shown_with_token` (Review Focus 3)
  - `test_tampered_token_is_ignored`: a draft → 404 and a live page → 200, never 500 (Review Focus 4).
  - `test_listings_never_include_drafts`: `/api/pages` and `/api/pages/{slug}/entries` with a session token still return live records only.

- [ ] **Step 2: Run them to see them fail:** `docker compose exec -T backend php artisan test --filter=DraftPreviewApiTest` → FAIL.

- [ ] **Step 3: Implement.** In `show` and `collection()`, drop `->live()`, load the record with `firstOrFail()`, then `abort_unless($access->allows($page), 404)`. The entries `index` keeps `->live()` on the entries but uses the token-aware `collection()`. Add the two headers when `$page->is_draft` (for entries: the entry or its collection). Put the header logic in one private helper per controller, or a tiny shared `DraftAccess::respond(JsonResponse|JsonResource, Page ...$pages)` if both controllers need it. Pick whichever is less code.

- [ ] **Step 4: Run the new tests, then the full suite:** `--filter=DraftPreviewApiTest` → PASS; `--filter=CollectionEntryTest` → PASS (existing draft-hiding tests still hold).

- [ ] **Step 5: Stop for the user to commit.** Suggested message: `feat: serve drafts to valid draft tokens`

---

### Task 3: Session cookie from the CMS

**Files:**
- Create: `backend/app/Http/Middleware/IssueDraftCookie.php`
- Create: `backend/app/Listeners/ForgetDraftCookie.php` (listens to `Illuminate\Auth\Events\Logout`)
- Modify: `backend/app/Providers/Filament/AdminPanelProvider.php` (`->authMiddleware([Authenticate::class, IssueDraftCookie::class])`)
- Modify: `backend/bootstrap/app.php` (`$middleware->encryptCookies(except: ['hzk_draft'])`, because the value is already encrypted and the frontend must forward it untouched)
- Test: `backend/tests/Feature/DraftCookieTest.php`

**Interfaces:**
- Consumes: `DraftAccess::issueForUser`, `config('drafts.*')`.
- Produces: the `hzk_draft` cookie on panel responses, with the attributes from Global Constraints.

- [ ] **Step 1: Write the failing tests:**
  - `test_panel_request_sets_draft_cookie_for_page_viewers`: `actingAs($editor)->get('/')` → response has cookie `hzk_draft` with domain `.hzk.test`, HttpOnly, and `DraftAccess::fromToken(value)->allows($draft)` true.
  - `test_no_cookie_for_users_without_page_access`: a user without `ViewAny:Page` → the cookie is absent, or expired if one was sent.
  - `test_logout_forgets_draft_cookie`: `post(filament()->getLogoutUrl())` → `hzk_draft` set with an expiry in the past and the same domain.
  - `test_cookie_not_secure_over_http_and_secure_over_https`: toggle `config(['drafts.site_url' => ...])`.

- [ ] **Step 2: Run them to see them fail:** `docker compose exec -T backend php artisan test --filter=DraftCookieTest` → FAIL.

- [ ] **Step 3: Implement** the middleware (after `$next`, queue or attach the cookie when the user can `viewAny` Page, otherwise forget it) and the logout listener (`Cookie::queue(Cookie::forget('hzk_draft', '/', config('drafts.cookie_domain')))`). The panel already runs `AddQueuedCookiesToResponse`.

- [ ] **Step 4: Run the tests:** same command → PASS; then `--filter=Auth` → PASS (login and logout are unaffected).

- [ ] **Step 5: Stop for the user to commit.** Suggested message: `feat: draft cookie for signed-in admins`

---

### Task 4: Frontend forwards the token and marks drafts

**Files:**
- Modify: `frontend/src/env.d.ts` (`App.Locals.draftToken?: string`)
- Modify: `frontend/src/middleware.ts`
- Modify: `frontend/src/lib/api.ts`
- Modify: `frontend/src/pages/[slug].astro`, `frontend/src/pages/[slug]/[entry].astro`
- Create: `frontend/src/components/UI/DraftNotice.astro`
- Modify: `frontend/src/layouts/BasicPageLayout.astro`, `frontend/src/layouts/FeaturePageLayout.astro` (an optional `draft?: boolean` prop that renders `DraftNotice` above the content)

**Interfaces:**
- Consumes: the `hzk_draft` cookie, the `?preview=` query, and the API's `is_draft` field and headers.
- Produces:
  - `context.locals.draftToken`: the `preview` query value if present, else the `hzk_draft` cookie value.
  - `apiGet<T>(path: string, locals?: App.Locals)`: sends `X-Draft-Token` when `locals?.draftToken` is set. `getPage(slug, locals?)`, `getEntries(slug, page, locals?)` and `getEntry(collection, entry, locals?)` take `locals` and pass it through. `getPages()` stays tokenless (listings are live-only).
  - `Page.is_draft?: boolean` and `Entry.is_draft?: boolean` in the TS interfaces.

- [ ] **Step 1: Implement the middleware:** set `locals.draftToken` before the redirect lookup; after `next()`, if the token was set, add `Cache-Control: private, no-store` to the response. Add `X-Robots-Tag: noindex` only when the page set `locals.isDraft` (pages set it from `page.is_draft` / `entry.is_draft`), so live pages are not marked noindex for admins.

- [ ] **Step 2: Implement the api.ts changes and pass `Astro.locals` in both route files.** Pass `draft={page?.is_draft}` / `draft={entry?.is_draft}` to the layout.

- [ ] **Step 3: Implement `DraftNotice.astro`.** Copy: **"Draft preview"**, then "This page isn't published yet. Only people with this link or a CMS sign-in can see it." Show the scheduled date too when `published_at` is in the future: "Scheduled for {formatDate}". Style it as a full-width amber bar using existing theme tokens. Not dismissible.

- [ ] **Step 4: Type check:** `docker compose exec -T frontend npx astro check` → 0 errors.

- [ ] **Step 5: Manual check** (`docker compose up`, site at `http://hzk.test`, CMS at `http://admin.hzk.test`):
  - Signed out, draft page URL → 404.
  - Sign in to the CMS, reload the same URL → the page renders with the "Draft preview" bar; DevTools shows `Cache-Control: private, no-store` and `X-Robots-Tag: noindex`.
  - A live page while signed in → no bar, no `noindex`.
  - Log out of the CMS, reload → 404.
  - A `?preview=<link token>` URL in a private window → renders with the bar; changing the slug to another draft → 404.

- [ ] **Step 6: Stop for the user to commit.** Suggested message: `feat: show drafts on the site for admins and preview links`

---

### Task 5: Three-dot row actions, preview and share link in the CMS

**Files:**
- Create: `backend/app/Filament/Resources/PageResource/Actions/PageRowActions.php`
- Create: `backend/app/Support/PublicSite.php`
- Modify: `backend/app/Filament/Resources/PageResource.php` (`recordActions`)
- Modify: `backend/app/Filament/Resources/PageResource/RelationManagers/EntriesRelationManager.php` (`recordActions`, for consistency with the Pages list)
- Modify: `backend/app/Filament/Resources/PageResource/Pages/EditPage.php`, `backend/app/Filament/Resources/Entries/Pages/EditEntry.php` (header action `viewOnSite`)
- Test: `backend/tests/Feature/PageRowActionsTest.php`

**Interfaces:**
- Consumes: `DraftAccess::issueForPage`, `Page::isLive()`, `Page::path()`, `config('drafts.site_url')`.
- Produces:
  - `PublicSite::url(string $path, ?string $previewToken = null): string`: `rtrim(site_url, '/') . $path`, plus `?preview=` + the url-encoded token when one is given.
  - `PageRowActions::make(): ActionGroup` (Filament `Filament\Actions\ActionGroup`, default ellipsis icon), in this order:
    1. `viewOnSite`: label "View on site" when live, "Preview" when draft; icon `heroicon-o-arrow-top-right-on-square`; opens `PublicSite::url($record->homepage ? '/' : $record->path())` in a new tab; hidden for a draft homepage.
    2. `sharePreview`: label "Share preview link"; icon `heroicon-o-link`; visible only for drafts that are not the homepage. A modal with a read-only `TextInput` `->copyable()` holding `PublicSite::url($record->path(), DraftAccess::issueForPage($record))`, helper text "Anyone with this link can see the draft for 7 days.", and no submit button.
    3. `EditAction::make()`
    4. `DeleteAction::make()`, keeping the existing `disabled` + tooltip for collections with posts.
  - `EditPage` / `EditEntry` header: `viewOnSite` (the same action definition, exposed as `PageRowActions::viewOnSite(): Action`) placed before publish/unpublish. Its tooltip "Shows the last saved version" makes clear that unsaved edits are not included.

- [ ] **Step 1: Write the failing tests** (Livewire + `TestAction::make(...)->table($record)` from Filament 4):
  - `test_pages_list_groups_row_actions`: on `ListPages`, the `viewOnSite`, `edit` and `delete` table actions exist and are visible for a live page; `sharePreview` is hidden for it.
  - `test_draft_page_shows_preview_and_share_actions`: for a draft, `viewOnSite` is labelled "Preview" and has URL `http://hzk.test/<slug>`; `sharePreview` is visible.
  - `test_share_link_token_grants_only_that_page`: mount `sharePreview`, read the URL from the form state, and parse `preview` → `DraftAccess::fromToken()->allows($record)` true and `allows($otherDraft)` false.
  - `test_view_on_site_hidden_for_draft_homepage`
  - `test_delete_still_disabled_for_collection_with_posts`
  - `test_posts_list_uses_the_same_group`: on `EntriesRelationManager` for a collection, the entry's `viewOnSite` URL is `http://hzk.test/<collection>/<entry>`.

- [ ] **Step 2: Run them to see them fail:** `docker compose exec -T backend php artisan test --filter=PageRowActionsTest` → FAIL.

- [ ] **Step 3: Implement** `PublicSite`, `PageRowActions`, and wire them into both tables and both edit pages.

- [ ] **Step 4: Run the tests, then the full suite:** `--filter=PageRowActionsTest` → PASS; `docker compose exec -T backend php artisan test` → all green.

- [ ] **Step 5: Manual check:** the Pages list shows one ⋮ per row containing View on site/Preview, Share preview link (drafts only), Edit and Delete. Clicking a row still opens the record. The copy button copies the link, and the link works in a private window.

- [ ] **Step 6: Stop for the user to commit.** Suggested message: `feat: three-dot row actions with draft preview and share link`
