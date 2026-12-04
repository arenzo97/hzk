# Integrations: index grid, setup wizard, view page

**Status:** final draft, waiting on approval (editing approach A chosen 2026-12-04). Build plan: `docs/plans/2026-12-04-integrations-index-plan.md`. Builds on the approved SSO design (`2026-12-03-microsoft-sso-design.md`, §6 and §11).

## 1. What you asked for

Today **Settings → Integrations** is one long form with a section per integration. Instead:

1. **Index page:** a grid of integration cards, each with the service's logo where there is one.
2. **Click a card that isn't set up yet** → a step-by-step **setup wizard**.
3. **Click a card that is set up** → a **view page** with sections.

Why (my reading, correct me): the list will grow (more Microsoft services, a membership/CRM system, other sign-in providers). A grid scales, and a guided first setup is easier than one big form, especially the Entra steps.

## 2. What this touches today

- `app/Filament/Pages/Integrations.php`: the current single form page (super admin only, slug `integrations`). Its fields and validation rules are reused, not rewritten.
- `IntegrationRegistry` / `SignInIntegration` contract: has `key()`, `label()`, `icon()`. It needs a logo and a short description for the card.
- Saving rules already in place stay the same: blank secret keeps the stored one, unreadable credentials are discarded, and domains are required when the default role can edit (also enforced at sign-in).
- Tests in `tests/Feature/Integrations/IntegrationsPageTest.php` move to the new pages.

## 3. Screens (proposal)

**Index** (`/integrations`):

```
Integrations
┌─────────────────────┐ ┌─────────────────────┐ ┌ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ┐
│ [MS logo]           │ │ [logo]              │   More coming later
│ Microsoft 365       │ │ (future service)    │ │                     │
│ Sign in with your   │ │                     │
│ Microsoft account   │ │                     │ │                     │
│ ● On  · Sign-in     │ │ ○ Not set up        │
└─────────────────────┘ └─────────────────────┘ └ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ┘
```

Each card shows the logo, name, one-line description, the capabilities it offers (Sign-in, API) and a status badge: **Not set up**, **Off** or **On**. A secret expiring within 30 days adds a warning badge.

**"Set up" means** (my call): a client ID, a client secret and at least one tenant are saved. On/off is separate, so a super admin can switch it off without losing the setup.

**Wizard** (`/integrations/microsoft/setup`), for Microsoft 365:

1. **Register the app in Microsoft Entra:** short instructions plus both redirect URIs with copy buttons. No fields.
2. **Credentials:** client ID, client secret, secret expiry date.
3. **Who can sign in:** tenant ID(s), email domains.
4. **New users:** create accounts on first sign-in, default role (with the domains rule explained).
5. **Review and turn on:** a summary, plus "Turn on now" (default on).

Finishing saves everything and lands on the view page. Leaving halfway saves nothing.

**View page** (`/integrations/microsoft`):

```
[MS logo] Microsoft 365                       [On ●]  [Turn off]
──────────────────────────────────────────────────────────────
Connection            Client ID  1a2b…   Secret  Set (expires 2027-06-01)   [Edit]
Who can sign in       Tenants  1    Domains  example.org                     [Edit]
New users             Create on first sign-in  Yes   Default role  Editor   [Edit]
Redirect URIs         Sign-in …/auth/oauth/callback/microsoft  [copy]
                      Linking …/integrations/microsoft/link/callback  [copy]
Linked users          12 users have linked their Microsoft account
```

## 4. How it gets built (my calls)

