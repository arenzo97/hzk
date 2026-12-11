# HZK-61 Facebook integration: implementation plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A super admin connects the organisation's Meta Business portfolio once. Editors then pick a connected Facebook Page on any top-level website page, and its latest posts show below the content, fetched live from the Graph API and cached.

**Architecture:** The connection is a `facebook` row in the existing `integrations` table, holding the app credentials and a business system-user token. Each Facebook Page is a `facebook_pages` row with its own encrypted Page token. Website pages point at one through `pages.facebook_page_id`. Connecting is a hand-rolled OAuth flow (Facebook Login for Business) on fixed panel routes. Posts are fetched on demand by `FacebookPosts`: a 10-minute cache plus a last-good copy, with failures cached too. The posts are exposed at `GET /api/pages/{slug}/facebook-posts` and rendered by an Astro section.

**Tech Stack:** Laravel 12, Filament 4, PHP 8.4, Pest 3 (`Http::fake`), Astro SSR + Tailwind 4.

**Spec:** `docs/plans/2026-12-11-facebook-integration-design.md`

## Global Constraints

- Run backend tests from the repo root: `docker compose exec -T backend php artisan test --filter=<Name>`. Ignore host PHP.
- Pest style, as in `tests/Feature/PageEmbedTest.php`: a file-level namespace per test file, `it(...)` blocks and `Filament::setCurrentPanel('admin')`.
- Write the failing test first in every task (TDD).
- Graph base URL `https://graph.facebook.com/{graph_version}` and dialog URL `https://www.facebook.com/{graph_version}/dialog/oauth`. `graph_version` comes from `config('facebook.graph_version')`; use the version Task 0 confirms (default `v24.0` until then).
- `config/facebook.php`: `graph_version`, `posts_limit` = 6, `cache_minutes` = 10, `timeout_seconds` = 5.
- Integration key `'facebook'`. Settings keys `app_id`, `config_id`, `connected_at`, `connected_by`. Credentials keys `app_secret`, `business_token`.
- `last_error` is truncated to 500 characters.
- Access tokens never appear in API JSON, Filament HTML or logs.
- Docs say "Project Hezekiah" only: no organisation names or real domains.
- No commits by the agent. Each task ends by stopping for the user to commit with their own message.

## Review Focus

1. **Unreadable credentials or tokens (APP_KEY rotated):** the admin page, the index card, the public API and the page form must not 500. Treat the integration as not connected and the Page as unavailable. Tests in Task 1 (`FacebookIntegration`, `FacebookPage::safeToken`) and Task 5 (posts → `[]`).
2. **Facebook unreachable or slow:** the website page still renders. At most one 5 s timeout per Page per 10 minutes, and last-good posts are served. Test in Task 5 (`Http::fake` throwing `ConnectionException`, second call makes no request).
3. **Reconnect or refresh after a Page was removed from the business portfolio:** its row loses its token and its feed disappears, but website pages keep `facebook_page_id`. If the Page comes back, the feed returns with no editor action. Test in Task 2.
4. **Post text with HTML or script, e.g. `<script>alert(1)</script>`:** shown as text on the site. Tested in Task 6 (API passes it raw) and handled in Task 8 (Astro text interpolation, never `set:html`).
5. **The callback replayed, forged or reached after the user cancelled:** no token is stored, the user is sent back to the Facebook page with a danger notification, and the state is single use. Test in Task 3.

---

### Task 0: Prove the token path (manual, done by the user, ~30 min)

No code. This settles the exact permissions and Graph version before anything else is built.

- [ ] **Step 1:** In Meta for Developers, create a **Business** app owned by the business portfolio. Add **Facebook Login for Business**. Create a configuration with:
  - token type: System-user access token
  - expiry: Never
  - assets: Pages
  - permissions: `pages_show_list`, `pages_read_engagement`
- [ ] **Step 2:** Add `https://localhost/` as a valid OAuth redirect URI. Open the following in a browser and log in as a business admin. Copy `code` from the URL you land on:
  `https://www.facebook.com/v24.0/dialog/oauth?client_id=<APP_ID>&redirect_uri=https://localhost/&config_id=<CONFIG_ID>&response_type=code&override_default_response_type=true&state=x`
- [ ] **Step 3:** Exchange the code for a token, then try to read posts:

