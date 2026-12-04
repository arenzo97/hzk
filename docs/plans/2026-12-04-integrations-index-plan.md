# Integrations Index, Setup Wizard and View Page Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Serve the admin panel at the root of the admin domain (no `/admin` prefix), serve all uploaded files from the public site at `<domain>/documents/`, then replace the single-form Integrations page with a grid index, a setup wizard for integrations that aren't set up, and a view page with per-section edit modals.

**Architecture:** One status model (`IntegrationStatus`) and one usable check feed the cards, the login button, the runtime config middleware and the profile page. The form fields live in `SignInForm` (connection / who can sign in / new users) and are reused by both the wizard steps and the edit modals. All saving goes through `IntegrationSettingsWriter`, which merges, keeps a blank secret, discards unreadable credentials and enforces the domains rule on the merged result. Three Filament pages: index, view (`{integration}`) and setup (`{integration}/setup`).

**Tech Stack:** Laravel 12, Filament 4 (Pages, Schemas `Wizard`, `Section`, Actions with modal schemas), PHPUnit feature tests on in-memory SQLite.

**Spec:** `docs/plans/2026-12-04-integrations-index-design.md` (read §3 and §5–§11). Background: `docs/plans/2026-12-03-microsoft-sso-design.md` §6 and §11.

## Global Constraints

- All paths below are relative to `backend/` unless they start with `docs/`.
- Run tests with `docker compose exec -T backend php artisan test --filter <Name>`. The full suite is currently 141 passing and must stay green.
- **Never commit.** The user commits.
- All three pages are super admin only (`UserPolicy::isSuperAdmin`). Only the index appears in navigation (group `Settings`, label `Integrations`, icon `heroicon-o-puzzle-piece`).
- The panel is served at the root of `admin.<domain>` (panel path `''`). Sign-in plugin prefix `auth`: sign-in callback `/auth/oauth/callback/microsoft`. Link callback `/integrations/microsoft/link/callback`. Old `/admin` and `/admin/{path}` URLs redirect permanently (301) to `/` and `/{path}`.
- Routes: index `/integrations`, view `/integrations/{integration}`, setup `/integrations/{integration}/setup`. An unknown key returns 404. The existing `/integrations/{provider}/link[/callback]` routes must keep working.
- Status labels (exact): `Not set up`, `Off`, `On`. Expiry badge: `Secret expires soon` (within 30 days of `secret_expires_at`).
- A blank secret on save keeps the stored one. The secret is never rendered back.
- The domains rule (required when auto-register is on and the default role can edit) is enforced on every save path and still at sign-in.
- `super_admin` is never offered or accepted as the default role. Tenants are GUIDs, and the consumer tenant is refused. Domain entries must match `^@?[a-z0-9-]+(\.[a-z0-9-]+)+$` (case-insensitive).
- Uploaded files' public URL: `<scheme>://<APP_DOMAIN>/documents/<stored name>`, where `<stored name>` is the path under the `assets` directory. It is served by nginx only (static, `X-Content-Type-Options: nosniff`, never PHP). The admin favicon under `storage/favicons/` stays on the admin domain.
- Docs stay generic: no organisation name, church or real domain.

## Review Focus

1. **Wizard left halfway:** nothing is saved, and the card still says `Not set up` → Task 4.
2. **Editing one section when another section's stored values make the domains rule fail** (e.g. clearing domains while the default role can edit) → a validation error in the modal, nothing saved → Task 5.
3. **Unreadable credentials** (rotated `APP_KEY`): the card shows `Not set up`, the view page redirects to setup, the profile hides Link, and the login button is hidden → Task 1 and Task 3.
4. **Turning on an integration that isn't set up** is impossible from the view page or the wizard → Task 4 and Task 5.
5. **Route clash:** `/integrations/microsoft/link` still reaches the link controller, not the view page → Task 3.

---

### Task 0: Serve the panel at the root of the admin domain

