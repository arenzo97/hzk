# Portals Release 1 Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A second Filament panel at `portal.<domain>` where invited members see the sections they belong to (with an "under construction" placeholder) and a working Support section (Feedback and FAQ). HZK Admins manage sections, Portal Admins, feedback and FAQ from a new **Portal** group in admin, and portal-only users can never reach admin.

**Architecture:** Same Laravel app and database. A new `PortalPanelProvider` is bound to the portal host, and the admin panel is bound to the admin host. Portal data lives in `portal_*` tables and is reached through service classes in `App\Portal\…`. Access is checked by `User::canAccessPanel()` plus membership policies. HZK Admin rights stay with Shield.

**Tech Stack:** Laravel 12, Filament 4, Filament Shield (spatie/laravel-permission), filament-socialite, spatie/laravel-database-mail-templates, Pest (SQLite in memory), PostgreSQL, nginx in Docker Compose.

**Spec:** `docs/plans/2026-12-13-portals-design.md` (read it alongside this plan). Background only: `docs/plans/2026-12-13-portals-rota-design.md`.

## Global Constraints

- Terms, exactly as in the spec: **HZK Admin** (has a Shield role), **Portal Admin** (role `admin` in one section), **member**, **section**.
- Portal host: `${PORTAL_HOST_PREFIX:-portal}.${APP_DOMAIN}`. The backend reads it as `PORTAL_URL`. The admin host is the host of `APP_URL`.
- Membership roles: `member` | `admin`. Feedback status: `new` | `resolved`.
- Feedback limits: subject max **150**, message max **5000**, **5 per hour per user**.
- Invite links expire after **7 days** (`10080` minutes).
- Portal emails (**Portal invite**, **Added to a section**) can be reworded but **never switched off**.
- Non-members get **404, never 403**, for a section.
- Microsoft 365 sign-in on the portal **never creates accounts and never assigns roles**.
- Markdown (FAQ) is rendered with `html_input => 'escape'` and `allow_unsafe_links => false`.
- Admin panel colour stays Amber. The portal uses the Site settings accent.
- Backend tests: `docker compose exec -T backend php artisan test …` (run from the repo root). Ignore the host PHP.
- **No git writes.** Every task ends with a pause for the user to commit with their own message.
- README and docs stay generic ("Project Hezekiah"). No organisation names.
- Portal code is namespaced `App\Portal\…` (services), `App\Filament\Portal\…` (portal panel pages), and `portal_*` tables. Filament pages and resources call services for portal writes (spec: "Data ownership and external systems").

### Decisions made while planning (flag to the user at hand-off)

- **No compiled Filament theme.** The backend image has no Node or Vite build (`backend/Dockerfile`, no `public/build`). The portal's look comes from panel settings plus one plain CSS file at `backend/public/css/portal.css`, registered as a Filament asset (Task 12). A compiled theme can come later together with a Vite build step.
- **The portal policy ability is `viewInPortal`, not `view`.** `view` is already taken by Shield's admin-side `View:PortalSection`.
- **"Has a Shield role" includes `panel_user`.** Shield only auto-assigns `panel_user` through its `HasPanelShield` trait, which `User` doesn't use, so invited users never get it.
- **Resolving feedback uses `Update:PortalFeedback`.** There's no extra custom permission for it.
- **The dark accent colour isn't used.** Filament builds one palette from `accent_color` and handles dark mode itself.

## Review Focus

1. **Existing editors without a role are locked out of admin on deploy.** Expected: `php artisan portal:users-without-role` lists them so they can be fixed first. Tested in Task 3.
2. **Inviting an email that differs only by case from an existing account** (`Ana@Example.com` vs `ana@example.com`). Expected: the existing user is added and no duplicate is created. Tested in Task 6.
3. **An invite link opened after 7 days, or used twice.** Expected: a friendly "this link has expired" page, not a 500. Resend issues a working link. Tested in Task 6.
4. **A member removed (or their section deactivated) while signed in.** Expected: the next request to that section is a 404, and with no sections left the portal refuses them. Tested in Task 8.
5. **A Portal Admin tampering with Livewire calls** to manage another section's members (changing the slug or member id). Expected: 404 or 403 and nothing changes. Tested in Task 8.

---

### Task 1: Portal host and an empty portal panel

**Files:**
- Create: `backend/config/portal.php`, `backend/app/Portal/PortalHosts.php`, `backend/app/Providers/Filament/PortalPanelProvider.php`
- Modify: `backend/bootstrap/providers.php`, `backend/app/Providers/Filament/AdminPanelProvider.php`, `backend/phpunit.xml`, `docker-compose.yml`, `docker-compose.prod.yml`, `backend/docker/nginx/templates/default.conf.template`, `backend/docker/nginx/templates-https/default.conf.template`, `backend/docker/nginx/templates-prod/default.conf.template`
- Test: `backend/tests/Feature/Portal/PortalHostsTest.php`

