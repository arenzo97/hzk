# Sign in with Microsoft 365 Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Editors sign in to the admin panel with Microsoft 365. A super admin manages it on a new Integrations page, and allowed users are created on first sign-in.

**Architecture:** The `dutchcodingcompany/filament-socialite` plugin provides the login button and callback. Our hooks plug into it: a `SignInGate` (tenant and domain checks) and `SignInAccounts` (find, register and create). Credentials and settings live in one `integrations` row per service. A panel middleware copies them into `config('services.<key>')` per request. A small `IntegrationRegistry` describes each sign-in integration so a second provider slots in later. Profile linking uses its own OAuth round trip.

**Tech Stack:** Laravel 12, Filament 4, Filament Shield / spatie-permission, `dutchcodingcompany/filament-socialite` ^3, `socialiteproviders/microsoft` ^4, PHPUnit feature tests on in-memory SQLite.

**Spec:** `docs/plans/2026-12-03-microsoft-sso-design.md`. Read it first: §3 security rules, §5 decisions, §6 settings table, §8 flows, §11 integrations shape.

## Global Constraints

- All paths below are relative to `backend/` unless they start with `docs/`.
- Run tests with `docker compose exec backend php artisan test --filter <Name>`.
- **Never commit.** The user commits. Each task ends at a checkpoint: run the task's tests plus the full suite, then stop and report.
- Integration key for Microsoft is `microsoft`. It's also the Socialite driver name, the plugin provider name, the `services.microsoft` config key and the `socialite_users.provider` value.
- Microsoft consumer tenant ID `9188040d-6c67-4c5b-b112-36a304b66dad` is always refused.
- Scopes requested: `openid`, `profile`, `email`, `User.Read`.
- Sign-in callback URI: `/admin/oauth/callback/microsoft`. Link callback URI: `/admin/integrations/microsoft/link/callback`.
- "Role can edit" = the role has any permission whose name starts with `Create:`, `Update:` or `Delete:`.
- `super_admin` (`config('filament-shield.super_admin.name')`) can never be the default role.
- Refusal copy (exact): `Your organisation or email domain isn't allowed to sign in here.` and `Ask an administrator to create your account.`
- Docs and README stay generic ("Project Hezekiah"), with no organisation name or real domain.
- Never log tokens or the client secret.

## Review Focus

1. **Case in emails and domains.** `Jane@Example.ORG` must match domain `example.org` and existing user `jane@example.org` → test in Task 2 and Task 3.
2. **Missing or consumer `tid`.** No ID token, a personal Microsoft account, or a `tid` that isn't a string must be refused, never treated as "no tenant rule" → Task 2.
3. **Default role deleted after it was configured.** Auto-register must refuse ("Ask an administrator…") rather than create a user with no role → Task 3.
4. **Disabled integration on every route.** The redirect, the panel callback, the global `/oauth/callback/microsoft` and the link routes return 404, not 500 (`ProviderNotConfigured`) → Task 3 and Task 5.
5. **SSO-only user sets a password on their profile.** Saving works without a current password and they stay logged in → Task 5.

---

### Task 1: Data layer (packages, migrations, models)

**Files:**
- Modify: `composer.json`, `composer.lock` (via composer)
- Create: `database/migrations/2026_12_04_100000_make_users_password_nullable.php`
- Create: `database/migrations/2026_12_04_100100_create_integrations_table.php`
- Create: `database/migrations/2026_12_04_100200_create_socialite_users_table.php`
- Create: `app/Models/Integration.php`, `app/Models/SocialiteUser.php`
- Modify: `app/Models/User.php`
- Test: `tests/Feature/Integrations/IntegrationModelTest.php`

**Interfaces:**
- Produces:
  - `Integration` (fillable `key`, `enabled`, `credentials`, `settings`; casts `enabled` bool, `credentials` `encrypted:array`, `settings` array)
  - `Integration::for(string $key): Integration`: `firstOrNew` with `enabled=false`, `credentials=[]`, `settings=[]`. Never writes.
  - `SocialiteUser implements DutchCodingCompany\FilamentSocialite\Models\Contracts\FilamentSocialiteUser`, table `socialite_users`, fillable `user_id`, `provider`, `provider_id`, `tenant_id`. `findForProvider` and `createForProvider` key on `provider` + `tenant_id` (`$oauthUser->getRaw()['tid'] ?? null`, `whereNull` when null) + `provider_id` (`getId()`). `getUser()` returns `App\Models\User` through a plain `belongsTo(User::class)`, not the plugin's `current()` lookup.
  - `User::socialiteUsers(): HasMany`, `User::hasPassword(): bool` (`filled($this->getAuthPassword())`)