- **Pages:** an index page with a custom grid view (Filament page + Blade with Filament's card styling), plus one setup page and one view page, both taking `{integration}` from the registry. A key that isn't in the registry gives a 404. All stay super admin only.
- **Logos:** each integration gives a logo path from its own definition (`logo(): ?string`), stored as SVG under `public/images/integrations/`. Integrations without one fall back to their Heroicon. The Microsoft logo is used only as permitted for "Sign in with Microsoft" style tiles.
- **Wizard:** Filament's `Wizard` schema component. Per-step validation reuses today's field definitions, moved into a shared `MicrosoftIntegrationForm` so the wizard and the edit forms can't drift apart.
- **Routing from a card:** "Not set up" goes to the wizard; anything else goes to the view page. The view page has a "Run setup again" action for re-doing it from scratch.
- **The old single form page goes away.** Its URL `/integrations` becomes the index.

## 5. Editing on the view page: A, per-section edit (decided 2026-12-04)

| Option | What it's like | Trade-off |
|---|---|---|
| **A. Edit per section (chosen)** | Each section has an **Edit** button that opens a small modal with just those fields | Quick, small changes, and you see the rest while editing. Cross-section rules are checked against saved values. |
| B. One Edit page | An **Edit** button opens all fields in one form | Brings back the long form. |
| C. Re-run the wizard | Editing anything means stepping through the wizard again | Slow for small changes. |

Rules carried into the modals: a blank secret keeps the stored one. Saving the "New users" or "Who can sign in" modal re-checks the domains rule against the other section's saved values. The rule is also still enforced at sign-in.

## 6. Panel at the root of the admin domain (added 2026-12-04)

You asked for the admin panel to live at `admin.<domain>` without the `/admin` prefix. Filament supports this with panel path `''`.
- The Microsoft plugin gets its own prefix `auth`, because an empty prefix would clash with its global callback route. Sign-in redirect URI: `https://admin.<domain>/auth/oauth/callback/microsoft`. Link: `https://admin.<domain>/integrations/microsoft/link/callback`.
- Old `/admin/...` URLs redirect permanently (301) to the same path without the prefix.
- `/api/*` is unaffected.
- **Action for you:** if an Entra app is already registered, update both redirect URIs there.

## 7. Public files served from the public site at `/documents/` (added 2026-12-04)

**Today:** every uploaded file is served from the admin domain: `https://admin.<domain>/storage/assets/<stored-name>`. Asset URLs come from the `public` disk (`APP_URL/storage`), and the website links straight to them. Visitors opening a PDF are sent to the admin subdomain.

**Proposal:**
- Public files are served from the public site: `https://<domain>/documents/<stored-name>`.
- nginx's public server block gets `location ^~ /documents/`, aliased to the backend's `storage/app/public/assets/`. It is static only, with `nosniff` (the same hardening as `/storage/` today), in both the local and production templates. Production already mounts the backend read-only into nginx, so no new volume is needed.
- `Asset::url` builds the public-site URL from a new config value (`assets.public_url`, defaulting to `https://<APP_DOMAIN>/documents`, set from env). The admin panel's previews keep working through the same URL.
- `/documents` is added to `Redirect::RESERVED_PREFIXES`, so a short link can't shadow it.
- Existing pages need no data migration, because URLs are computed, not stored.

**Scope (decided 2026-12-04): all uploaded files.** PDFs, Office files, images, audio, video, and the logo, banner and favicon chosen in Site settings are all served from `<domain>/documents/`. The admin panel's own generated favicon (`storage/favicons/admin-…`) is not an uploaded file and stays on the admin domain.

## 8. Per-integration instructions (added 2026-12-04)

You asked for instructions on where to find each value (for example the credentials) that are **specific to each integration**. They are only shown where the value comes from outside the app.

- **Where they live:** each integration definition supplies its own help. The pages stay generic, so a second integration brings its own text.
  - `instructions(): array<string, string>`, keyed by section: `register`, `connection`, `access`, `new_users`. Each value is short Markdown and may be omitted.
  - `fieldHints(): array<string, string>`, keyed by form state path, for one-line hints under individual fields.
  - `accessSummary(Integration): string` for the view page's "Who can sign in" line, which removes the Microsoft-only tenant count from the generic page.
- **Where they show:**
  - Wizard: at the top of each step, in a collapsible **"Where to find this"** panel, open by default in the wizard.
  - View page: the same text in each Edit pop-up, collapsed by default.
  - Field hints: shown as helper text under the field.
- **Microsoft 365 content** (Entra admin center at `entra.microsoft.com`):
  - **Register:** App registrations → New registration. Accounts in this organizational directory only (single tenant). Then Authentication → Add a platform → Web, and add both redirect URIs shown here.
  - **Client ID:** your app → Overview → *Application (client) ID*.
  - **Client secret:** your app → Certificates & secrets → New client secret. Copy the **Value**, not the *Secret ID*. It is shown only once, and the maximum lifetime is 24 months.
  - **Secret expiry:** the *Expires* column next to that secret.
  - **Tenant ID:** your app → Overview → *Directory (tenant) ID*.
  - **Email domains:** your organisation's verified domains, listed under Domain names in the Entra admin center.
  - **Permissions:** API permissions should list Microsoft Graph delegated *User.Read* (added by default), plus *openid*, *profile* and *email*. If your organisation blocks user consent, an admin selects **Grant admin consent**.
  - **New users:** no external value, so no instructions.
- The page's own copy (field labels, the domains rule, what "Turn on now" does) stays in the app as it is now.
- Sources:
  - [Register an app (Microsoft Learn)](https://learn.microsoft.com/en-us/graph/auth-register-app-v2)
  - [Add a redirect URI (Microsoft Learn)](https://learn.microsoft.com/entra/identity-platform/how-to-add-redirect-uri)
  - Domain-names location and admin-consent wording to be confirmed against the live portal.

## 9. SSO-first login page (added 2026-12-04)

- **`/login` when any sign-in integration is usable** (on and set up): only the "Sign in with …" button(s) and a **Try another way** link. Sign-in refusal messages (the plugin's `filament-socialite-login-error` flash) show here.
- **`/login/password`:** the standard Filament email + password form (remember me, rate limiting unchanged), plus a **Back to Microsoft sign-in** link (or "Back to single sign-on" when several providers are usable). No SSO buttons here.
- **`/login` when nothing is usable:** the password form as today, with no "Try another way" link.
- `/login/password` is always reachable directly (break-glass for super admins), and is guest-only like `/login`.

## 10. Local HTTPS for testing Microsoft sign-in (added 2026-12-04)

Entra only accepts `https://` redirect URIs, except `http://localhost`, so local `http://admin.hzk.test` fails with AADSTS500117. Local HTTPS is optional and off by default: a mkcert certificate, an nginx `templates-https` variant, and two `.env` switches. A separate dev app registration in Entra uses the `https://admin.hzk.test/...` redirect URIs. Production is unchanged.

## 11. Builder's calls (from the builder check)

- **Shared sign-in form pieces:** `App\Integrations\SignIn\SignInForm` returns the three field groups. **Connection** (client ID, secret, expiry) and **New users** (auto-register, default role) are shared by every sign-in integration. **Who can sign in** is the integration's `identityFormComponents()` plus email domains. The wizard steps and the edit modals both use these, so they can't drift apart.
- **Saving lives in one place:** `IntegrationSettingsWriter::save(string $key, array $sectionData)`. It merges into stored values, keeps a blank secret, discards an unreadable stored payload, and validates the domains rule against the merged result. Both the wizard and the modals call it.
- **"Set up"** is decided by each integration through the contract: `isSetUp(Integration): bool`. For Microsoft that means a client ID, a secret and at least one tenant, all readable.
- **One "usable" check:** `Integration::usable()` (or a status helper) = enabled **and** set up. It replaces the copies in `ApplyIntegrationConfig`, the login button `visible()` and the profile page. This also fixes the leftover issue where the profile showed Link for an integration with unreadable credentials.
- **Status** on cards and the view page: **Not set up**, **Off** or **On**, plus **Secret expires soon** within 30 days.
- **Contract additions:** `description(): string` (the one-line card text) and `logo(): ?string` (public asset path). The Microsoft logo is an SVG at `public/images/integrations/microsoft.svg`.
- **Routes:**
  - Index `/integrations`, the only one in navigation.
  - View `/integrations/{integration}`.
  - Setup `/integrations/{integration}/setup`.
  - Each page overrides its route name to avoid `{integration}` in the name.
  - An unknown key returns 404. Opening the view page of an integration that isn't set up redirects to setup.
  - The existing link routes (`/integrations/{provider}/link…`) don't clash, because they have a different literal segment.
- **"Run setup again"** opens the wizard pre-filled, with the secret blank (blank keeps the stored one).
- **Wizard finish** saves and sets `enabled` from the "Turn on now" toggle. Leaving halfway saves nothing.
- **"Linked users"** = the count of `socialite_users` rows for that provider.
- **Turn on / off** buttons on the view page. Turning on requires the integration to be set up.
- **Removed:** the single-form `Integrations` page. Its tests move to the writer and the new pages.