**Files:**
- Modify: `app/Providers/Filament/AdminPanelProvider.php` (`->path('')`; `FilamentSocialitePlugin::make()->slug('auth')`)
- Modify: `routes/web.php`: remove `Route::redirect('/', '/admin')`; add `Route::permanentRedirect('/admin', '/')` and `Route::get('/admin/{path}', ...)` → 301 to `/{path}` (keep the query string), `where('path', '.*')`
- Modify: every hard-coded `/admin` in `app/` and `tests/` (e.g. `tests/Feature/ExampleTest.php`, `MicrosoftSignInTest.php` `assertRedirect('/admin')`, `ProfileLinkingTest.php` `get('/admin')`, tests that build URLs by hand). Prefer `Filament::getUrl()` / `Page::getUrl()` over literals.
- Modify: `README.md` (redirect URIs), `docs/plans/2026-12-03-microsoft-sso-design.md` §6 (redirect URIs, with a one-line "changed 2026-12-04" note)
- Leave `Redirect::RESERVED_PREFIXES` as it is (it protects public-site short links, not the admin domain).
- Test: `tests/Feature/AdminRootTest.php`

**Interfaces:**
- Produces: panel URLs without `/admin`. Route names stay the same (`filament.admin.*`, `socialite.filament.admin.oauth.callback`, `filament.admin.integrations.link[.callback]`), so code using `route()` needs no change. The new path for `socialite.filament.admin.oauth.callback` is `/auth/oauth/callback/{provider}`.

- [ ] **Step 1: Write failing tests**
  - `test_dashboard_is_served_at_root`: logged-in super admin `get('/')` OK; guest `get('/')` redirects to `/login`
  - `test_old_admin_urls_redirect_permanently`: `/admin` → 301 to `/`; `/admin/site-settings?x=1` → 301 to `/site-settings?x=1`
  - `test_sign_in_callback_route_path`: `route('socialite.filament.admin.oauth.callback', ['provider' => 'microsoft'], false) === '/auth/oauth/callback/microsoft'`; and the global `/oauth/callback/{provider}` route still exists under name `oauth.callback`, distinct from it
  - `test_link_callback_route_path` → `/integrations/microsoft/link/callback`
  - `test_api_routes_unaffected`: `getJson('/api/settings')` OK
- [ ] **Step 2:** Run them. Expect FAIL.
- [ ] **Step 3:** Implement and update the literals.
- [ ] **Step 4:** Run the task tests plus the full suite. Expect PASS (all 141 existing tests, updated where they used `/admin` literals).

---

### Task 0b: Serve uploaded files from the public site at `/documents/`

**Files:**
- Modify: `config/assets.php`: add `'public_url' => env('ASSETS_PUBLIC_URL', rtrim(env('APP_URL', 'http://localhost'), '/').'/storage/assets')` (the fallback keeps tests and bare installs working)
- Modify: `app/Models/Asset.php` `url()` accessor: when the asset's disk is the configured `assets.disk` and the `public` disk, return `config('assets.public_url').'/'.` + the path relative to `config('assets.directory')`. Otherwise keep `Storage::url()`.
- Modify: `app/Models/Redirect.php`: add `'/documents'` to `RESERVED_PREFIXES`
- Modify: `docker-compose.yml` backend env: `ASSETS_PUBLIC_URL: http://${APP_DOMAIN:-hzk.test}/documents`. `docker-compose.prod.yml` backend env: `ASSETS_PUBLIC_URL: https://${APP_DOMAIN:?set APP_DOMAIN}/documents`
- Modify: `docker/nginx/templates/default.conf.template` and `docker/nginx/templates-prod/default.conf.template`. In the **public** server block(s) (the `${APP_DOMAIN} *.${APP_DOMAIN}` ones, HTTPS block in prod), before `location /`:
  ```
  location ^~ /documents/ {
      alias /var/www/html/storage/app/public/assets/;
      add_header X-Content-Type-Options nosniff always;
      try_files $uri =404;
  }
  ```
  In prod, keep the same security headers the block already adds (HSTS). Leave the admin block's `/storage/` location in place, because the admin favicon and existing links still use it.
- Modify: `README.md` (files are now served at `<domain>/documents/`)
- Test: `tests/Feature/AssetTest.php` (extend), `tests/Feature/RedirectTest.php` (extend)

**Interfaces:**
- Produces: `Asset::url` → `<ASSETS_PUBLIC_URL>/<file under assets/>`. The API (`/api/pages`, `/api/settings`) returns these URLs unchanged in shape. The frontend needs no change.

- [ ] **Step 1: Write failing tests**
  - `test_asset_url_uses_public_documents_url`: with `config(['assets.public_url' => 'https://example.test/documents'])`, an asset at `assets/abc.pdf` → `url === 'https://example.test/documents/abc.pdf'`
  - `test_settings_api_returns_documents_urls_for_logo_banner_favicon`
  - `test_documents_prefix_is_reserved_for_redirects`: creating a redirect with source `/documents/x` fails validation the same way `/api/x` does