- [ ] **Step 1:** `docker compose exec backend composer require dutchcodingcompany/filament-socialite:^3 socialiteproviders/microsoft:^4`. Expect success. If composer refuses on Filament version constraints, stop and report: the fallback is approach B (spec §4).
- [ ] **Step 2: Write failing tests** in `IntegrationModelTest`:
  - `test_for_returns_unsaved_disabled_integration_when_missing`: `Integration::for('microsoft')` → `exists` false, `enabled` false, `settings === []`; `Integration::count() === 0`.
  - `test_credentials_are_encrypted_at_rest`: save `credentials = ['client_secret' => 's3cret']` → `DB::table('integrations')->value('credentials')` does not contain `s3cret`; the model reads it back.
  - `test_socialite_user_is_keyed_by_tenant_and_object_id`: `createForProvider('microsoft', \Laravel\Socialite\Two\User::fake(['id' => 'oid-1', 'tid' => 'tenant-a']), $user)`. Then `findForProvider` with the same oid and `tid = tenant-b` → null; with `tenant-a` → the row; the same oid and tenant for another user → unique constraint exception.
  - `test_user_without_password_cannot_log_in_with_a_password`: user with `password = null` → `Auth::attempt(['email' => …, 'password' => ''])` and `'password'` both false.
- [ ] **Step 3:** Run them. Expect FAIL (classes/tables missing).
- [ ] **Step 4:** Write the migrations (schema per spec §7; `socialite_users` unique on `provider, tenant_id, provider_id`, `user_id` FK cascade on delete), the models and the `User` methods. Don't publish the plugin's migration stub; ours replaces it.
- [ ] **Step 5:** Run the task tests plus the full suite. Expect PASS.
- [ ] **Step 6: Checkpoint.** Stop for the user to review and commit.

---

### Task 2: Integration registry, Microsoft provider, sign-in gate

**Files:**
- Create: `app/Integrations/Contracts/SignInIntegration.php`
- Create: `app/Integrations/IntegrationRegistry.php`
- Create: `app/Integrations/Microsoft/MicrosoftIntegration.php`, `app/Integrations/Microsoft/MicrosoftProvider.php`
- Create: `app/Integrations/SignIn/SignInSettings.php`, `app/Integrations/SignIn/SignInDecision.php`, `app/Integrations/SignIn/SignInGate.php`
- Create: `app/Support/RoleCapabilities.php`
- Modify: `app/Providers/AppServiceProvider.php`
- Test: `tests/Feature/Integrations/SignInGateTest.php`

**Interfaces:**
- Consumes: `Integration::for()` (Task 1).
- Produces:
  - `interface SignInIntegration { key(): string; label(): string; icon(): ?string; scopes(): array; socialiteConfig(Integration $i, string $redirectUrl): array; passesIdentityCheck(Integration $i, \Laravel\Socialite\Contracts\User $u): bool; identityFormComponents(): array; }`
  - `IntegrationRegistry` (singleton): `signIn(): array<string, SignInIntegration>`, `signInFor(string $key): ?SignInIntegration`. It holds `MicrosoftIntegration` only.
  - `MicrosoftIntegration::socialiteConfig()` → `['client_id', 'client_secret', 'redirect' => $redirectUrl, 'tenant' => one tenant ? that tenant : 'organizations']`. `identityFormComponents()` → a `TagsInput` at `settings.tenants`, each value matching a GUID regex.
  - `MicrosoftProvider extends SocialiteProviders\Microsoft\Provider`: overrides `user()` to call the parent, then `setRaw([...$raw, 'tid' => $this->getClaims()?->tid])`. Registered in `AppServiceProvider::boot` via `Event::listen(SocialiteWasCalled::class, fn ($e) => $e->extendSocialite('microsoft', MicrosoftProvider::class))`.
  - `SignInSettings::fromIntegration(Integration $i): self`, readonly: `array $domains` (lower-cased, `@` stripped), `bool $autoRegister`, `?int $defaultRoleId`; `allowsEmail(?string $email): bool` (true when `$domains` is empty); `defaultRole(): ?Role` (null if missing or `super_admin`).
  - `enum SignInDecision { case Allowed; case Disabled; case IdentityRejected; case DomainRejected; public function isAllowed(): bool; }`
  - `SignInGate::check(string $key, \Laravel\Socialite\Contracts\User $u): SignInDecision`. Order: unknown key or disabled → `Disabled`; `passesIdentityCheck` false → `IdentityRejected`; `allowsEmail(getEmail())` false → `DomainRejected`. Any refusal logs `Log::warning('sign-in refused', ['provider', 'tid', 'oid', 'reason'])`.
  - `RoleCapabilities::canEdit(?Role $role): bool`

