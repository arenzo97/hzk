# Sign in with Microsoft 365: design

**Status:** approved 2026-12-04, including §11. Build plan: `docs/plans/2026-12-04-microsoft-sso-plan.md`.
**Ticket:** As a user I want to use my Office 365 login to sign in instead of a username and password. A super admin chooses which integrations allow SSO. A user who has an account in an allowed domain can sign in the first time even if nobody has created an account for them.

---

## 1. Intent

Editors sign in to the admin panel with their Microsoft 365 account instead of a separate password. A super admin decides which Microsoft organisations and email domains may do so. Someone from an allowed organisation and domain who has no account yet gets one on first sign-in, as an Editor.

**Why:** the organisation already runs on Microsoft 365, but its apps are scattered with separate logins. This is the first step in bringing them together around that one Microsoft account, which has been the aim from the start. Later steps will connect the platform to other services through their APIs (a membership/CRM system, more Microsoft services). So Microsoft 365 is the first of several **integrations** a super admin manages, and sign-in is only one thing it provides.

### Goals
- A "Sign in with Microsoft" button on the admin login page.
- A super-admin-only settings page that turns it on and off and sets who's allowed.
- First-time sign-in creates the account with the default role (Editor).
- Existing password users can link their Microsoft account, either automatically on first Microsoft sign-in or from their profile.
- Password login keeps working for everyone.

### Non-goals
- Google or other sign-in providers, and API integrations. The structure supports them (§11), but only Microsoft 365 ships.
- Entra group rules, role sync from Entra, and SCIM deprovisioning.
- Forcing SSO or disabling passwords.

### Anti-goals (a failure even if it "works")
- Anyone outside the allowed tenant reaching the panel, especially by spoofing an email (nOAuth, §3).
- A super admin locking everyone out, including themselves.
- An SSO user ending up as `super_admin` without a super admin granting it.

---

## 2. How it works today (what this touches)

| Fact in the codebase | What it means for SSO |
|---|---|
| Laravel 12 + Filament 4, single `admin` panel with `->login()` (`app/Providers/Filament/AdminPanelProvider.php`) | The only login is the admin panel. The Astro site has no visitor accounts. |
| Spatie roles + Filament Shield; `super_admin` gets everything through `Gate::before` | Super-admin-only gating reuses `UserPolicy::isSuperAdmin`. |
| `User::canAccessPanel()` returns `true`; Shield policies gate every screen | A user with no role sees an empty panel (`SuperAdminTest`). |
| `users.password` is `NOT NULL`; `UserForm` makes password `required()` | Needs a migration and a form change. |
| No profile page (`->profile()` not enabled) | The profile "Link Microsoft" button needs one. |
| No "Editor" role in code; roles are created in the admin panel | The settings page lists existing roles, and the super admin picks Editor. |
| `SiteSettings` page is the precedent for a settings page | `SsoSettings` follows the same pattern. |

---

## 3. Security: allow by tenant, never trust email alone

Microsoft's `email` claim can be edited by the user and can be unverified. This is the nOAuth account-takeover class of bug ([Microsoft guidance](https://learn.microsoft.com/en-nz/entra/identity-platform/migrate-off-email-claim-authorization)). So:

1. **Tenant first.** Reject any sign-in whose `tid` isn't in the allowed tenant list, before anything else.
2. **Domain second.** The UPN (`preferred_username`, falling back to `email`) must end in an allowed domain. This is safe once step 1 passes, because a tenant controls its own verified domains.
3. **Key on `tid` + `oid`.** Linked accounts are stored as `(provider, tenant_id, provider_id = oid)`. Returning users are found by that pair, never by email.
4. **Checks run on every sign-in**, including for already-linked users. Removing a domain or tenant locks those users out of SSO from their next sign-in.
5. Use a single-tenant app registration (or the `/organizations` authority with the allowlist), created after June 2023.

---

## 4. Approaches

| | **A. Filament Socialite plugin (chosen)** | B. Plain Laravel Socialite, our own login page | C. SAML |
|---|---|---|---|
| What it is | `dutchcodingcompany/filament-socialite` 3.x adds the button to the Filament login page, with hooks for authorise, resolve and create | Our own redirect/callback routes and a customised login page | Enterprise SAML through a separate package |
| Effort | ~3–4 days | ~4–5 days | ~6+ days |
| Main risk | Depends on the plugin keeping up with Filament | More of our own sign-in code to keep secure | Heavier setup, no benefit for Microsoft-only |