```
curl "https://graph.facebook.com/v24.0/oauth/access_token?client_id=<APP_ID>&client_secret=<APP_SECRET>&redirect_uri=https://localhost/&code=<CODE>"
curl "https://graph.facebook.com/v24.0/me/accounts?fields=id,name,link,access_token&access_token=<BUSINESS_TOKEN>"
curl "https://graph.facebook.com/v24.0/<PAGE_ID>/posts?fields=id,message,created_time,permalink_url,full_picture&limit=10&access_token=<PAGE_TOKEN>"
```

- [ ] **Step 4:** Record the following in design §6:
  - the Graph version used
  - the final permission list
  - whether `/me/accounts` lists all three Pages
  - whether `/posts` returns data

  **If `/posts` fails with error #10**, add `pages_read_user_content` to the configuration and retry. If it still fails, switch the configuration's token type to **User access token** (the fallback in design §4). Only the setup instructions in Task 4 change.

---

### Task 1: Data model, config and integration definition

**Files:**
- Create: `backend/database/migrations/2026_12_11_130000_create_facebook_pages_table.php` (also adds `pages.facebook_page_id`, FK `nullOnDelete`)
- Create: `backend/app/Models/FacebookPage.php`
- Create: `backend/database/factories/FacebookPageFactory.php`
- Create: `backend/config/facebook.php`
- Create: `backend/app/Integrations/Facebook/FacebookIntegration.php`
- Modify: `backend/app/Models/Page.php` (fillable `facebook_page_id`, relation)
- Test: `backend/tests/Feature/Integrations/Facebook/FacebookModelTest.php`

**Interfaces:**
- Produces:
  - `FacebookPage` model. Columns as in design §5.1. Casts `access_token` → `encrypted`, `last_fetched_at` → `datetime`. `$hidden = ['access_token']`.
    - `safeToken(): ?string`: null when empty or undecryptable
    - `isAvailable(): bool`
    - `displayLabel(): string`: label, else name
    - `scopeAvailable(Builder)`: `whereNotNull('access_token')`
    - `pages(): HasMany<Page>`
    - `recordError(string $message): void` (truncates to 500 chars)
    - `recordSuccess(): void` (sets `last_fetched_at = now()`, `last_error = null`)
  - `Page::facebookPage(): BelongsTo<FacebookPage>`
  - `final class FacebookIntegration`:
    - `const KEY = 'facebook'`
    - `label(): 'Facebook'`
    - `description(): 'Show posts from your Facebook Pages on the website.'`
    - `logo(): '/images/integrations/facebook.svg'`
    - `icon(): 'heroicon-o-newspaper'`
    - `stored(): Integration`: `Integration::for(self::KEY)`
    - `appIsSetUp(Integration $i): bool`: `app_id`, `config_id` and `app_secret` all filled; uses `safeCredentials()`
    - `isConnected(Integration $i): bool`: app set up and `business_token` filled
    - `status(Integration $i): IntegrationStatus`: NotSetUp unless connected; otherwise On or Off by `enabled`
    - `isOn(): bool`: status of `stored()` is On

- [ ] **Step 1: Write the failing tests**
  - `it('encrypts page tokens and hides them from arrays')`: the raw DB value ≠ the token, and `toArray()` has no `access_token`.
  - `it('treats an undecryptable token as unavailable')`: write garbage to the raw column, then `safeToken()` is null and `isAvailable()` is false.
  - `it('falls back to the facebook name for the label')`
  - `it('truncates recorded errors to 500 characters')`
  - `it('nulls a website page link when its facebook page is deleted')`
  - `it('reports not set up, off and on')`:
    - no row → NotSetUp
    - app credentials but no `business_token` → NotSetUp
    - connected with `enabled=false` → Off
    - connected with `enabled=true` → On
  - `it('treats unreadable credentials as not connected')`: garbage in `integrations.credentials` → NotSetUp, no exception.
- [ ] **Step 2: Run** `docker compose exec -T backend php artisan test --filter=FacebookModelTest`. Expected: FAIL (classes missing).
- [ ] **Step 3: Implement** the migration, model, factory (with an `unavailable()` state), config, `Page` changes and `FacebookIntegration`.
- [ ] **Step 4: Run** the same filter. Expected: PASS. Then run the full suite: `docker compose exec -T backend php artisan test`. Expected: PASS.
- [ ] **Step 5: Stop for the user to commit.**