- [ ] **Step 1: Write failing tests** in `SignInGateTest`, building users with `\Laravel\Socialite\Two\User::fake([...])` and an enabled `microsoft` integration with `tenants = ['11111111-1111-1111-1111-111111111111']`, `domains = ['example.org']`:
  - `test_allows_user_from_allowed_tenant_and_domain` → `Allowed`
  - `test_rejects_wrong_tenant_even_when_email_matches_existing_admin` → `IdentityRejected` (the nOAuth regression: an existing super admin has the same email)
  - `test_rejects_missing_tid`, `test_rejects_consumer_tenant`, `test_rejects_non_string_tid` → `IdentityRejected`
  - `test_rejects_wrong_domain` → `DomainRejected`
  - `test_domain_match_is_case_insensitive` (`Jane@Example.ORG`, domain stored as `Example.org`) → `Allowed`
  - `test_disabled_or_unknown_integration_is_refused` → `Disabled`
  - `test_refusal_is_logged_without_token` → `Log::spy()` sees `sign-in refused`, and the context has no `token` key
  - `test_role_can_edit` → true for a role with `Update:Page`, false for one with only `View:Page`/`ViewAny:Page`, false for null
- [ ] **Step 2:** Run them. Expect FAIL.
- [ ] **Step 3:** Implement the classes above.
- [ ] **Step 4:** Run the task tests plus the full suite. Expect PASS.
- [ ] **Step 5: Checkpoint.**

---

### Task 3: Sign in with Microsoft (plugin wiring, runtime config, first sign-in)

**Files:**
- Create: `app/Integrations/SignIn/SignInAccounts.php`
- Create: `app/Http/Middleware/ApplyIntegrationConfig.php`
- Create: `config/filament-socialite.php` (published, plus our middleware)
- Create: `lang/vendor/filament-socialite/en/auth.php`
- Modify: `app/Providers/Filament/AdminPanelProvider.php`
- Test: `tests/Feature/Integrations/MicrosoftSignInTest.php`

**Interfaces:**
- Consumes: Task 1 models; `SignInGate`, `SignInSettings`, `IntegrationRegistry` (Task 2).
- Produces:
  - `SignInAccounts::resolve(string $provider, \Laravel\Socialite\Contracts\User $u): ?User`: case-insensitive match on `getEmail()`; null when 0 or more than 1 match.
  - `SignInAccounts::mayRegister(string $provider, \Laravel\Socialite\Contracts\User $u, ?User $user): bool` → `$user !== null || ($settings->autoRegister && $settings->defaultRole() !== null)`.
  - `SignInAccounts::create(string $provider, \Laravel\Socialite\Contracts\User $u): User`: `first_name` = raw `givenName` (else the first word of `getName()`), `last_name` = raw `surname` (else the rest, else `''`), email lower-cased, `password` null, `email_verified_at` now, then `assignRole($settings->defaultRole())`.
  - `ApplyIntegrationConfig`: for each enabled sign-in integration, `config(["services.$key" => socialiteConfig($i, route('socialite.filament.admin.oauth.callback', ['provider' => $key]))])`. If the request's `provider` route parameter names an integration that isn't enabled → `abort(404)`. Added to the panel `->middleware([...])` list **and** to `config('filament-socialite.middleware')`, which covers the global `/oauth/callback/{provider}` route.
  - Panel: `FilamentSocialitePlugin::make()` with:
    - `->providers()` built from the registry: `Provider::make($key)->label(...)->icon(...)->scopes(...)->visible(fn () => Integration::for($key)->enabled)`
    - `->socialiteUserModelClass(SocialiteUser::class)`
    - `->authorizeUserUsing(fn ($plugin, $oauthUser) => app(SignInGate::class)->check(request()->route('provider'), $oauthUser)->isAllowed())`
    - `->resolveUserUsing([SignInAccounts::class, 'resolve'])`-style closures for resolve, `->registration(...)` → `mayRegister`, and `->createUserUsing(...)` → `create`
  - Lang overrides: `user-not-allowed` and `registration-not-enabled` → the exact copy in Global Constraints.