**Chosen: A** (decided 2026-12-04). Packages, checked against their source on 2026-12-04: `dutchcodingcompany/filament-socialite` (requires `filament/filament ^4.0|^5.0`) and `socialiteproviders/microsoft`. **Not `-azure`:** the `microsoft` provider validates the ID token's signature, issuer and audience, and exposes its claims, which is where `tid` comes from. The `-azure` provider doesn't expose `tid`. It's the least code we own, and its hooks match §5. **B is the fallback** if A won't install cleanly against our Filament 4 version. C was dropped: Microsoft fully supports OAuth, and SAML only earns its cost when an IT team requires it.

---

## 5. Decisions

| Decision | Answer |
|---|---|
| Who's allowed | Tenant ID list (required) + email domain list |
| Role for first-time users | Picked by the super admin from existing roles (never `super_admin`), intended to be Editor |
| Domain list required when the default role can edit | **Yes** (decided 2026-12-04) |
| Password login | Kept for everyone. Users can link Microsoft automatically on first SSO sign-in or from their profile. |
| Where the client secret lives | DB, `encrypted` cast. Rotating `APP_KEY` means re-entering it. |
| Build approach | A, Filament Socialite plugin |

---

## 6. Super admin settings page

**Settings → Integrations** (`app/Filament/Pages/Integrations.php`), with `canAccess()` restricted to `UserPolicy::isSuperAdmin`. Today it has one section, **Microsoft 365** (integration key `microsoft`, which is also the Socialite driver name). Its fields are below; see §11 for the general structure.

| Setting | Type | Rules |
|---|---|---|
| Enable Microsoft sign-in | toggle | Off hides the button and refuses callbacks |
| Client ID | text | Required when enabled |
| Client secret | password, `encrypted` | Required when enabled. Never shown again; the page shows "set / not set". Blank on save keeps the current value. |
| Secret expires on | date | Optional. Warning shown within 30 days of the date. |
| Allowed tenant IDs | tag list | Required when enabled; each must be a GUID |
| Allowed email domains | tag list | Lower-cased, no `@`. **Required when auto-register is on and the default role can edit.** |
| Create accounts on first sign-in | toggle | |
| Default role for new users | select of existing roles except `super_admin` | Required when auto-register is on |
| Redirect URIs | read-only, copy buttons | Sign-in: `https://admin.<domain>/auth/oauth/callback/microsoft`. Profile linking: `https://admin.<domain>/integrations/microsoft/link/callback`. Register both in Entra. |

_Changed 2026-12-04: the panel now lives at the root of the admin domain, so these URIs no longer carry `/admin` (and sign-in moved under `/auth`); old `/admin/...` URLs redirect permanently._