---

### Task 2: Graph client and connection (sync, refresh, disconnect)

**Files:**
- Create: `backend/app/Integrations/Facebook/FacebookGraph.php`
- Create: `backend/app/Integrations/Facebook/FacebookGraphException.php`
- Create: `backend/app/Integrations/Facebook/FacebookConnection.php`
- Test: `backend/tests/Feature/Integrations/Facebook/FacebookConnectionTest.php`

**Interfaces:**
- Consumes: `FacebookPage`, `FacebookIntegration` (Task 1).
- Produces:
  - `FacebookGraph`. All calls use `Http::timeout(config('facebook.timeout_seconds'))`. Any non-2xx response or `ConnectionException` throws `FacebookGraphException`, whose message is Graph's `error.message` or "Facebook could not be reached."
    - `dialogUrl(string $appId, string $configId, string $redirectUri, string $state): string`: query `client_id, redirect_uri, config_id, state, response_type=code, override_default_response_type=true`
    - `exchangeCode(string $appId, string $appSecret, string $redirectUri, string $code): string`: returns `access_token`
    - `pages(string $token): array<int, array{graph_id: string, name: string, link: ?string, access_token: string}>`: calls `me/accounts` with `fields=id,name,link,access_token&limit=100` and follows `paging.next`
    - `posts(string $graphId, string $pageToken, int $limit): array<int, array<string, mixed>>`: returns raw `data`, using the `fields` from design §5.3
  - `FacebookConnection`:
    - `connect(string $code, User $by): int`: exchanges the code, stores `business_token`, `connected_at` (ISO) and `connected_by`, syncs, and returns the number of available Pages
    - `refreshPages(): int`: syncs with the stored token. Throws `FacebookGraphException` when not connected
    - `disconnect(): void`: removes `business_token` and nulls every `facebook_pages.access_token`. Rows and `pages.facebook_page_id` stay. `enabled` is set to false

- [ ] **Step 1: Write the failing tests** (`Http::fake` keyed by URL pattern):
  - `it('builds the login for business dialog url')`: asserts the host, path `/v24.0/dialog/oauth` (from config) and each query value.
  - `it('stores the business token and creates a row per page')`:
    - two Pages returned
    - token stored encrypted in `credentials.business_token`
    - two rows with name, link and token
    - returns 2
  - `it('follows paging when listing pages')`
  - `it('updates existing rows by graph id instead of duplicating')`
  - `it('removes the token from pages the business no longer grants and restores it when they return')`: a website page linked to the dropped row keeps `facebook_page_id` throughout.
  - `it('throws with facebook\'s message when the code exchange fails')`: 400 with `{"error":{"message":"Invalid verification code"}}` → `FacebookGraphException` "Invalid verification code", and nothing stored.
  - `it('disconnects without losing website page links')`
  - `it('refuses to refresh when not connected')`
- [ ] **Step 2: Run** `--filter=FacebookConnectionTest`. Expected: FAIL.
- [ ] **Step 3: Implement** `FacebookGraph`, `FacebookGraphException` and `FacebookConnection`. Save the integration row with `Integration::for()` + `fill()` + `save()`, merging into the existing `settings` and `credentials`.
- [ ] **Step 4: Run** the filter. Expected: PASS.
- [ ] **Step 5: Stop for the user to commit.**

---

### Task 3: Connect routes (OAuth redirect and callback)

**Files:**
- Create: `backend/app/Http/Controllers/Integrations/FacebookConnectController.php`
- Modify: `backend/app/Providers/Filament/AdminPanelProvider.php` (inside `authenticatedRoutes`)
- Test: `backend/tests/Feature/Integrations/Facebook/FacebookConnectTest.php`

**Interfaces:**
- Consumes: `FacebookGraph::dialogUrl`, `FacebookConnection::connect`, `FacebookIntegration::appIsSetUp` (Tasks 1 and 2). The redirect target is `FacebookSettings::getUrl()` (Task 4). Until that exists, the controller redirects to `url('/integrations/facebook/settings')`; Task 4 switches it to `getUrl()`.
- Produces:
  - Routes `GET integrations/facebook/connect` → `redirect`, named `integrations.facebook.connect` (full name `filament.admin.integrations.facebook.connect`).
  - `GET integrations/facebook/connect/callback` → `callback`, named `integrations.facebook.callback`.
  - These are fixed paths with no `{provider}` parameter, so `ApplyIntegrationConfig` leaves them alone.
  - Session key `facebook_oauth_state`.