- [ ] **Step 1: Write failing tests** in `MicrosoftSignInTest`, using `Socialite::fake('microsoft', Two\User::fake([... 'tid' => T, 'givenName' => 'Jane', 'surname' => 'Doe']))`, an `editor` role with `Update:Page`, and an enabled integration (tenant T, domain `example.org`, `auto_register` true, `default_role_id` = editor):
  - `test_login_page_shows_button_only_when_enabled` → `get('/admin/login')` sees `Microsoft` when enabled, not when disabled
  - `test_all_oauth_routes_404_when_disabled` → `/admin/oauth/microsoft`, `/admin/oauth/callback/microsoft`, `/oauth/callback/microsoft` all `assertNotFound()`
  - `test_wrong_tenant_cannot_sign_in_as_existing_admin` → the callback redirects to login, the session has the `filament-socialite-login-error` flash, `assertGuest()`
  - `test_first_sign_in_creates_editor_without_password` → `assertAuthenticated()`; the user has `first_name` Jane and role editor; `password` null; one `socialite_users` row with `tenant_id` T
  - `test_existing_user_is_linked_by_email_case_insensitively` → existing `jane@example.org`, Microsoft email `Jane@Example.org` → logged in as the existing user, no new user
  - `test_linked_user_is_found_by_oid_after_email_change` → change the user's email in the DB, sign in again → same user
  - `test_linked_user_refused_after_domain_removed` → remove the domain → refused
  - `test_auto_register_off_refuses_unknown_user` and `test_deleted_default_role_refuses_unknown_user` → refused, `User::count()` unchanged
  - `test_two_users_matching_email_case_insensitively_are_not_linked` → two users `Jane@…` and `jane@…`, auto-register off → refused
- [ ] **Step 2:** Run them. Expect FAIL.
- [ ] **Step 3:** Implement. Check the generated route names with `php artisan route:list --name=socialite` and adjust the `route()` names if Filament prefixes differ.
- [ ] **Step 4:** Run the task tests plus the full suite. Expect PASS.
- [ ] **Step 5: Checkpoint.**

---

### Task 4: Integrations settings page

**Files:**
- Create: `app/Filament/Pages/Integrations.php`
- Test: `tests/Feature/Integrations/IntegrationsPageTest.php`

**Interfaces:**
- Consumes: `Integration`, `IntegrationRegistry`, `RoleCapabilities::canEdit` (Tasks 1–2).
- Produces: Filament page at slug `integrations`, navigation group `Settings`, `canAccess()` = `UserPolicy::isSuperAdmin(auth()->user())`. One `Section` per registry entry, containing:
  - Enabled toggle; Client ID; Client secret (password field, blank keeps the stored value, helper text shows "Set"/"Not set"); Secret expires on (date; warning within 30 days)
  - `identityFormComponents()`
  - Shared sign-in block: domains (`TagsInput`, normalised lower-case, `@` stripped); create accounts on first sign-in (toggle); default role (`Select` of roles except super admin)
  - Read-only redirect URIs with copy buttons (both URIs from Global Constraints, as absolute URLs)
- Validation on save, when enabled: client ID required; client secret required if none is stored; at least one tenant; tenants are GUIDs; default role required when auto-register is on; domains required when auto-register is on **and** `RoleCapabilities::canEdit(default role)`.

- [ ] **Step 1: Write failing tests** with `Livewire::test(Integrations::class)` as a super admin:
  - `test_non_super_admin_gets_403` (an editor with `View:SiteSettings` only)
  - `test_saves_settings_and_encrypts_secret` → the raw DB value lacks the secret
  - `test_blank_secret_keeps_existing_secret`
  - `test_domains_required_when_default_role_can_edit` → `assertHasFormErrors(['…domains' => 'required'])`; passes when the role has only `View:` permissions
  - `test_rejects_non_guid_tenant`
  - `test_super_admin_role_not_offered_as_default` → the options exclude it, and submitting its id fails validation
  - `test_enabled_requires_client_id_secret_and_tenant`
- [ ] **Step 2:** Run them. Expect FAIL.
- [ ] **Step 3:** Implement, following the `SiteSettings` page pattern (`statePath('data')`, explicit save action, success notification).
- [ ] **Step 4:** Run the task tests plus the full suite. Expect PASS.
- [ ] **Step 5: Checkpoint.**

---

### Task 5: Profile page and linking from profile

**Files:**
- Create: `app/Filament/Pages/Auth/EditProfile.php`
- Create: `app/Http/Controllers/Integrations/LinkAccountController.php`
- Modify: `app/Providers/Filament/AdminPanelProvider.php` (`->profile(EditProfile::class, isSimple: false)`, `->authenticatedRoutes(...)`)
- Test: `tests/Feature/Integrations/ProfileLinkingTest.php`

