# HZK-61 Facebook integration — design

**Status:** approved and built (2026-12-11). Task 0 (real Meta app check) still to do — record its results in §6. Build plan: `docs/plans/2026-12-11-facebook-integration-plan.md`.

## 1. Intent

As a social media manager, I want posts from my congregation's Facebook Page to appear on the matching page of the website, so the site stays current without re-typing posts.

- Use the Facebook Graph API, not pasted embed code.
- The organisation has several Facebook Pages (one per congregation, three today), all owned by one Meta Business portfolio (Business Suite). The site must know which Facebook Page goes with which website page.
- Instagram is linked in the same portfolio. It's out of scope now, but the design must not block it.

## 2. Goals, non-goals, anti-goals

**Goals**
- A super admin connects the Meta Business portfolio once ("Connect with Facebook"), and every Facebook Page it grants shows up in a list.
- Each connected Facebook Page has an editable label (e.g. "North congregation").
- An editor can pick one Facebook Page on any top-level website page (homepage included). The latest posts show below the content.
- If Facebook is slow, down or the connection breaks, the website page still loads. It shows the last good posts, or hides the section.
- Adding a fourth Page later is "Refresh pages" in the admin, not code.

**Non-goals**
- Instagram (later; same connection, see §8).
- Posting to Facebook, comments, reactions, events, photos albums.
- Hiding individual posts or editing post text on the site.
- Copying images to our storage (they load from Facebook's CDN).
- Facebook feeds on collection entries.

**Anti-goals** (failure even if it "works")
- A feed that silently dies when the person who connected it leaves or changes their Facebook password.
- Page loads that hang for seconds while Facebook is unreachable.
- Access tokens leaking into the public API, the page HTML or logs.
- Post text rendered as raw HTML.

## 3. Constraints

- Laravel 12, Filament 4, Pest, Astro SSR frontend calling the Laravel API server-side.
- Only a queue worker runs in Docker; there is **no scheduler**. Cache store is `database`.
- Integrations live under Settings → Integrations (super admin only). The index, setup wizard, view page and `IntegrationStatus` are built around `SignInIntegration`. Facebook is not a sign-in integration.
- `ApplyIntegrationConfig` (panel middleware) 404s any route with a `{provider}` parameter that isn't an enabled sign-in. The Facebook routes must use fixed paths.
- `integrations/{integration}` (IntegrationView) would catch `integrations/facebook`. The Facebook admin page must live at a deeper path.
- Docs say "Project Hezekiah" only. No organisation names or real domains.

## 4. Approaches

**How a Facebook Page gets connected**
- **A. "Connect with Facebook" via Facebook Login for Business, system-user token (chosen).** One login by someone who admins the business portfolio. Meta issues a token owned by the business, not the person. From it we read each Page's own token. It survives staff changes and covers all Pages in one go.
- B. Paste a Page ID and token per row. Less code, but someone generates long-lived tokens by hand in Meta's tools. That is fiddly and breaks silently.
- (Fallback inside A) Plain Facebook Login (user token → long-lived Page tokens). This is used only if Task 0 shows a business token can't read posts. Same flow, different configuration. The tokens then depend on the person who connected.

**How posts reach the page**
- **1. Fetch live with a cache (chosen).** The API asks Facebook when a page is rendered and caches for 10 minutes, keeping a last-good copy. No new containers.
- 2. A scheduled sync into a `facebook_posts` table, with images copied locally. It survives outages and allows per-post hiding, but needs a scheduler container, storage and cleanup. Not needed for the goals.

**Where the feed goes on the website**
- **A "Facebook posts" select on the page form, like Embed (chosen, builder's call stated to the user).** Works on any page type.
- A new page type. Rejected: it would stop a basic or feature page from also showing posts.

## 5. Design

### 5.1 Data

- `integrations` row, key `facebook` (existing table, `Integration::for('facebook')`):
  - `enabled`: master switch. Off ⇒ no feed anywhere on the site.
  - `settings`: `app_id`, `config_id` (Login for Business configuration ID), `connected_at`, `connected_by` (user id).
  - `credentials` (encrypted): `app_secret`, `business_token`.
- New table `facebook_pages`:
  - `id`
  - `graph_id` (string, unique): Facebook's Page ID
  - `name`: from Facebook
  - `label` (nullable): our display name
  - `link` (nullable): Facebook URL of the Page
  - `access_token` (encrypted, nullable; null = not available to the connection)
  - `last_fetched_at` (nullable)
  - `last_error` (nullable, ≤500 chars)
  - timestamps
- `pages.facebook_page_id`: nullable FK → `facebook_pages.id`, `nullOnDelete`.
- Rows in `facebook_pages` are never deleted by connect, refresh or disconnect. They lose their token instead, so website pages keep their link across a reconnect.

### 5.2 Admin: Settings → Integrations

- **Index card** "Facebook". It has a logo, the description "Show posts from your Facebook Pages on the website.", a "Posts" capability badge and a status. The status is **Not set up** (no app credentials or no business token), **Off** (connected, switch off) or **On**. The card links to the Facebook page.
- **Facebook page** (`/integrations/facebook/settings`, super admin only). It's a single page with sections, not a wizard, because there are only three fields:
  1. **Meta app**: setup instructions (Markdown, §5.6), the redirect URI to copy, App ID, App secret (blank keeps the stored one) and Login for Business configuration ID. Edit modal.
  2. **Connection**: who connected and when, and the number of Pages. **Connect with Facebook** (or **Reconnect**) appears once the app is saved. **Refresh pages** re-reads the Pages with the stored business token, without logging in again. **Disconnect** clears the business token and every Page token, keeping the rows.
  3. **Pages**: one row per Facebook Page with name, label (editable), Facebook link, availability, the website pages using it, last fetch time and last error.
  - Header actions: **Turn on** / **Turn off**.
- **OAuth flow** (hand-rolled with Laravel's HTTP client; two calls, easy to fake in tests):
  - `GET /integrations/facebook/connect` (super admin): stores a random `state` in the session, then redirects to `https://www.facebook.com/{v}/dialog/oauth?client_id&redirect_uri&config_id&state&response_type=code&override_default_response_type=true`.
  - `GET /integrations/facebook/connect/callback`: checks `state` (single use), handles `error=`, then exchanges `code` at `/{v}/oauth/access_token` for the business token. It stores the token, syncs the Pages, then redirects to the Facebook page with a notification.
  - **Sync pages:** `GET /{v}/me/accounts?fields=id,name,link,access_token&limit=100` (follow `paging.next`). It upserts by `graph_id` (name, link, token). Rows not returned get `access_token = null`.

### 5.3 Fetching posts

- `FacebookPosts::for(FacebookPage $page): array`:
  - Returns `[]` when the integration is off or the page has no token.
  - Otherwise uses cache key `facebook:posts:{id}` (10 min).
  - On a miss, it calls `GET /{v}/{graph_id}/posts?fields=id,message,created_time,permalink_url,full_picture&limit=10` with the Page token (5 s timeout, no retries).
  - It normalises each post to `{id, message, created_at (ISO 8601), url, image}` and drops posts with neither message nor image. It keeps the first 6.
  - **On success:** stores the posts in both the fresh key and `facebook:posts:{id}:last-good` (no expiry), sets `last_fetched_at` and clears `last_error`.
  - **On failure** (timeout, HTTP error, Graph error): records `last_error` and serves last-good (or `[]`). It also puts that into the fresh key for 10 min, so a dead Facebook costs one timeout per 10 min, not one per visitor.
- Tokens and raw Graph errors never leave the backend, apart from the truncated `last_error` in the admin.
- Settings in `config/facebook.php`: `graph_version`, `posts_limit` (6) and `cache_minutes` (10).

### 5.4 Page form and public API

- **Page form:** a collapsible section **"Facebook posts"** with a select `facebook_page_id`. Options are the available Facebook Pages (label, else name), the placeholder is "No Facebook posts", and the helper text is "Shows the latest posts from this Facebook Page below the page content." The section shows when the integration is On, or when the page already has one set (so it can be cleared). No new permission: `Update:Page` is enough, since the content is escaped and comes only from the organisation's own Pages (builder's call).
- `GET /api/pages` and `GET /api/pages/{slug}` include `facebook_page: {id, label, link} | null`. The label falls back to the name. It is `null` when the integration is off or the Page has no token.
- New `GET /api/pages/{slug}/facebook-posts` returns `{ "page": {label, link}, "posts": [...] }`. It is 404 when the website page isn't live or has no Facebook Page, and returns `posts: []` when off or failing.

### 5.5 Frontend

- `api.ts`: `FacebookPageRef`, `FacebookPost` and `getFacebookPosts(slug)` (returns `null` on any error).
- `components/Sections/FacebookPosts.astro`:
  - Renders nothing when there are no posts.
  - Heading "Latest from {label}", with a "Follow on Facebook" link to the Page.
  - Responsive grid (1 / 2 / 3 columns) of cards: image (lazy, empty alt, decorative), date (en-GB, e.g. "3 December 2026") and the message as **escaped text**, line breaks kept and cut at about 280 characters with an ellipsis. Each card ends with a "View on Facebook" link (new tab, `rel="noopener"`).
- Shown after Embed in `[slug].astro` and in `index.astro` (homepage). The posts call runs in parallel with the other fetches on `[slug].astro`; on the homepage it runs after the pages call, because it needs the homepage slug.

```
Latest from North congregation                    Follow on Facebook →
┌──────────────┐ ┌──────────────┐ ┌──────────────┐
│ [image]      │ │ [image]      │ │              │
│ 3 Dec 2026   │ │ 1 Dec 2026   │ │ 28 Nov 2026  │
│ Join us this │ │ Thank you to │ │ Prayer night │
│ Sunday for…  │ │ everyone who…│ │ moved to…    │
│ View on FB → │ │ View on FB → │ │ View on FB → │
└──────────────┘ └──────────────┘ └──────────────┘
```

### 5.6 Meta app setup (in-app instructions and README)

1. In Meta for Developers, create a **Business** app owned by the organisation's business portfolio.
2. Add **Facebook Login for Business**. Create a configuration with:
   - token type: **System-user access token**
   - expiry: **Never**
   - assets: **Pages**
   - permissions: `pages_show_list`, `pages_read_engagement` (plus anything Task 0 finds necessary)
3. Add the redirect URI shown on the Facebook page (`https://admin.<domain>/integrations/facebook/connect/callback`) to **Valid OAuth Redirect URIs**.
4. Copy the App ID, App secret and configuration ID into the Meta app section.
5. The app can stay in **Development** mode. The person who clicks Connect needs a role on the app and admin access to the business portfolio.

### 5.7 Tests (Pest, `Http::fake`)

The tests cover:
- the connect redirect and state check
- the callback (success, `error=`, bad state, token exchange failure)
- page sync (upsert, missing → token null, paging)
- refresh and disconnect, keeping links
- the posts service (normalising, filtering, cache, last-good on failure, failure cached, off/no-token → `[]`, unreadable credentials)
- the API shape (no token in JSON, off → null)
- the page form select visibility
- the integrations card and statuses
- super-admin-only access

## 6. Risks

- **The business token's permissions are unproven.** Developers report error #10 on engagement endpoints with Login for Business tokens. Task 0 (manual) proves the path before any code. If it fails, use the plain-Login fallback (§4); the code changes only in the OAuth configuration and instructions.
- **Graph API version:** pinned in config. Meta retires versions after about 2 years, so the README notes how to bump it.
- **Privacy:** post images load from Facebook's CDN, so visitors' browsers contact Meta. It's acceptable for a public Page's own posts. Proxying images is a possible later change.

## 7. Calls made by the builder (check these)

- Single admin page with sections, not a wizard.
- Hand-rolled OAuth with the HTTP client, not Socialite (no sign-in involved, and it's easier to fake).
- 6 posts, 10-minute cache, 5 s timeout, fixed for now in `config/facebook.php`.
- No new permission for picking a feed (`Update:Page`).
- No per-Facebook-Page on/off switch. A Page is used only where an editor picks it, and the master switch turns all feeds off.
- Disconnect keeps rows and links. Reconnecting restores feeds.

## 8. Later: Instagram

An Instagram professional account linked to a Facebook Page is read with that Page's token (`instagram_business_account` field, `instagram_basic` permission). A later story can add an `instagram_account_id` to `facebook_pages` and a source choice on the page form, without a new connection.

## 9. Left to the builder

Card styling details, exact column layout on the admin Pages list, the Facebook logo asset (SVG in `public/images/integrations/`), and the wording of notifications.