- [ ] **Step 1: Write the failing tests**
  - `it('only lets super admins connect')`: an editor gets 403 on both routes.
  - `it('404s connect until the meta app is saved')`
  - `it('redirects to the facebook dialog with a fresh state')`: the session has the state, and `Location` contains it.
  - `it('connects and returns to the settings page with a success notification')`: Graph is faked, and the notification body is "Connected 3 Facebook Pages."
  - `it('rejects a missing or mismatched state and stores nothing')`
  - `it('makes the state single use')`: a second callback with the same state is rejected.
  - `it('shows a danger notification when the user cancels')`: `?error=access_denied`
  - `it('shows facebook\'s message when the exchange fails')`
- [ ] **Step 2: Run** `--filter=FacebookConnectTest`. Expected: FAIL.
- [ ] **Step 3: Implement** the controller:
  - `redirect(): RedirectResponse`
  - `callback(): RedirectResponse`
  - `abort_unless(UserPolicy::isSuperAdmin(...), 403)`
  - `pull` the state from the session and compare with `hash_equals`
  - the redirect URI is `route('filament.admin.integrations.facebook.callback')`
- [ ] **Step 4: Run** the filter and the existing `--filter=Integrations` tests. Expected: PASS.
- [ ] **Step 5: Stop for the user to commit.**

---

### Task 4: Admin page and integrations card

**Files:**
- Create: `backend/app/Filament/Pages/FacebookSettings.php`
- Create: `backend/public/images/integrations/facebook.svg` (the official "f" mark, simple SVG)
- Modify: `backend/app/Filament/Pages/Integrations.php` (`getCards()` appends the Facebook card)
- Modify: `backend/app/Http/Controllers/Integrations/FacebookConnectController.php` (redirect to `FacebookSettings::getUrl()`)
- Test: `backend/tests/Feature/Integrations/Facebook/FacebookSettingsPageTest.php`

**Interfaces:**
- Consumes: `FacebookIntegration`, `FacebookConnection`, `FacebookPage` (Tasks 1 and 2). Connect route names (Task 3).
- Produces: `FacebookSettings` (Filament `Page`):
  - `$slug = 'integrations/facebook/settings'`, `$shouldRegisterNavigation = false`, title "Facebook", super admin only (same `canAccess` as `IntegrationView`)
  - Sections and actions as in design §5.2
  - Instructions: design §5.6 as Markdown with the callback URL filled in, rendered with HTML escaped like `IntegrationView::withInstructions`
  - Card: `['label' => 'Posts', 'on' => isOn()]` for capabilities; `url` → `FacebookSettings::getUrl()`

- [ ] **Step 1: Write the failing tests**
  - `it('adds a facebook card that links to its settings page')`: the card is present with status `NotSetUp`, and the Microsoft card is unchanged.
  - `it('is only reachable by super admins')`
  - `it('saves the meta app and keeps the secret when left blank')`
  - `it('requires app id, secret and configuration id')`
  - `it('shows the redirect uri to copy')`: the page contains `route('filament.admin.integrations.facebook.callback')`.
  - `it('hides connect until the app is saved and shows reconnect once connected')`
  - `it('refreshes pages and reports the count')`: Graph is faked.
  - `it('disconnects')`: tokens gone, rows kept.
  - `it('turns feeds on and off')`: Turn on is hidden when not connected.
  - `it('edits a page label')`
  - `it('never renders tokens')`: the page HTML doesn't contain the business or Page token strings.
  - `it('shows the last error for a page')`
  - `it('still loads with unreadable credentials')`
- [ ] **Step 2: Run** `--filter=FacebookSettingsPageTest`. Expected: FAIL.
- [ ] **Step 3: Implement** `FacebookSettings` and the card. Follow `IntegrationView`'s structure: infolist sections, `editAction` modals and `Notification`s. A `FacebookGraphException` from Refresh shows its message as a danger notification.
- [ ] **Step 4: Run** the filter, then the whole suite. Expected: PASS.
- [ ] **Step 5: Stop for the user to commit.**

---

### Task 5: Posts service with cache and last-good fallback