**Interfaces:**
- Produces:
  - `config('portal.url')` = `env('PORTAL_URL', 'http://portal.localhost')`.
  - `App\Portal\PortalHosts::admin(): string` (host of `config('app.url')`) and `::portal(): string` (host of `config('portal.url')`).
  - Panel id `portal`, `->domain(PortalHosts::portal())`, `->path('')`, `->login(Login::class)`, `->profile(EditProfile::class, isSimple: false)`. Pages are discovered from `app/Filament/Portal/Pages` and resources from `app/Filament/Portal/Resources`. Same middleware stack as admin, including `ApplyIntegrationConfig`. `->topNavigation()`. `->pages([\Filament\Pages\Dashboard::class])` as a stand-in home until Task 8 replaces it.
  - The admin panel gains `->domain(PortalHosts::admin())` and a `Portal` navigation group between `Website` and `Settings`.

- [ ] **Step 1: Pin hosts for tests.** In `phpunit.xml` add `<env name="APP_URL" value="http://admin.hzk.test" force="true"/>` and `<env name="PORTAL_URL" value="http://portal.hzk.test" force="true"/>`.
- [ ] **Step 2: Write the failing tests**

```php
it('serves the portal login on the portal host', function () {
    $this->get('http://portal.hzk.test/login')->assertOk();
});
it('does not serve the admin panel on the portal host', function () {
    $this->get('http://portal.hzk.test/site-settings')->assertNotFound();
});
it('does not serve the portal on the admin host', function () {
    expect(route('filament.portal.auth.login'))->toStartWith('http://portal.hzk.test');
    $this->get('http://admin.hzk.test/login')->assertOk(); // admin's own login, unchanged
});
it('keeps api routes on any host', function () {
    $this->getJson('http://web/api/settings')->assertOk();
});
```

- [ ] **Step 3: Run it and check it fails.** Run `docker compose exec -T backend php artisan test tests/Feature/Portal/PortalHostsTest.php`. Expected: FAIL (route `filament.portal.auth.login` is not defined).
- [ ] **Step 4: Implement the config, `PortalHosts`, `PortalPanelProvider`, the admin `->domain()` and the provider registration.**
- [ ] **Step 5: Wire up the infrastructure.**
  - Compose: on `x-laravel`, `PORTAL_URL: ${LOCAL_SCHEME:-http}://${PORTAL_HOST_PREFIX:-portal}.${APP_DOMAIN:-hzk.test}`. In prod: `PORTAL_URL: https://${PORTAL_HOST_PREFIX:-portal}.${APP_DOMAIN:?set APP_DOMAIN}`.
  - The `web` service gets `PORTAL_HOST_PREFIX: ${PORTAL_HOST_PREFIX:-portal}`, and `NGINX_ENVSUBST_FILTER` becomes `^(APP_DOMAIN|PORTAL_HOST_PREFIX)$$`.
  - In all three nginx templates, add `${PORTAL_HOST_PREFIX}.${APP_DOMAIN}` to the Laravel `server_name`, and update the header comment ("exact names beat the wildcard").
- [ ] **Step 6: Run the full suite.** Run `docker compose exec -T backend php artisan test`. Expected: all pass, including `AdminRootTest` and `SuperAdminTest`.
- [ ] **Step 7: Check it manually.** Add `portal.hzk.test` to `/etc/hosts` (and to the local mkcert certificate if using HTTPS), then `docker compose up -d web backend`. `http://portal.hzk.test/login` shows a login page.
- [ ] **Step 8: Pause for the user to commit.**

### Task 2: Sections and membership data

**Files:**
- Create: `backend/database/migrations/2026_12_13_100000_create_portal_sections_table.php`, `…_100001_create_portal_section_user_table.php`, `backend/app/Enums/PortalRole.php`, `backend/app/Models/PortalSection.php`, `backend/app/Models/PortalMembership.php` (pivot), `backend/database/factories/PortalSectionFactory.php`
- Modify: `backend/app/Models/User.php`
- Test: `backend/tests/Feature/Portal/PortalSectionModelTest.php`