**"Can edit" means** (builder's call): the role holds any permission whose name starts with `Create:`, `Update:` or `Delete:`. A warning next to the role select explains why the domain list is required.

---

## 7. Data model

```
users
  password                → nullable

integrations              (new)
  id, key (unique, e.g. 'microsoft'), enabled (bool),
  credentials (encrypted JSON: client_id, client_secret, secret_expires_at),
  settings (JSON: tenants, domains, auto_register, default_role_id),
  timestamps

socialite_users           (plugin's table, published + extended)
  id, user_id FK (cascade), provider (= integration key), provider_id (= oid),
  tenant_id (= tid, nullable for future non-Microsoft providers), timestamps
  unique(provider, tenant_id, provider_id)
```

Config comes from the `integrations` row only. No `.env` override (builder's call: you chose DB, and one source of truth is simpler).

---

## 8. Flows

### Sign in with Microsoft (login page)

```
callback
1. provider enabled?                         no → "Microsoft sign-in is turned off"
2. tid in allowed_tenants?                   no → "Your organisation isn't allowed to sign in here"
3. UPN domain in allowed_domains (if any)?   no → same message
4. social_accounts has (microsoft, tid, oid)? yes → log in
5. users has this email (case-insensitive)?  yes → create social_account link, log in
6. auto_register on?                          no → "Ask an administrator to create your account"
7. create user: first/last name from givenName/surname, password null,
   email_verified_at now, role = default_role; link; log in
```

Every refusal shows its message on the login page and writes a log line with tenant, oid and reason. Tokens are never logged.

### Link from profile (signed-in user)

- Enable Filament's profile page (`->profile()`) and add a "Microsoft account" section.
- **Link** runs its own OAuth round trip through `/integrations/microsoft/link` and its callback. The plugin has no link mode, and its callback would log in as whoever owns the Microsoft account.
- The default profile page saves a `name` field, which our `users` table doesn't have (it has `first_name` and `last_name`). The profile page subclass replaces it. The current-password field only shows for users who have a password, so SSO-only users can set one. Steps 1–3 apply. The `(tid, oid)` must not already belong to another user. The Microsoft email does **not** have to match the user's email, because the user is already authenticated (builder's call).
- **Unlink** is only offered when the user has a password, so nobody can lock themselves out (builder's call).

### Admin user management

- `UserForm`: password `required()` only on create. On edit, blank keeps the current one, and SSO-only users can stay passwordless.
- View/edit shows "Linked to Microsoft" (read-only). A super admin can unlink someone else's account, with the same password rule (builder's call).

---

## 9. Testing

Feature tests, with Socialite mocked:

- Button hidden and callback refused when disabled
- **Wrong tenant refused even when the email matches an existing admin** (nOAuth regression)
- Wrong domain refused, including for an already-linked user after the domain is removed
- Existing user linked by email on first login, then found by `oid` after their email changes
- Auto-register off → refused; on → user created with the default role and a null password
- `super_admin` can never be the default role (validation + query)
- Settings refuse to save with auto-register on, a default role that can edit, and no domains
- Profile link: refused if `(tid, oid)` is already linked to another user; unlink hidden without a password
- Non-super-admins get 403 on the settings page
- Client secret stored encrypted (raw DB value ≠ plaintext)

---

## 10. Left to the builder

- Exact plugin hook names and signatures in the installed `filament-socialite` version. Confirm on install, and fall back to B if it won't install against Filament 4.
- Wording and layout of the settings and profile UI.
- README section on registering the Entra app (redirect URI, `openid profile email User.Read` scopes, secret expiry), kept generic per project doc rules.

## 11. Shaped for future integrations (proposal, needs your OK)

"Which integrations" means anything the platform connects to: **other sign-in providers** (e.g. Google) and **services used through their APIs** (a membership/CRM system, more Microsoft services). One integration can do both. Microsoft 365 is the first, and today it provides sign-in only. To avoid renaming things later, I propose building the structure now while shipping only Microsoft 365:

- **Page:** `Settings → Integrations` (super admin only). It lists integrations, each with an on/off switch and its own settings section. Today the list holds one entry, **Microsoft 365**.
- **What an integration declares:** which capabilities it offers (`sign-in`, `api`, or both). It also declares the settings it needs and, for sign-in, its own identity check (Microsoft: tenant ID; Google later: hosted domain).
- **Shared sign-in settings:** every sign-in integration gets the same block. That block holds the allowed email domains, create accounts on first sign-in, the default role, and the rule that domains are required when the default role can edit. Only the provider-specific identity check differs.
- **Login page:** one "Sign in with …" button per enabled sign-in integration.
- **Linked accounts:** `social_accounts.provider` holds the integration key, so one user can link Microsoft and later Google. The profile shows a link/unlink row per enabled sign-in integration.
- **Table:** `integrations` instead of `sso_providers`. Columns: `key` (unique, e.g. `microsoft365`), `enabled`, `credentials` (encrypted JSON: client ID, secret, expiry), and `settings` (JSON). Each integration validates its own settings shape, so adding one needs no migration.
- **One Entra app registration** per organisation. Later Microsoft features (calendar, files) add scopes to the same app rather than a second set of credentials.

**Not built now:** Google or any other sign-in provider, API calls to other services, a generic plugin system, and storing users' access tokens for later API use. Those come with the first real need.

**Cost:** about half a day more than the sign-in-only version, mostly from the list page and JSON validation.