**Files:**
- Create: `backend/app/Integrations/Facebook/FacebookPosts.php`
- Test: `backend/tests/Feature/Integrations/Facebook/FacebookPostsTest.php`

**Interfaces:**
- Consumes: `FacebookGraph::posts`, `FacebookPage::{safeToken, recordError, recordSuccess}`, `FacebookIntegration::isOn` (Tasks 1 and 2).
- Produces: `FacebookPosts::for(FacebookPage $page): array<int, array{id: string, message: ?string, created_at: string, url: string, image: ?string}>`
  - Cache keys: `facebook:posts:{id}` (TTL `cache_minutes`) and `facebook:posts:{id}:last-good` (forever).
  - Mapping:
    - `message` ← `message`
    - `created_at` ← `created_time` as ISO 8601
    - `url` ← `permalink_url`
    - `image` ← `full_picture`
  - Drop posts with neither message nor image. Keep the first `posts_limit`.

- [ ] **Step 1: Write the failing tests**
  - `it('returns normalised posts newest first, at most six')`: fake 10 posts, including one with no message and no image → 6 returned with the exact keys above.
  - `it('caches for ten minutes')`: the second call makes no HTTP request; after `travel(11)->minutes()` it fetches again.
  - `it('serves the last good posts when facebook fails')`: success, then travel 11 minutes, then 500 → the same posts, and `last_error` set.
  - `it('caches failures so a dead facebook is asked once per ten minutes')`: `ConnectionException` → `[]`, and the second call makes no request (`Http::assertSentCount(1)`).
  - `it('records success')`: `last_fetched_at` set, `last_error` null.
  - `it('returns nothing when feeds are off, the page has no token, or the token is unreadable')`: no HTTP requests.
- [ ] **Step 2: Run** `--filter=FacebookPostsTest`. Expected: FAIL.
- [ ] **Step 3: Implement.** Catch `FacebookGraphException` only. Never log the token.
- [ ] **Step 4: Run** the filter. Expected: PASS.
- [ ] **Step 5: Stop for the user to commit.**

---

### Task 6: Public API

**Files:**
- Create: `backend/app/Http/Controllers/Api/Pages/FacebookPostController.php`
- Modify: `backend/app/Http/Controllers/Api/PageController.php` (eager load and expose `facebook_page`)
- Modify: `backend/app/Models/Page.php` (append a `facebook_page` attribute or hide the relation; see Step 3)
- Modify: `backend/routes/api.php`
- Test: `backend/tests/Feature/PageFacebookPostsTest.php`

**Interfaces:**
- Consumes: `FacebookPosts::for`, `FacebookPage::{displayLabel, isAvailable}`, `FacebookIntegration::isOn`.
- Produces:
  - Page JSON key `facebook_page: {id: int, label: string, link: ?string} | null`. It is null when feeds are off or the Page is unavailable. The raw `facebookPage` relation is never serialised.
  - `GET /api/pages/{slug}/facebook-posts` → `{page: {label, link}, posts: [...]}`. It is 404 when the website page isn't live and top-level or has no Facebook Page. When off or unavailable it returns 200 with `posts: []`.

- [ ] **Step 1: Write the failing tests**
  - `it('exposes the chosen facebook page on the page json')`: for both `/api/pages/{slug}` and `/api/pages`, the keys are exactly `id, label, link`.
  - `it('exposes null when feeds are off or the page is unavailable')`
  - `it('never includes tokens in page json')`: assert the JSON string doesn't contain the token.
  - `it('returns posts for a page')`: Graph is faked.
  - `it('passes post text through unchanged for the frontend to escape')`: message `<script>alert(1)</script>` is returned as-is.
  - `it('404s posts for unpublished pages and pages without a feed')`
- [ ] **Step 2: Run** `--filter=PageFacebookPostsTest`. Expected: FAIL.
- [ ] **Step 3: Implement.** Add a `facebook_page` accessor on `Page`, appended and built from the eager-loaded relation. Put `facebookPage` in `$hidden`, and eager load `facebookPage` in both `PageController` queries.
- [ ] **Step 4: Run** the filter plus `--filter=PageEmbedTest` and `--filter=PageNavShowTest`. Expected: PASS.
- [ ] **Step 5: Stop for the user to commit.**

---

### Task 7: Page form select