- [ ] **Step 2:** Run them. Expect FAIL.
- [ ] **Step 3:** Implement the code and config changes.
- [ ] **Step 4:** Run the task tests plus the full suite. Expect PASS.
- [ ] **Step 5: Verify nginx.**
  - Run `docker compose up -d --force-recreate web`, upload or pick an existing file under `backend/storage/app/public/assets/`, then `curl -sI -H 'Host: hzk.test' http://localhost/documents/<file>`. Expect `200` and `X-Content-Type-Options: nosniff`.
  - Run `curl -sI -H 'Host: hzk.test' http://localhost/documents/../.env`. Expect a non-200.
  - Run `curl -sI -H 'Host: hzk.test' http://localhost/documents/x.php`. Expect `404`, never executed.
  - Record the outputs in the report.

---

### Task 1: Status, usable check, contract additions, logo

**Files:**
- Modify: `app/Integrations/Contracts/SignInIntegration.php`, `app/Integrations/Microsoft/MicrosoftIntegration.php`
- Create: `app/Integrations/IntegrationStatus.php`
- Create: `public/images/integrations/microsoft.svg` (four-square Microsoft logo: `#f25022`, `#7fba00`, `#00a4ef`, `#ffb900`)
- Modify: `app/Models/Integration.php`, `app/Http/Middleware/ApplyIntegrationConfig.php`, `app/Providers/Filament/AdminPanelProvider.php` (the `visible()` closure at ~line 112), `app/Filament/Pages/Auth/EditProfile.php` (~line 72)
- Test: `tests/Feature/Integrations/IntegrationStatusTest.php`

**Interfaces:**
- Produces:
  - Contract adds `description(): string`, `logo(): ?string` (a public URL path such as `/images/integrations/microsoft.svg`) and `isSetUp(Integration $i): bool`. Microsoft's `isSetUp` = readable `client_id` and `client_secret` both filled, and at least one valid tenant.
  - `enum IntegrationStatus: string { case NotSetUp = 'Not set up'; case Off = 'Off'; case On = 'On'; }`, with `static for(Integration $i, SignInIntegration $def): self`
  - `Integration::secretExpiresSoon(): bool` (`secret_expires_at` within 30 days, inclusive of past dates)
  - `IntegrationRegistry::usable(string $key): bool` = known key, enabled, and `isSetUp`. `ApplyIntegrationConfig`, the login `visible()` closure and EditProfile's linked-accounts rows all use it, and nothing else decides usability.

- [ ] **Step 1: Write failing tests**
  - `test_status_not_set_up_when_missing_or_incomplete`: no row; a row with no tenant; a row with unreadable credentials → `NotSetUp`
  - `test_status_off_and_on`
  - `test_secret_expires_soon_within_30_days`: 10 days → true; 40 days → false; null → false
  - `test_usable_requires_enabled_and_set_up`
  - `test_profile_hides_link_when_credentials_unreadable`: enabled row with garbage credentials → EditProfile doesn't show the Link action
- [ ] **Step 2:** Run them. Expect FAIL.
- [ ] **Step 3:** Implement, and replace the three ad-hoc checks with `usable()`.
- [ ] **Step 4:** Run the task tests plus the full suite. Expect PASS.

---

### Task 2: Shared form pieces and settings writer

**Files:**
- Create: `app/Integrations/SignIn/SignInForm.php`, `app/Integrations/IntegrationSettingsWriter.php`
- Test: `tests/Feature/Integrations/IntegrationSettingsWriterTest.php`