**Interfaces:**
- Consumes: `SignInGate`, `SocialiteUser`, `IntegrationRegistry`, `ApplyIntegrationConfig` (its 404 rule also covers these routes because they carry `{provider}`).
- Produces:
  - Routes inside `authenticatedRoutes`: `GET integrations/{provider}/link` → `redirect`, name `integrations.link`; `GET integrations/{provider}/link/callback` → `callback`, name `integrations.link.callback`. Full names are expected to be `filament.admin.integrations.link[.callback]`; confirm with `route:list`.
  - `LinkAccountController::redirect(string $provider)` → `Socialite::driver($provider)->redirectUrl(route(<callback>))->scopes(...)->redirect()`.
  - `LinkAccountController::callback(string $provider)` → the same `redirectUrl` then `->user()`. The gate must allow it. If the `(provider, tid, oid)` already belongs to another user → danger notification `That Microsoft account is already linked to another user.` If it's already this user's → info. Otherwise create the link → success `Microsoft account linked.` Always redirects to `EditProfile::getUrl()`. **The Microsoft email doesn't have to match.**
  - `EditProfile extends Filament\Auth\Pages\EditProfile`:
    - `form()` replaces `name` with `first_name`, `last_name`
    - The current-password field is visible only when `$user->hasPassword()` and (password filled or email changed)
    - Adds a "Linked accounts" section with one row per enabled sign-in integration: **Link** (url to `integrations.link`) when not linked, **Unlink** (deletes the rows for that provider) when linked **and** `hasPassword()`

- [ ] **Step 1: Write failing tests**:
  - `test_profile_saves_first_and_last_name`
  - `test_sso_only_user_sets_password_without_current_password_and_stays_logged_in` → after save, `password` is set and the next `get('/admin')` is OK
  - `test_link_callback_links_current_user_even_if_email_differs`
  - `test_link_callback_refuses_account_linked_to_another_user` → no new row, the other user's link is untouched, the current user is still logged in
  - `test_link_callback_refuses_wrong_tenant`
  - `test_link_routes_404_when_disabled` and `test_link_routes_require_login`
  - `test_unlink_hidden_for_user_without_password` and `test_unlink_removes_link`
- [ ] **Step 2:** Run them. Expect FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run the task tests plus the full suite. Expect PASS.
- [ ] **Step 5: Checkpoint.**

---

### Task 6: User management changes

**Files:**
- Modify: `app/Filament/Resources/Users/Schemas/UserForm.php`, `app/Filament/Resources/Users/Schemas/UserInfolist.php`, `app/Filament/Resources/Users/Pages/EditUser.php`
- Test: `tests/Feature/UserManagementTest.php` (extend)

**Interfaces:**
- Consumes: `User::socialiteUsers()`, `User::hasPassword()`.
- Produces:
  - Password field: `required` only on `create`; on edit a blank value isn't dehydrated (keeps the existing one)
  - Infolist entry "Linked to Microsoft" (yes/no) from `socialiteUsers()`
  - `EditUser` header action "Unlink Microsoft": visible when the acting user is a super admin, the record is linked, and the record `hasPassword()`

- [ ] **Step 1: Write failing tests**:
  - `test_edit_user_with_blank_password_keeps_password`
  - `test_edit_sso_only_user_without_password_succeeds`
  - `test_create_user_still_requires_password`
  - `test_super_admin_can_unlink_user_with_password`
  - `test_unlink_action_hidden_for_passwordless_user_and_for_non_super_admin`
- [ ] **Step 2:** Run them. Expect FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run the task tests plus the full suite. Expect PASS.
- [ ] **Step 5: Checkpoint.**

---

### Task 7: Setup docs

**Files:**
- Modify: `README.md` (repo root): a "Sign in with Microsoft 365" section under the feature table, plus "Integrations" in the editors' feature table

**Content (generic, no organisation names):**
1. Register a single-tenant app in Microsoft Entra.
2. Add both redirect URIs (Global Constraints) as Web platform URIs on `https://admin.<domain>`.
3. Add API permissions `openid`, `profile`, `email`, `User.Read` (delegated).
4. Create a client secret and note its expiry.
5. In the admin panel, go to **Settings → Integrations → Microsoft 365**. Enter the client ID, secret, expiry, tenant ID, and your email domains. Pick the default role and turn it on.
6. Rotating `APP_KEY` means re-entering the client secret.

- [ ] **Step 1:** Write the section.
- [ ] **Step 2:** Manual check against a real tenant (needs the user): with the app running locally, sign in from an allowed tenant, then from a personal Microsoft account (expect refusal), then link from the profile.
- [ ] **Step 3: Checkpoint.** The final full-suite run and a review of the whole branch.