**Files:**
- Modify: `backend/app/Filament/Resources/PageResource.php` (a new section after "Embed")
- Test: `backend/tests/Feature/PageFacebookFormTest.php`

**Interfaces:**
- Consumes: `FacebookPage::scopeAvailable`, `displayLabel`, `FacebookIntegration::isOn`.
- Produces:
  - Section "Facebook posts", collapsible, with description "Show the latest posts from one of your Facebook Pages below the page content."
  - `Select::make('facebook_page_id')`, label "Facebook Page", placeholder "No Facebook posts", helper "Shows the latest posts from this Facebook Page below the page content."
  - Options: available Pages, `id => displayLabel()`, plus the currently linked one even if unavailable, suffixed " (not connected)".
  - Section visible when `isOn()` or the record already has `facebook_page_id`.

- [ ] **Step 1: Write the failing tests** (an editor with `ViewAny:Page`, `View:Page`, `Update:Page`)
  - `it('lets an editor pick a facebook page')`: `fillForm(['facebook_page_id' => $fb->id])->call('save')` → saved.
  - `it('hides the section while feeds are off')`
  - `it('still shows a linked page so it can be cleared when feeds are off')`
  - `it('lists only available pages, plus the current one marked not connected')`
  - `it('rejects an id that is not an option')`
- [ ] **Step 2: Run** `--filter=PageFacebookFormTest`. Expected: FAIL.
- [ ] **Step 3: Implement** the section.
- [ ] **Step 4: Run** the filter and the full suite. Expected: PASS.
- [ ] **Step 5: Stop for the user to commit.**

---

### Task 8: Frontend section and README

**Files:**
- Create: `frontend/src/components/Sections/FacebookPosts.astro`
- Modify: `frontend/src/lib/api.ts`
- Modify: `frontend/src/pages/[slug].astro`, `frontend/src/pages/index.astro`
- Modify: `README.md` (new "Facebook posts" section next to the Microsoft ones; add Facebook to the Integrations row of the feature table; note bumping `graph_version` in `config/facebook.php`)

**Interfaces:**
- Consumes: the API from Task 6.
- Produces:
  - In `api.ts`:
    - `interface FacebookPageRef { id: number; label: string; link: string | null }`
    - `facebook_page?: FacebookPageRef | null` on `Page`
    - `interface FacebookPost { id: string; message: string | null; created_at: string; url: string; image: string | null }`
    - `getFacebookPosts(slug: string): Promise<{ page: { label: string; link: string | null }; posts: FacebookPost[] } | null>`: null on any non-OK response or error
  - Component props: `{ feed: { page; posts } | null }`. It renders nothing when null or there are no posts.

- [ ] **Step 1: Implement `getFacebookPosts`**, following the error handling of `getEntries` in `api.ts`.
- [ ] **Step 2: Implement `FacebookPosts.astro`** as in design §5.5:
  - Message rendered with `{text}` interpolation (escaped), CSS `white-space: pre-line`, truncated to 280 characters with "…".
  - Date via `Intl.DateTimeFormat('en-GB', { dateStyle: 'long' })`.
  - Images `loading="lazy" alt=""`.
  - External links `target="_blank" rel="noopener"`.
  - Wrapper `mx-auto mt-8 w-full max-w-5xl`; grid `grid gap-6 sm:grid-cols-2 lg:grid-cols-3`; cards use the existing `card` class.
- [ ] **Step 3: Wire it in.**
  - In `[slug].astro`, fetch `page.facebook_page ? getFacebookPosts(slug) : null` in parallel with `getEntries` and render it after `<Embed>`.
  - In `index.astro`, do the same for `homepage`, inside the article after `<Embed>`. Extend the `homepage?.content || homepage?.embed` condition to include `homepage?.facebook_page`.
- [ ] **Step 4: Verify.**
  - `docker compose exec -T frontend npx astro check` (or `npm run build` if `astro check` isn't installed). Expected: no errors.
  - Connect through the admin with the real Meta app from Task 0. Pick a Facebook Page on a website page, load `https://www.hzk.test/<slug>` and confirm:
    - the cards render
    - text containing `<b>` shows literally
    - the page renders normally with the integration turned off
- [ ] **Step 5: Update the README** (generic wording, `admin.<domain>` placeholders, the setup steps from design §5.6).
- [ ] **Step 6: Stop for the user to commit.**