**Interfaces:**
- Produces:
  - `portal_sections` and `portal_section_user` with exactly the columns in the spec's "Data" section. Unique (`portal_section_id`, `user_id`), with cascades on delete. `invited_by` is a nullable FK to `users`, nulled on delete.
  - `enum PortalRole: string { case Member = 'member'; case Admin = 'admin'; }`
  - `PortalSection`: fillable `name, slug, description, icon, sort, is_active`. `members(): BelongsToMany` (`->using(PortalMembership::class)->withPivot('role','invited_by')->withTimestamps()`). `admins(): BelongsToMany` (members where role is admin). `scopeActive()`. Ordered by `sort` then `id` via `scopeOrdered()`.
  - `PortalMembership` pivot casts `role` to `PortalRole`.
  - `User::portalSections(): BelongsToMany` and `User::portalRoleIn(PortalSection $section): ?PortalRole`.

- [ ] **Step 1: Write the failing tests.** Cover:
  - A user added with role `admin` is returned by `$section->admins` and has `portalRoleIn($section) === PortalRole::Admin`.
  - A non-member gets `portalRoleIn() === null`.
  - Adding the same user twice throws a `UniqueConstraintViolationException`.
  - Deleting a section removes its memberships.
  - `PortalSection::active()->ordered()` returns active sections by `sort` then `id`.
- [ ] **Step 2: Run them and check they fail.** Run `docker compose exec -T backend php artisan test tests/Feature/Portal/PortalSectionModelTest.php`. Expected: FAIL (class `PortalSection` not found).
- [ ] **Step 3: Implement the migrations, enum, models, factory and `User` relations.**
- [ ] **Step 4: Run them and check they pass.**
- [ ] **Step 5: Pause for the user to commit.**

### Task 3: Who can enter which panel

**Files:**
- Create: `backend/app/Console/Commands/UsersWithoutRole.php`
- Modify: `backend/app/Models/User.php` (`canAccessPanel`, `hasHzkRole`), `backend/app/Filament/Resources/Users/Schemas/UserForm.php` (roles `->required()`), `backend/tests/Feature/SuperAdminTest.php` (`still denies users without a role` now expects the admin panel to refuse them outright)
- Test: `backend/tests/Feature/Portal/PanelAccessTest.php`, `backend/tests/Feature/UserManagementTest.php`

**Interfaces:**
- Consumes: `PortalSection`, `User::portalSections()` (Task 2).
- Produces:
  - `User::hasHzkRole(): bool`, which is `$this->roles()->exists()`.
  - `canAccessPanel`: `admin` passes when `hasHzkRole()`. `portal` passes when the user belongs to at least one active section **or** `$this->can('ViewAll:PortalSection')` (the permission is created in Task 4; until then only `super_admin` passes through Gate::before).
  - Artisan `portal:users-without-role` prints a table of `id, email, name` for users with no role, or "Every user has a role." when there are none.

- [ ] **Step 1: Write the failing tests** (use `Filament::setCurrentPanel()` and the hosts from Task 1):
  - A user with no role and no sections is refused by both panels (redirected away or 403).
  - A user with no role who is a member of an active section gets into the portal (`http://portal.hzk.test/` returns 200) but not admin (403).
  - A member of an **inactive** section only is refused by the portal.
  - A user with any Shield role gets into admin. With no membership they're refused by the portal. As `super_admin` they get into both.
  - `UserForm` rejects create/update with no roles (`assertHasFormErrors(['roles' => 'required'])`).
  - The command lists role-less users and prints "Every user has a role." when none.
- [ ] **Step 2: Run them and check they fail.**
- [ ] **Step 3: Implement it.**
- [ ] **Step 4: Run the whole suite.** Earlier tests that sign in a role-less user to admin must be updated deliberately: give them a role, or assert they're refused. Expected: all pass.
- [ ] **Step 5: Pause for the user to commit.**

### Task 4: Section policy, "view all" permission and section directory

**Files:**
- Create: `backend/app/Policies/PortalSectionPolicy.php`, `backend/app/Portal/Sections/SectionDirectory.php`
- Modify: `backend/config/filament-shield.php` (`resources.manage`: add `PortalSectionResource::class => ['viewAll']`. Add the use statement once the class exists in Task 7, and use the class-string literal until then.)
- Test: `backend/tests/Feature/Portal/PortalSectionPolicyTest.php`, `backend/tests/Feature/Portal/SectionDirectoryTest.php`

**Interfaces:**
- Consumes: Task 2 models.
- Produces:
  - `PortalSectionPolicy`:
    - Admin side: `viewAny`, `view`, `create`, `update`, `delete`, `deleteAny` check `{Ability}:PortalSection`.
    - `viewAll(User)` checks `ViewAll:PortalSection`.
    - Portal side: `viewInPortal(User, PortalSection)` is (member and active) or `viewAll`. `manageMembers(User, PortalSection)` is `portalRoleIn() === PortalRole::Admin` and active. `viewAll` never grants `manageMembers`.
  - `SectionDirectory::visibleTo(User $user): Collection<PortalSection>`. Members get their active sections, ordered. `viewAll` holders get every section, ordered, inactive included.
  - `SectionDirectory::findForUser(User $user, string $slug): PortalSection` throws `NotFoundHttpException` (404) unless `viewInPortal` passes.