**Interfaces:**
- Consumes: `Integration::safeCredentials()`, `SignInSettings`, `RoleCapabilities::canEdit`, `SignInIntegration::identityFormComponents()`.
- Produces:
  - `SignInForm::connection(): array` (components at `credentials.client_id`, `credentials.client_secret`, `credentials.secret_expires_at`)
  - `SignInForm::access(SignInIntegration $def): array` (identity components + `settings.domains` with the domain regex and lower-case/`@`-strip dehydration)
  - `SignInForm::newUsers(): array` (`settings.auto_register`, `settings.default_role_id` without super admin, required when auto-register is on, with helper text explaining the domains rule)
  - These are moved from the current `Integrations` page with their existing rules unchanged.
  - `IntegrationSettingsWriter::save(string $key, array $data): Integration`
    - `$data` may hold any subset of `enabled`, `credentials.*` and `settings.*`, and is merged over the stored values (a nested settings merge).
    - A blank `client_secret` keeps the stored one. An unreadable stored payload is discarded first (today's logic).
    - After merging it throws `Illuminate\Validation\ValidationException` with key `settings.domains` when `auto_register` is on, the default role can edit and the domains are empty. It also throws with key `enabled` when enabling something that isn't `isSetUp` after the merge.

- [ ] **Step 1: Write failing tests** (port the page tests' intent to the writer):
  - `test_merges_partial_section_without_touching_others`
  - `test_blank_secret_keeps_existing_secret`
  - `test_secret_encrypted_at_rest`
  - `test_unreadable_stored_credentials_are_replaced`
  - `test_domains_rule_checked_against_merged_settings`: stored role can edit + auto-register on; save `settings.domains = []` alone → `ValidationException` on `settings.domains`, and the DB is unchanged
  - `test_cannot_enable_when_not_set_up` → `ValidationException` on `enabled`
- [ ] **Step 2:** Run them. Expect FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run the task tests plus the full suite. Expect PASS.

---

### Task 3: Index page (grid of cards) and route layout

**Files:**
- Modify (rewrite): `app/Filament/Pages/Integrations.php` → index page only (no form)
- Create: `resources/views/filament/pages/integrations.blade.php`
- Modify: `tests/Feature/Integrations/IntegrationsPageTest.php` (replace the old form tests; the writer tests from Task 2 carry their intent)
- Test: same file

**Interfaces:**
- Consumes: `IntegrationRegistry`, `IntegrationStatus`, `Integration::secretExpiresSoon()`.
- Produces:
  - `Integrations` page (slug `integrations`), with a card per registry entry: logo (`<img>`, falling back to `icon()`), `label()`, `description()`, capability chips (`Sign-in`), status badge, and the expiry badge.
  - Card URL: `IntegrationSetup::getUrl(['integration' => $key])` when `NotSetUp`, else `IntegrationView::getUrl(['integration' => $key])`.
  - Those two page classes are created in Tasks 4–5. In this task, link with `url('/integrations/'.$key.'/setup')` and `url('/integrations/'.$key)`. Task 5 switches them to `getUrl()`.

- [ ] **Step 1: Write failing tests**
  - `test_non_super_admin_gets_403`
  - `test_index_lists_microsoft_card_with_logo_and_status`: sees `Microsoft 365`, `/images/integrations/microsoft.svg` and `Not set up`
  - `test_card_links_to_setup_when_not_set_up_and_to_view_when_set_up`
  - `test_expiry_badge_shown_within_30_days`
  - `test_link_route_still_reaches_link_controller`: with an enabled, set-up integration and a logged-in user, `get('/integrations/microsoft/link')` redirects (302) and isn't handled by a page
- [ ] **Step 2:** Run them. Expect FAIL.
- [ ] **Step 3:** Implement. Use Filament's card styling (`x-filament::section` or `fi-*` classes) in a responsive grid (1 column on mobile, 3 on desktop).
- [ ] **Step 4:** Run the task tests plus the full suite. Expect PASS.

---

### Task 4: Setup wizard page

**Files:**
- Create: `app/Filament/Pages/IntegrationSetup.php`
- Test: `tests/Feature/Integrations/IntegrationSetupTest.php`

**Interfaces:**
- Consumes: `SignInForm`, `IntegrationSettingsWriter`, `IntegrationRegistry`.
- Produces:
  - Page slug `integrations/{integration}/setup`. Override the relative route name to `integrations.setup`. Not in navigation; super admin only. `mount(string $integration)` → 404 for an unknown key.
  - Filament `Wizard` with 5 steps, titled exactly:
    1. `Register the app` (instructions plus both redirect URIs with copy buttons; no fields)
    2. `Credentials` (`SignInForm::connection()`)
    3. `Who can sign in` (`SignInForm::access()`)
    4. `New users` (`SignInForm::newUsers()`)
    5. `Review` (a summary plus a `Turn on now` toggle, default on)
  - Pre-filled from stored values, with the secret blank, when the integration is already set up ("Run setup again").
  - Submit → `IntegrationSettingsWriter::save()` with everything plus `enabled`. A `ValidationException` is shown on the form. Success → a notification `Microsoft 365 is set up` (use `label()`), then redirect to the view page.

- [ ] **Step 1: Write failing tests**
  - `test_non_super_admin_gets_403` and `test_unknown_integration_404`
  - `test_completing_wizard_saves_and_turns_on`: status `On`, secret encrypted, redirect to the view URL
  - `test_turn_on_now_off_saves_as_off`
  - `test_nothing_saved_until_finish`: fill steps but don't submit → `Integration::count() === 0`
  - `test_wizard_enforces_domains_rule` and `test_wizard_rejects_super_admin_default_role`
  - `test_rerun_prefills_without_secret_and_blank_secret_keeps_it`
- [ ] **Step 2:** Run them. Expect FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run the task tests plus the full suite. Expect PASS.

---

### Task 5: View page with per-section edit modals

**Files:**
- Create: `app/Filament/Pages/IntegrationView.php`
- Modify: `app/Filament/Pages/Integrations.php` (card URLs → `getUrl()`), the link-callback URI on the setup page if hard-coded
- Modify: `README.md` (Microsoft setup steps now go through **Settings → Integrations → Microsoft 365 → Set up**)
- Test: `tests/Feature/Integrations/IntegrationViewTest.php`

**Interfaces:**
- Consumes: `IntegrationStatus`, `SignInForm`, `IntegrationSettingsWriter`, `IntegrationRegistry::usable()`.
- Produces:
  - Page slug `integrations/{integration}`. Override the relative route name to `integrations.view`. Not in navigation; super admin only; unknown key → 404; `NotSetUp` → redirect to setup.
  - Header: logo, label, status badge, and actions `Turn on` / `Turn off` (whichever applies) and `Run setup again`.
  - Read-only sections with an **Edit** action each, which opens a modal with the matching `SignInForm` group pre-filled (secret blank) and saves through the writer. A `ValidationException` is shown in the modal:
    - `Connection`: client ID (shown), secret `Set` plus expiry
    - `Who can sign in`: tenant count, domains
    - `New users`: auto-register Yes/No, default role name
  - `Redirect URIs` section: both URIs with copy buttons.
  - `Linked users` section: `<n> users have linked their <label> account`.

- [ ] **Step 1: Write failing tests**
  - `test_non_super_admin_gets_403`, `test_unknown_integration_404`, `test_not_set_up_redirects_to_setup`
  - `test_shows_sections_without_secret_value`
  - `test_edit_connection_blank_secret_keeps_it`
  - `test_edit_access_clearing_domains_fails_when_role_can_edit`: a validation error on the modal; DB unchanged
  - `test_edit_new_users_switching_to_editing_role_requires_domains`
  - `test_turn_off_and_on`
  - `test_linked_users_count`
- [ ] **Step 2:** Run them. Expect FAIL.
- [ ] **Step 3:** Implement, then switch the index card links to `getUrl()` and update the README wording.
- [ ] **Step 4:** Run the task tests plus the full suite. Expect PASS.

---

### Task 6: Per-integration instructions and summaries

**Files:**
- Modify: `app/Integrations/Contracts/SignInIntegration.php`: add `instructions(): array`, `fieldHints(): array`, `accessSummary(Integration $i): string`
- Modify: `app/Integrations/Microsoft/MicrosoftIntegration.php`: the content below
- Modify: `app/Integrations/SignIn/SignInForm.php`: apply `fieldHints()` as `helperText` where a field has a hint. Keep existing helper text (e.g. the secret "Set / Not set" and the role/domains rule) and append the hint.
- Modify: `app/Filament/Pages/IntegrationSetup.php`: step 1 body comes from `instructions()['register']` (remove the hard-coded Entra copy). Each step starts with a collapsible `Where to find this` section (open in the wizard) when that key exists.
- Modify: `app/Filament/Pages/IntegrationView.php`: each Edit modal starts with the same collapsible section (collapsed). The "Who can sign in" summary uses `accessSummary()`.
- Test: `tests/Feature/Integrations/IntegrationInstructionsTest.php`, plus adjust Setup/View tests

**Interfaces:**
- Produces: `instructions()` keys `register`, `connection`, `access`, `new_users` (Markdown strings; a key may be omitted). `fieldHints()` keyed by state path (`credentials.client_id`, `credentials.client_secret`, `credentials.secret_expires_at`, `settings.tenants`, `settings.domains`). Rendered as Markdown with HTML escaped (Filament `TextEntry`/`Text` with `->markdown()`, or `Str::markdown($text, ['html_input' => 'escape'])`).

**Microsoft content (exact copy):**
- `register`: "In the Microsoft Entra admin center (entra.microsoft.com), go to **App registrations → New registration**. Give it a name, choose **Accounts in this organizational directory only**, and register. Then open **Authentication → Add a platform → Web** and add both redirect URIs shown below. Under **API permissions**, Microsoft Graph **User.Read** is added by default; add **openid**, **profile** and **email** (delegated). If your organisation blocks user consent, select **Grant admin consent**."
- `connection`: "Open your app registration in the Microsoft Entra admin center. The **Application (client) ID** is on the **Overview** page. For the secret, go to **Certificates & secrets → New client secret** and copy the **Value** (not the Secret ID). It is shown only once. Secrets last at most 24 months; the **Expires** column shows the date."
- `access`: "The **Directory (tenant) ID** is on your app registration's **Overview** page. Email domains are your organisation's verified domains, listed under **Domain names** in the Microsoft Entra admin center."
- (no `new_users` entry)
- `fieldHints`:
  - `credentials.client_id`: "Overview → Application (client) ID"
  - `credentials.client_secret`: "Certificates & secrets → the secret's Value (shown once)"
  - `credentials.secret_expires_at`: "Certificates & secrets → Expires"
  - `settings.tenants`: "Overview → Directory (tenant) ID"
  - `settings.domains`: "Verified domains, e.g. example.org"
- `accessSummary`: "<n> tenant(s) · domains: <list or 'any'>" (singular/plural correct; domains escaped).

- [ ] **Step 1: Write failing tests**
  - `test_microsoft_provides_instructions_and_hints`: keys present, `new_users` absent, every hint key is a real SignInForm state path
  - `test_wizard_step_one_uses_integration_instructions`: page shows "App registrations → New registration". `IntegrationSetup.php` has no hard-coded "Entra" text (assert via the page with a fake integration definition whose `register` text differs)
  - `test_wizard_steps_show_where_to_find_this_when_defined`: Credentials and Who can sign in show the panel; New users doesn't
  - `test_edit_modals_show_instructions`
  - `test_field_hints_render_as_helper_text`
  - `test_instructions_markdown_escapes_html`: a fake definition returning `<script>` → escaped
  - `test_view_access_summary_comes_from_integration`
- [ ] **Step 2:** Run them. Expect FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run the task tests plus the full suite. Expect PASS.

---

### Task 6 (part 2): SSO-first login page with "Try another way"

_Folded into Task 6 at the user's request (one commit)._

**Files:**
- Create: `app/Filament/Pages/Auth/Login.php` (extends `Filament\Auth\Pages\Login`): SSO-only content when `IntegrationRegistry` has any usable sign-in integration; otherwise the parent's password form unchanged
- Create: `app/Filament/Pages/Auth/PasswordLogin.php` (extends `Filament\Auth\Pages\Login`): the parent's password form, route `/login/password`, guest-only, with a link back to `/login`
- Modify: `app/Providers/Filament/AdminPanelProvider.php`: `->login(Login::class)`, and register `PasswordLogin`'s route (guest middleware, same panel middleware). Make sure the plugin's buttons don't render on the password page, and do render on the SSO page.
- Test: `tests/Feature/Auth/LoginPageTest.php`

**Interfaces:**
- Produces: route names `filament.admin.auth.login` (unchanged) and a named route for the password page (report the exact name). Copy (exact): link `Try another way`; back link `Back to Microsoft sign-in` when exactly one usable provider (use its `label()`: `Back to <label> sign-in`), else `Back to single sign-on`.

- [ ] **Step 1: Write failing tests**
  - `test_login_shows_only_sso_when_usable`: sees `Microsoft`, `Try another way`; doesn't see the password input
  - `test_login_shows_password_form_when_no_sso_usable`: password input present, no `Try another way`
  - `test_password_page_shows_form_and_back_link`: `/login/password` has the email + password fields and `Back to Microsoft 365 sign-in`; no SSO button
  - `test_password_login_works_from_password_page`: Livewire authenticate with valid credentials → redirected to the dashboard and authenticated; invalid → error
  - `test_password_page_redirects_authenticated_users`
  - `test_sso_refusal_message_shows_on_login`: with the flash `filament-socialite-login-error` set, `/login` shows the message
  - `test_password_page_reachable_when_sso_usable` (break-glass)
- [ ] **Step 2:** Run them. Expect FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run the task tests plus the full suite. Expect PASS.

---

### Task 6 (part 3): Optional local HTTPS for testing Microsoft sign-in

_Folded into Task 6 at the user's request. Reason: Entra rejects non-https redirect URIs (AADSTS500117) except `http://localhost`, and local dev runs on `http://admin.hzk.test`._

**Files:**
- Create: `scripts/setup-local-https.sh`: checks for `mkcert`, runs `mkcert -install` (it says so first), then generates `backend/docker/nginx/certs/local.pem` + `local-key.pem` for `hzk.test`, `*.hzk.test` and `admin.hzk.test` (domain from `APP_DOMAIN`, default `hzk.test`). Prints the `.env` lines to add. Idempotent. Bare commands, no fancy shell.
- Create: `backend/docker/nginx/templates-https/default.conf.template`: the local template plus 443 `ssl` server blocks for `admin.${APP_DOMAIN} web` and `${APP_DOMAIN} *.${APP_DOMAIN}`, using `/etc/nginx/certs/local.pem` and `local-key.pem`, with `fastcgi_params` (so `HTTPS=on` reaches Laravel) and `X-Forwarded-Proto https` to Astro. Port 80 for the public and admin hosts redirects to https, **except** the internal `web` host, which the frontend uses for server-side API calls (`http://web/api`) and must keep working over plain http. Keep the `/documents/` and `/storage/` locations identical in hardening.
- Create: `backend/docker/nginx/certs/.gitignore` (ignore `*` except itself).
- Modify: `docker-compose.yml` web service:
  - ports `"80:80"` and `"443:443"`;
  - templates volume `./backend/docker/nginx/${LOCAL_NGINX_TEMPLATES:-templates}:/etc/nginx/templates:ro`;
  - certs volume `./backend/docker/nginx/certs:/etc/nginx/certs:ro`;
  - backend `APP_URL: ${LOCAL_SCHEME:-http}://admin.${APP_DOMAIN:-hzk.test}` and `ASSETS_PUBLIC_URL: ${LOCAL_SCHEME:-http}://${APP_DOMAIN:-hzk.test}/documents`.
  - `docker-compose.prod.yml` must be unaffected: check its `!override`/`!reset` still wins.
- Modify: `README.md`: a short "Local HTTPS (for testing Microsoft sign-in)" section. Run `scripts/setup-local-https.sh`, set `LOCAL_SCHEME=https` and `LOCAL_NGINX_TEMPLATES=templates-https` in `.env`, `docker compose up -d --force-recreate web backend`, and register `https://admin.hzk.test/auth/oauth/callback/microsoft` and `https://admin.hzk.test/integrations/microsoft/link/callback` in a **separate dev app registration** in Entra. Generic: no organisation names.

- [ ] **Step 1:** Implement the files.
- [ ] **Step 2: Verify without certs** (default): `docker compose up -d --force-recreate web backend` → `curl -sI -H 'Host: admin.hzk.test' http://localhost/login` gives 200, and the full test suite is green.
- [ ] **Step 3: Verify with certs.** If `mkcert` isn't installed, generate a throwaway self-signed cert with `openssl` into the certs folder purely for this check, then delete it. Set the two env vars inline: `LOCAL_SCHEME=https LOCAL_NGINX_TEMPLATES=templates-https docker compose up -d --force-recreate web backend`. Then:
  - `curl -skI -H 'Host: admin.hzk.test' https://localhost/login` → 200
  - `curl -sI -H 'Host: admin.hzk.test' http://localhost/login` → 301 to https
  - `curl -sI -H 'Host: web' http://localhost/api/settings` → 200 (internal API still on http)
  - the callback URL built by the app is https: `docker compose exec -T backend php artisan tinker --execute="echo route('socialite.filament.admin.oauth.callback', ['provider' => 'microsoft']);"`
  - `curl -skI -H 'Host: hzk.test' https://localhost/` → 200 from Astro.
  - **Then restore the default** (`docker compose up -d --force-recreate web backend` without the vars) and remove any throwaway cert. Record all outputs.