- [ ] **Step 1: Write the failing tests.** Use a table of cases (member / Portal Admin / non-member / inactive section / `viewAll` holder that isn't a member / `viewAll` holder who is a Portal Admin) and assert both abilities for each. For `SectionDirectory`: the visible lists match, and `findForUser` throws 404 for a non-member, for an inactive section (member without `viewAll`), and for an unknown slug.
- [ ] **Step 2: Run them and check they fail.**
- [ ] **Step 3: Implement it.** Laravel auto-discovers the policy from the model name.
- [ ] **Step 4: Run them and check they pass.**
- [ ] **Step 5: Pause for the user to commit.**

### Task 5: Microsoft 365 sign-in on the portal

**Files:**
- Modify: `backend/app/Providers/Filament/PortalPanelProvider.php` (socialite plugin), `backend/app/Http/Middleware/ApplyIntegrationConfig.php`, the place(s) that list redirect URIs (find them with `grep -rn "oauth.callback" backend/app`; at least `IntegrationSetup` and `IntegrationView`)
- Test: `backend/tests/Feature/Portal/PortalSignInTest.php`, plus extend `backend/tests/Feature/Integrations/IntegrationSetupTest.php`

**Interfaces:**
- Consumes: `SignInAccounts::resolve`, `SignInGate::check` (unchanged).
- Produces:
  - The portal's `FilamentSocialitePlugin` uses the same providers, slug `auth`, `authorizeUserUsing` and `resolveUserUsing` as admin, but `->registration(false)` and no `createUserUsing`. Extract the shared provider list from `AdminPanelProvider::socialitePlugin()` into `App\Integrations\SignIn\SocialitePluginFactory::make(bool $mayRegister): FilamentSocialitePlugin`, used by both panels.
  - `ApplyIntegrationConfig` builds the redirect URL from the **current** panel: `route('socialite.filament.'.(Filament::getCurrentPanel()?->getId() ?? 'admin').'.oauth.callback', …)`.
  - The integration pages list the portal redirect URI `https://<portal host>/auth/oauth/callback/microsoft` next to the admin ones.

- [ ] **Step 1: Write the failing tests.** Mock Socialite the way `MicrosoftSignInTest` does. Cover:
  - On the portal callback, an unknown email does **not** create a user, even with auto-register on and a default role set.
  - A known invited user is signed in with no role assigned.
  - The redirect URL in `config('services.microsoft.redirect')` on a portal request uses the portal host.
  - Admin behaviour is unchanged (the existing tests still pass).
  - The setup page shows the portal redirect URI.
- [ ] **Step 2: Run them and check they fail.**
- [ ] **Step 3: Implement it.**
- [ ] **Step 4: Run the integrations tests and the new test.** Expected: all pass.
- [ ] **Step 5: Pause for the user to commit.**

### Task 6: Invites, membership changes and portal emails

**Files:**
- Create:
  - `backend/app/Portal/Sections/SectionMembers.php`, `backend/app/Portal/Sections/InviteResult.php`, `backend/app/Portal/Sections/LastAdminException.php`
  - `backend/app/Mail/PortalInviteMail.php`, `backend/app/Mail/PortalAddedMail.php`
  - `backend/app/Notifications/PortalInviteNotification.php`, `backend/app/Notifications/PortalAddedNotification.php`
  - `backend/app/Filament/Portal/Pages/Auth/AcceptInvite.php` (plus its view, if a Filament simple page needs one)
- Modify: `backend/config/auth.php` (broker `invites`: provider `users`, table `password_reset_tokens`, `expire` 10080, `throttle` 60), `backend/app/Providers/Filament/PortalPanelProvider.php` (`->passwordReset()`, and the guest route `invite/{token}` → `AcceptInvite`)
- Test: `backend/tests/Feature/Portal/SectionMembersTest.php`, `backend/tests/Feature/Portal/AcceptInviteTest.php`, `backend/tests/Feature/Portal/PortalMailTest.php`

**Interfaces:**
- Consumes: Task 2 models and `PortalRole`.
- Produces:
  - `enum InviteResult { case Invited; case Added; case AlreadyMember; }`
  - `SectionMembers::invite(PortalSection $section, string $email, ?string $firstName, ?string $lastName, PortalRole $role, User $invitedBy): InviteResult`
    - Email is matched case-insensitively and stored lower-cased.
    - A new user is created with no password and no role, then gets `PortalInviteNotification`.
    - An existing user gets `PortalAddedNotification`.
    - An existing member changes nothing.
    - First and last name are required only when the email is new (`InvalidArgumentException` otherwise).
  - `SectionMembers::changeRole(PortalSection $section, User $member, PortalRole $role, User $actor, bool $asHzkAdmin = false): void`
  - `SectionMembers::remove(PortalSection $section, User $member, User $actor, bool $asHzkAdmin = false): void`
  - Both throw `LastAdminException` when `! $asHzkAdmin`, `$actor->is($member)`, and the member is the section's last admin.
  - `SectionMembers::resendInvite(PortalSection $section, User $member): void` re-sends `PortalInviteNotification` with a fresh `invites` token. Only allowed while `isPending($member)`.
  - `SectionMembers::isPending(User $user): bool` is `$user->last_login_at === null && ! $user->hasPassword()`.
  - Mailables follow the `NewUserMail` pattern (`TemplateMailable`, `MailTemplate::findOrCreateFor`, same HTML layout):
    - `PortalInviteMail::PLACEHOLDERS = ['first_name', 'section_name', 'invited_by', 'portal_url', 'set_password_url', 'site_name']`
    - `PortalAddedMail::PLACEHOLDERS = ['first_name', 'section_name', 'portal_url', 'site_name']`
    - The default copy says what the portal is and, for invites, that the link lasts 7 days.
  - Notifications are queued with `afterCommit()` and **ignore** `MailTemplate::isEnabled()` (always sent).
  - `AcceptInvite` at `http://<portal host>/invite/{token}?email=…`:
    - A form with password and confirmation (Filament password rules).
    - On success it resets via `Password::broker('invites')`, signs the user in and redirects to the portal home.
    - An invalid or expired token shows "This invite link has expired. Ask the person who invited you to send a new one." with no form.

- [ ] **Step 1: Write the failing tests.** Use `Notification::fake()` and `Mail::fake()`. Cover:
  - An invite for a new email creates a role-less user and sends `PortalInviteNotification`.
  - `Ana@Example.com` when `ana@example.com` exists adds the existing user (`InviteResult::Added`), sends `PortalAddedNotification`, and leaves the user count unchanged.
  - Inviting an existing member returns `AlreadyMember` and sends nothing.
  - An invite is still sent with the template's `enabled` setting false.
  - A Portal Admin removing or demoting themselves as the last admin throws `LastAdminException`. The same with `$asHzkAdmin = true` succeeds.
  - `resendInvite` issues a new token, and the old token no longer works.
  - `AcceptInvite`: a valid token sets the password and signs in. The token is single-use (a second visit shows the expired message). After `travel(7)->days()->addMinute()` the link shows the expired message with status 200.
  - Mail rendering: placeholders are filled and HTML-escaped (a first name `<b>x</b>` appears escaped).
- [ ] **Step 2: Run them and check they fail.**
- [ ] **Step 3: Implement it.**
- [ ] **Step 4: Run them and check they pass.**
- [ ] **Step 5: Pause for the user to commit.**

### Task 7: Admin → Portal → Sections

**Files:**
- Create:
  - `backend/app/Filament/Resources/PortalSections/PortalSectionResource.php` (`navigationGroup` `Portal`, icon `heroicon-o-rectangle-group`)
  - `Pages/ListPortalSections.php`, `Pages/CreatePortalSection.php`, `Pages/EditPortalSection.php`
  - `Schemas/PortalSectionForm.php`, `Tables/PortalSectionsTable.php`
  - `RelationManagers/MembersRelationManager.php`
- Modify: `backend/config/filament-shield.php` (switch to the `use` import)
- Test: `backend/tests/Feature/Portal/Admin/PortalSectionResourceTest.php`

**Interfaces:**
- Consumes: `PortalSectionPolicy` (Task 4), `SectionMembers` (Task 6), the `Heroicons` search and option label as in `PageResource.php:250-256`, and the `App\Rules\Heroicon` rule.
- Produces:
  - Form fields: name (required), slug (required, unique, auto from name on create), description, icon (optional), active toggle.
  - The table can be reordered on `sort`. Columns: name, member count, Portal Admins (names), active.
  - `MembersRelationManager` columns: name, email, role, status (**Invited** when `SectionMembers::isPending`), date joined. Actions:
    - **Invite or add**: email, first name, last name, role. Calls `invite()` with `invitedBy: auth()->user()` and notifies the result.
    - **Change role**: `changeRole(..., asHzkAdmin: true)`.
    - **Remove**: `remove(..., asHzkAdmin: true)`.
    - **Resend invite**: visible only while pending.
  - Every action is gated by `Update:PortalSection`.

- [ ] **Step 1: Write the failing tests** (Livewire, in the style of `UserManagementTest`). Cover:
  - `super_admin` can create a section and the slug is auto-filled.
  - A duplicate slug is rejected.
  - An editor role without `ViewAny:PortalSection` gets 403 on the list.
  - The relation manager's invite creates a membership and sends the invite (fake notifications).
  - Change role and remove work, including removing the last admin (allowed here).
  - Resend is hidden for a member who has signed in.
- [ ] **Step 2: Run them and check they fail.**
- [ ] **Step 3: Implement it.**
- [ ] **Step 4: Run them and check they pass.** Then run `docker compose exec -T backend php artisan shield:generate --all --panel=admin --option=policies_and_permissions` and confirm `ViewAll:PortalSection` shows up on the Roles screen.
- [ ] **Step 5: Pause for the user to commit.**

### Task 8: Portal home, section pages, navigation and the Members screen

**Files:**
- Create:
  - `backend/app/Filament/Portal/Pages/Home.php` (the panel's dashboard, title "Welcome, {first name}")
  - `backend/app/Filament/Portal/Pages/SectionPage.php` (route `sections/{slug}`)
  - `backend/app/Filament/Portal/Pages/SectionMembersPage.php` (route `sections/{slug}/members`)
  - `backend/app/Portal/PortalNavigation.php`
  - Their Blade views under `backend/resources/views/filament/portal/`
- Modify: `backend/app/Providers/Filament/PortalPanelProvider.php` (`->navigation(fn (NavigationBuilder $b) => PortalNavigation::build($b))`)
- Test: `backend/tests/Feature/Portal/PortalPagesTest.php`

**Interfaces:**
- Consumes: `SectionDirectory` (Task 4), `SectionMembers` (Task 6), `PortalSectionPolicy::manageMembers`.
- Produces:
  - `PortalNavigation::build(NavigationBuilder $builder): NavigationBuilder` with items **Home**, then one item per `SectionDirectory::visibleTo()` section (its icon, or `heroicon-o-squares-2x2`), (Task 9 appends **Support** last).
    - Badge **Admin** where `manageMembers` passes.
    - Badge **Viewing** for `viewAll` holders on sections they aren't a member of.
    - Badge **Inactive** on inactive sections.
  - `Home` replaces the stand-in `Dashboard` from Task 1. It shows a card per visible section (name, description, icon, link). Task 9 adds the Support card.
  - `SectionPage`: resolves the section with `SectionDirectory::findForUser` (so non-members get 404). Shows the name and description, then the exact text **"This application is under construction."** It links to Members when `manageMembers` passes.
  - `SectionMembersPage`: `abort_unless(manageMembers, 404)`. It's a Filament table of the section's members with the same actions as Task 7, but calling `SectionMembers` with `asHzkAdmin: false`. The Invite form never shows a role picker for Shield roles (portal roles only).

- [ ] **Step 1: Write the failing tests.** Cover:
  - A member sees only their sections in the navigation (assert the names they should and shouldn't see).
  - A section page shows the placeholder text.
  - A non-member gets 404 on both `/sections/{slug}` and `/sections/{slug}/members`.
  - An ordinary member gets 404 on `/members`.
  - A Portal Admin of section A calling the Members page's Livewire actions with a member id from section B changes nothing and fails (404 or 403).
  - A member removed mid-session gets 404 on the next request.
  - After removal from their last section, the portal refuses them.
  - A `viewAll` holder sees every section with a "Viewing" badge and gets 404 on `/members` of a section they don't administer.
  - A Portal Admin can't remove themselves as the last admin (a friendly error, and nothing changes).
- [ ] **Step 2: Run them and check they fail.**
- [ ] **Step 3: Implement it.**
- [ ] **Step 4: Run them and check they pass.**
- [ ] **Step 5: Pause for the user to commit.**

### Task 9: Support → Feedback (portal form and admin inbox)

**Files:**
- Create:
  - `backend/database/migrations/2026_12_13_100002_create_portal_feedback_table.php`
  - `backend/app/Enums/FeedbackStatus.php`, `backend/app/Models/PortalFeedback.php`
  - `backend/app/Portal/Support/FeedbackInbox.php`
  - `backend/app/Policies/PortalFeedbackPolicy.php`
  - `backend/app/Filament/Portal/Pages/Support.php` (route `support`, tabs **Feedback** and **FAQ**; the FAQ tab is an empty state until Task 10)
  - `backend/app/Filament/Resources/PortalFeedback/PortalFeedbackResource.php` with `Pages/ListPortalFeedback.php` and `Pages/ViewPortalFeedback.php`
- Test: `backend/tests/Feature/Portal/FeedbackTest.php`

**Interfaces:**
- Produces:
  - Table `portal_feedback` as in the spec.
  - `enum FeedbackStatus: string { case New = 'new'; case Resolved = 'resolved'; }`
  - `FeedbackInbox::submit(User $user, string $subject, string $message): PortalFeedback` throws `TooManyRequestsHttpException` past 5 per hour (`RateLimiter` key `portal-feedback:{user id}`).
  - `FeedbackInbox::resolve(PortalFeedback $feedback, User $by): void` and `FeedbackInbox::reopen(PortalFeedback $feedback): void`.
  - The policy uses Shield abilities `ViewAny`, `View`, `Update` (resolve and reopen) and `Delete` on `PortalFeedback`. There is no create or edit in admin.
  - Admin resource: navigation group `Portal`, newest first, status filter, a navigation badge with the count of `new`, and **Mark resolved** / **Reopen** actions on view.
  - The portal Feedback tab: subject and message. On success it shows the notification "Thanks, we've received your feedback" and clears the form.

- [ ] **Step 1: Write the failing tests.** Cover:
  - A submission is saved with the user and status `new`.
  - A 151-character subject is rejected, as is a 5001-character message.
  - The 6th submission within an hour is refused with a friendly message, and a submission after `travel(61)->minutes()` works.
  - Admin: the list shows the newest first, the filter works, the badge counts `new`, and resolve then reopen updates `resolved_at` and `resolved_by`.
  - A role without `ViewAny:PortalFeedback` gets 403.
  - No edit page exists.
  - A user with no sections and no `viewAll` can't reach `/support` (they're refused by the portal, per Task 3).
- [ ] **Step 2: Run them and check they fail.**
- [ ] **Step 3: Implement it.** Add **Support** as the last item in `PortalNavigation::build()` and a Support card on `Home`, both linking to `Support::getUrl()`.
- [ ] **Step 4: Run them and check they pass.**
- [ ] **Step 5: Pause for the user to commit.**

### Task 10: Support → FAQ (admin topics, portal tab, seeded topics)

**Files:**
- Create:
  - `backend/database/migrations/2026_12_13_100003_create_portal_faq_topics_table.php`
  - `backend/database/migrations/2026_12_13_100004_seed_portal_faq_topics.php`
  - `backend/app/Models/PortalFaqTopic.php`, `backend/app/Support/SafeMarkdown.php`
  - `backend/app/Filament/Resources/PortalFaqTopics/PortalFaqTopicResource.php` (with its List, Create and Edit pages)
- Modify: `backend/app/Integrations/SignIn/SignInForm.php` (`markdown()` uses `SafeMarkdown::toHtml`), `backend/app/Filament/Portal/Pages/Support.php`
- Test: `backend/tests/Feature/Portal/FaqTest.php`

**Interfaces:**
- Produces:
  - `SafeMarkdown::toHtml(string $markdown): string` is `Str::markdown` with `html_input => 'escape'` and `allow_unsafe_links => false`.
  - `PortalFaqTopic`: fillable `title, body, sort, is_published`, with `scopePublished()` and `scopeOrdered()`.
  - The seed migration inserts the **nine** topics from the spec's "First FAQ topics (seeded)", verbatim (titles and bodies), with `sort` 1–9 and published. It only runs when `portal_faq_topics` is empty. `down()` does nothing.
  - Admin resource: navigation group `Portal`. Fields: title (required, max 200), body (`MarkdownEditor`, required), published toggle. Reorderable on `sort`.
  - Portal FAQ tab: published topics in order, as collapsible sections. Each body is rendered with `SafeMarkdown`.

- [ ] **Step 1: Write the failing tests.** Cover:
  - After migrating, there are 9 topics, and the first title is "What is the portal?".
  - Re-running the seed migration's `up()` on a non-empty table adds nothing.
  - An unpublished topic isn't shown in the portal.
  - The order follows `sort`.
  - A body containing `<script>alert(1)</script>` and `[x](javascript:alert(1))` renders escaped, with no `javascript:` href.
  - Admin CRUD is gated by `ViewAny:PortalFaqTopic` and friends.
- [ ] **Step 2: Run them and check they fail.**
- [ ] **Step 3: Implement it.**
- [ ] **Step 4: Run them and check they pass.** Also run `tests/Feature/Integrations/IntegrationInstructionsTest.php` to confirm the `SignInForm::markdown` refactor didn't change its output.
- [ ] **Step 5: Pause for the user to commit.**

### Task 11: Admin → Portal → Email settings

**Files:**
- Create: `backend/app/Filament/Pages/PortalEmailSettings.php`
- Test: `backend/tests/Feature/Portal/Admin/PortalEmailSettingsTest.php`

**Interfaces:**
- Consumes: `PortalInviteMail`, `PortalAddedMail` (Task 6). This mirrors `UserSettings` (the subject and body editor with merge tags, `placeholderRule`, and "Send me a preview"), but has **no** "Send this email" toggle, password sentence or "Also send to".
- Produces: a page in navigation group `Portal`, titled "Email settings", with one section per email. Access needs Shield's page permission (`View:PortalEmailSettings`).

- [ ] **Step 1: Write the failing tests.** Cover:
  - Saving the subject and body updates the `MailTemplate` row.
  - An unknown placeholder `{{ nope }}` is rejected.
  - There's no enabled toggle in the form.
  - A role without the page permission gets 403.
  - The preview sends to the current user.
- [ ] **Step 2: Run them and check they fail.**
- [ ] **Step 3: Implement it.** If `UserSettings::placeholderRule` is private, make it a shared static helper rather than copying it.
- [ ] **Step 4: Run them and check they pass.**
- [ ] **Step 5: Pause for the user to commit.**

### Task 12: Portal look and feel

**Files:**
- Create: `backend/app/Portal/PortalBranding.php`, `backend/public/css/portal.css`
- Modify: `backend/app/Providers/Filament/PortalPanelProvider.php`, `backend/app/Support/AdminFavicon.php` (only if a plain-favicon URL helper is needed)
- Test: `backend/tests/Feature/Portal/PortalBrandingTest.php`

**Interfaces:**
- Produces:
  - `PortalBranding::primaryColor(): string` returns `SiteSetting::current()->accent_color ?: SiteSetting::DEFAULT_ACCENT_COLOR`.
  - Panel config:
    - `->colors(['primary' => Color::hex(PortalBranding::primaryColor())])`, resolved lazily with a closure so Site settings changes apply without a restart.
    - `->brandName` and `->brandLogo` from Site settings (the logo asset URL, falling back to the name).
    - `->favicon` set to the plain site favicon (no gear badge).
    - `->topNavigation()` and `->maxContentWidth(Width::SevenExtraLarge)`.
  - `portal.css`, registered with `FilamentAsset::register([Css::make('portal', asset('css/portal.css'))], package: 'portal')` and loaded only in the portal panel (`->assets([...])` on the panel if available, otherwise a `PanelsRenderHook::HEAD_END` style link for the portal only):
    - Headings (`.fi-header-heading`, `.fi-section-header-heading`, `.fi-simple-header-heading`) use `'Playfair Display', serif`, loaded from `https://fonts.bunny.net/css?family=playfair-display:600,700` via `PanelsRenderHook::HEAD_END`.
    - Card styling for the Home grid.
  - The login page (simple layout) shows the same brand and colours.

- [ ] **Step 1: Write the failing tests.**
  - `primaryColor()` returns the stored accent, and falls back to the default when it's empty.
  - The portal login HTML contains the site name and `css/portal.css`.
  - The admin login HTML contains neither `portal.css` nor the Playfair font link.
- [ ] **Step 2: Run them and check they fail.**
- [ ] **Step 3: Implement it.**
- [ ] **Step 4: Run them and check they pass.**
- [ ] **Step 5: Check it manually.** Sign in to `http://portal.hzk.test` as a member and take screenshots of Home, a section page and Support (light and dark). **Show them to the user before polishing further** (the spec requires this).
- [ ] **Step 6: Pause for the user to commit.**

### Task 13: Docs and deployment notes

**Files:**
- Modify: `README.md`, `docs/aws/domain-and-wildcards.md`, `docs/aws/upgrade.md`

- [ ] **Step 1: Update the README.**
  - "What it does": a **Portal** row for editors, and a "For members (portal at `portal.<domain>`)" block.
  - Architecture diagram: the portal host goes to Laravel.
  - Microsoft 365 redirect-URI table: add the portal row `https://portal.<domain>/auth/oauth/callback/microsoft`.
  - New "Portal" section covering:
    - `PORTAL_HOST_PREFIX`.
    - The invite-only accounts.
    - The **"Before upgrading"** step `docker compose exec backend php artisan portal:users-without-role` (give every listed editor a role first).
    - `shield:generate` to create the new permissions.
  - Roadmap: add app links, forum and rota.
  - Keep the wording generic.
- [ ] **Step 2: Update the AWS docs.**
  - DNS table: a `portal` A record.
  - Certificate commands: add `-d portal.<domain>` to the first issue, and note that an existing cert must be re-issued with `--expand`.
  - Upgrade runbook: run `portal:users-without-role` before switching, then `migrate` and `shield:generate`.
- [ ] **Step 3: Run the full suite one last time.** Run `docker compose exec -T backend php artisan test`. Expected: all pass.
- [ ] **Step 4: Pause for the user to commit.**
