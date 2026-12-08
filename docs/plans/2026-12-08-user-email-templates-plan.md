# Editable "New user added" email: implementation plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Staff with permission edit the "New user added" email on a **Users | User settings** tab; it is sent, queued, to every new user (plus optional role copies) when an account is created.

**Architecture:**
- Templates live in `spatie/laravel-database-mail-templates`' `mail_templates` table, read through our `App\Models\MailTemplate`. That model converts Filament merge-tag spans to Mustache `{{ }}`, which the package fills and escapes.
- A queued, encrypted `NewUserNotification` returns the template mailable from `toMail()`. `NewUserNotifier` dispatches it after commit from the create page and from Microsoft auto-registration.
- A new `queue` container runs the worker.

**Tech Stack:** Laravel 12, Filament 4, Filament Shield, `spatie/laravel-database-mail-templates` ^3.7 (Mustache), Laravel Notifications and database queue, PHPUnit 11.

**Spec:** `docs/plans/2026-12-07-user-email-templates-design.md`

## Global Constraints

- Run tests from the repo root: `docker compose exec -T backend php artisan test --filter=<Name>`.
- Placeholders, exactly: `first_name`, `last_name`, `email`, `password`, `site_name`, `sign_in_url`, `roles`.
- The password is never written to `users`, logs, or role copies. It is only ever in the encrypted queued job.
- Notification queue settings: `$tries = 3`, `backoff()` = `[60, 300]`, `afterCommit()`.
- Worker command: `php artisan queue:work --sleep=10 --tries=3 --max-time=3600 --max-jobs=500`. In production: `restart: unless-stopped`, `mem_limit: 128m`.
- Permission name: `ManageSettings:User`.
- Subject max 200 characters. Rich editor has no file attachments.
- Docs are generic ("Project Hezekiah"): no organisation names or domains.
- No commits by the agent. Each task ends by stopping for the user to commit.

## Review Focus

1. **A name or value containing HTML or Mustache** (`<b>Sam</b>`, `{{ password }}` typed as a first name) must arrive escaped and must not expand. Test in Task 1.
2. **A role member who is also the new user, or in two selected roles,** gets exactly one email, and only the new user's copy has the password. Test in Task 2.
3. **Creation rolled back after the notifier is called** must send nothing. Test in Task 2 (`afterCommit`).
4. **No template row yet** (a fresh install, migration just run): creating a user must still send the default copy, not throw `MissingMailTemplate`. Test in Task 1.
5. **Template disabled, or "Also send to" pointing at a deleted role:** nothing sent, or only the new user's email, with no error. Test in Task 2.

---

### Task 1: Template storage and rendering

**Files:**
- Modify: `backend/composer.json`, `composer.lock` (`spatie/laravel-database-mail-templates:^3.7`)
- Create: `backend/database/migrations/2026_12_08_100000_create_mail_templates_table.php` (the package's table: `id`, `mailable` string, `subject` string nullable, `html_template` longText, `text_template` longText nullable, `settings` json nullable, timestamps). Copy it from the package's migration stub and add `settings`. Don't use `vendor:publish`, so the filename date is ours.
- Create: `backend/app/Models/MailTemplate.php`
- Create: `backend/app/Mail/NewUserMail.php`
- Test: `backend/tests/Feature/Mail/NewUserMailTest.php`

**Interfaces:**
- Produces:
  - `App\Models\MailTemplate extends Spatie\MailTemplates\Models\MailTemplate`, with `settings` cast to array and:
    - `static forMailable(string $class): self`: firstOrCreate with the default copy, e.g. `MailTemplate::forMailable(NewUserMail::class)`.
    - `isEnabled(): bool`, with default true.
    - `alsoSendToRoleIds(): array<int>`.
    - `getHtmlTemplate()` overridden to turn merge-tag spans into Mustache.
  - `App\Mail\NewUserMail extends TemplateMailable`:
    - `protected static $templateModelClass = MailTemplate::class`.
    - Public string props: `$first_name`, `$last_name`, `$email`, `$password`, `$site_name`, `$sign_in_url`, `$roles`.
    - `__construct(User $newUser, ?string $password = null)`.
    - `const PLACEHOLDERS = ['first_name','last_name','email','password','site_name','sign_in_url','roles']`.
    - `static defaultSubject(): string`, `static defaultBody(): string`: the spec §7 copy.
    - `getHtmlLayout(): string`: a minimal inline-styled layout containing `{{{ body }}}` and the site name.

- [ ] **Step 1: Install the package**
  Run: `docker compose exec -T backend composer require spatie/laravel-database-mail-templates:^3.7`
  Expected: installs 3.7.x and `mustache/mustache`.

- [ ] **Step 2: Write the failing tests** (`NewUserMailTest`, `RefreshDatabase`):
  - `test_renders_merge_tags_and_values`:
    - Set the template body to `<p>Hi <span data-type="mergeTag" data-id="first_name">first_name</span> (<span data-type="mergeTag" data-id="email">email</span>)</p>` and the subject to `Welcome to {{ site_name }}`.
    - For user Sam Smith / sam@example.com, `(new NewUserMail($user))->render()` contains `Hi Sam (sam@example.com)`, and `->build()`'s subject is `Welcome to <site name>`.
  - `test_unknown_merge_tag_is_dropped`: a span with `data-id="secret"` renders as nothing.
  - `test_values_are_escaped_and_not_expanded`: first name `<b>{{ password }}</b>`, password `pw-123` → the output contains `&lt;b&gt;{{ password }}&lt;/b&gt;` and does not contain `pw-123` inside the name.
  - `test_password_section_disappears_when_empty`: the default body with `password = null` has no "this password" sentence. With `'pw-123'` it contains `pw-123`.
  - `test_default_template_is_created_when_missing`: no rows → rendering works and one row exists with `NewUserMail::defaultSubject()`.
  - `test_placeholders_match_public_properties`: `NewUserMail::getVariables()` sorted equals `NewUserMail::PLACEHOLDERS` sorted.
  - `test_has_a_plain_text_part`: the built message's text part equals the HTML with tags stripped and is non-empty. Override `buildView()` to add `text` when the template has no `text_template`.
  - `test_sign_in_url_and_roles`: `sign_in_url` = `filament()->getPanel('admin')->getLoginUrl()`, and roles are comma-separated names.

- [ ] **Step 3: Run them to see them fail**
  Run: `docker compose exec -T backend php artisan test --filter=NewUserMailTest`
  Expected: FAIL (classes missing).

- [ ] **Step 4: Implement** the migration, `MailTemplate` and `NewUserMail` per Interfaces.
  - `site_name` = `SiteSetting::current()->site_name ?: config('app.name')`.
  - `resolveTemplateModel()` uses `MailTemplate::forMailable(static::class)`.
  - Merge-tag conversion: a regex on `<span[^>]*data-type="mergeTag"[^>]*data-id="([a-z_]+)"[^>]*>.*?</span>` → `{{ $1 }}` when `$1` is in `PLACEHOLDERS`, else `''`.
  - The default body uses literal Mustache text (`{{ first_name }}`, `{{#password}}…{{/password}}`) as in the spec §7.

- [ ] **Step 5: Run the tests, then the full suite**
  Run: `docker compose exec -T backend php artisan test --filter=NewUserMailTest`, then `docker compose exec -T backend php artisan test`.
  Expected: PASS.

- [ ] **Step 6: Stop for the user to commit**

---

### Task 2: Queued notification and notifier

**Files:**
- Create: `backend/app/Notifications/NewUserNotification.php`
- Create: `backend/app/Notifications/NewUserNotifier.php`
- Test: `backend/tests/Feature/Notifications/NewUserNotificationTest.php`

**Interfaces:**
- Consumes: `NewUserMail`, `MailTemplate::forMailable()`, `isEnabled()`, `alsoSendToRoleIds()` (Task 1).
- Produces:
  - `NewUserNotification implements ShouldQueue, ShouldBeEncrypted` (uses `Queueable`):
    - `__construct(public User $newUser, public ?string $password)`.
    - `$tries = 3`, `backoff(): array` returning `[60, 300]`, and `afterCommit()` called in the constructor.
    - `via(object $notifiable): array` returning `['mail']`.
    - `toMail(object $notifiable): NewUserMail`, addressed `->to($notifiable->email)`. The password is passed only when `$notifiable->is($this->newUser)`.
  - `NewUserNotifier::send(User $newUser, ?string $password): void`.

- [ ] **Step 1: Write the failing tests:**
  - `test_new_user_gets_the_password` (`Notification::fake()`): `assertSentTo($user, NewUserNotification::class, fn ($n, $channels, $notifiable) => str_contains($n->toMail($notifiable)->render(), 'pw-123'))`.
  - `test_role_members_get_their_own_copy_with_the_new_users_details_and_no_password`: editor Alice is in "Also send to". Her rendered mail contains Sam's name/email, not "Alice" in the greeting, and not `pw-123`. Its `to` is alice's address.
  - `test_new_user_in_selected_role_gets_one_email` (Review Focus 2), plus `test_member_of_two_selected_roles_gets_one_copy`.
  - `test_disabled_template_sends_nothing`, and `test_deleted_role_in_settings_is_ignored` (Review Focus 5).
  - `test_is_queued_encrypted_and_after_commit`: `assertInstanceOf(ShouldQueue::class)`, `assertInstanceOf(ShouldBeEncrypted::class)`, `afterCommit === true`, `tries === 3`, `backoff() === [60, 300]`.
  - `test_queued_payload_does_not_contain_the_password`: with `config(['queue.default' => 'database'])` and no fake, the raw `jobs.payload` lacks `pw-123`.
  - `test_rolled_back_creation_sends_nothing` (Review Focus 3): with `config(['queue.default' => 'database'])` and no fake, call the notifier inside `DB::transaction`, then throw. The `jobs` table count is 0. (`Notification::fake()` ignores after-commit, so it can't prove this.)

- [ ] **Step 2: Run them to see them fail**
  Run: `docker compose exec -T backend php artisan test --filter=NewUserNotificationTest`
  Expected: FAIL.

- [ ] **Step 3: Implement** per Interfaces. Role members are `User::role($ids)->whereKeyNot($newUser->getKey())->get()->unique('id')`; drop missing role IDs first (`Role::whereIn('id', …)->pluck('id')`) so a deleted role doesn't throw. Skip when `blank($newUser->email)`.

- [ ] **Step 4: Run the tests and the full suite.** Expected: PASS.

- [ ] **Step 5: Stop for the user to commit**

---

### Task 3: Send on user creation

**Files:**
- Modify: `backend/app/Filament/Resources/Users/Pages/CreateUser.php`
- Modify: `backend/app/Integrations/SignIn/SignInAccounts.php` (`create()`)
- Test: `backend/tests/Feature/UserManagementTest.php` (extend), `backend/tests/Feature/Integrations/MicrosoftSignInTest.php` (extend)

**Interfaces:**
- Consumes: `NewUserNotifier::send()` (Task 2).

- [ ] **Step 1: Write the failing tests** (`Notification::fake()`):
  - `test_creating_a_user_queues_the_welcome_with_the_typed_password`: fill the create form, password `Typed-Pass-1`. Then `assertSentTo($user, NewUserNotification::class, fn ($n) => $n->password === 'Typed-Pass-1')`. Also check `assertNotified('User created')` with body "A welcome email is on its way to sam@example.com.", and that the `users.password` column is a hash.
  - `test_password_is_not_logged`: with `Log::spy()`, nothing is logged containing `Typed-Pass-1`.
  - In `MicrosoftSignInTest`: `test_auto_registered_user_gets_the_welcome_without_a_password`: the existing auto-register flow → `assertSentTo($user, NewUserNotification::class, fn ($n) => $n->password === null)`.

- [ ] **Step 2: Run them to see them fail.** Expected: FAIL.

- [ ] **Step 3: Implement**
  - `CreateUser`:
    - `mutateFormDataBeforeCreate()` copies `$data['password']` into `private ?string $plainPassword` (it's not a Livewire public property, so it's never sent to the browser).
    - `afterCreate()` calls `app(NewUserNotifier::class)->send($this->record, $this->plainPassword)`.
    - `getCreatedNotification()` gets the body above.
  - `SignInAccounts::create()` calls `send($user, null)` after `assignRole`.

- [ ] **Step 4: Run the tests and the full suite.** Expected: PASS.

- [ ] **Step 5: Stop for the user to commit**

---

### Task 4: User settings tab

**Files:**
- Create: `backend/app/Filament/Resources/Users/Pages/UserSettings.php`
- Modify: `backend/app/Filament/Resources/Users/UserResource.php` (`'settings' => UserSettings::route('/settings')`, registered **before** `'view' => '/{record}'`)
- Modify: `backend/app/Filament/Resources/Users/Pages/ListUsers.php` (`getSubNavigation()`)
- Modify: `backend/app/Policies/UserPolicy.php` (`manageSettings(AuthUser $authUser): bool` → `can('ManageSettings:User')`)
- Modify: `backend/config/filament-shield.php` (`UserResource::class => ['manageSettings']` in `resources.manage`)
- Test: `backend/tests/Feature/UserSettingsTest.php`

**Interfaces:**
- Consumes: `MailTemplate::forMailable()`, `NewUserMail::PLACEHOLDERS` (Task 1), `GraphErrorMessage::readable()` (existing).
- Produces:
  - `UserSettings extends Filament\Resources\Pages\Page`, slug `settings`, title "User settings".
  - `static canAccess(array $parameters = []): bool` → `auth()->user()?->can('manageSettings', User::class)`.
  - Form state path `data`: `enabled`, `subject`, `html_template`, `also_send_to_role_ids`.
  - Actions `save` and `sendPreview`.

- [ ] **Step 1: Write the failing tests:**
  - `test_tabs_show_on_users_and_settings`: GET `/users` and `/users/settings` both `assertSeeInOrder(['Users', 'User settings'])` when the user has the permission. `/users` doesn't show "User settings" without it.
  - `test_requires_manage_settings_permission`: a user with `ViewAny:User` only gets 403 on `/users/settings`. A Livewire `save` call after the permission is revoked is forbidden.
  - `test_loads_default_template_and_saves`:
    - Form state has `NewUserMail::defaultSubject()`.
    - Fill the subject `Hello {{ first_name }}`, a body, and the role "editor". `call('save')` persists the subject, `html_template` and `settings.also_send_to_role_ids === [$editor->id]`.
  - `test_unknown_subject_placeholder_is_rejected`: subject `Hi {{ frist_name }}` → `assertHasErrors(['data.subject'])` with message "Unknown placeholder: {{ frist_name }}". Nothing is saved.
  - `test_subject_longer_than_200_is_rejected`.
  - `test_preview_goes_to_me_with_masked_password` (no `Notification::fake`, `Mail::fake()`): `sendPreview` → `Mail::assertSent(NewUserMail::class, fn ($m) => $m->hasTo('admin@example.com') && $m->password === '••••••••')`, plus a success notification "Preview sent to admin@example.com".
  - `test_preview_failure_shows_readable_error`: bind a mailer that throws → a danger notification "Preview failed".
  - `test_editor_offers_the_placeholders_as_merge_tags`: the `html_template` component's `getMergeTags()` keys equal `NewUserMail::PLACEHOLDERS`.

- [ ] **Step 2: Run them to see them fail.** Expected: FAIL.

- [ ] **Step 3: Implement**
  - `getSubNavigation()` on both pages returns `NavigationItem`s:
    - "Users" → `ListUsers::getUrl()`, active on the list.
    - "User settings" → `UserSettings::getUrl()`, `visible(UserSettings::canAccess())`.
  - The form is a Section "New user added", described "Sent to the new user when their account is created.", with:
    - Toggle `enabled`.
    - TextInput `subject` (required, maxLength 200, helper text listing `{{ first_name }}` … and the `{{#password}}…{{/password}}` tip, plus a rule rejecting `{{ x }}` with `x` not in `PLACEHOLDERS`).
    - RichEditor `html_template` (`->mergeTags(NewUserMail::PLACEHOLDERS)`, `->fileAttachments(false)`, required).
    - Select `also_send_to_role_ids` (multiple, options from `Role::pluck('name','id')`).
  - `save` re-checks `canAccess()` (abort 403), writes the row, and notifies "Saved".
  - `sendPreview` sends a `NewUserMail` built from the signed-in user with password `'••••••••'` via `Mail::to($me)->send()` (immediate, not queued). Catch `Throwable` and show "Preview failed" with `GraphErrorMessage::readable()`.

- [ ] **Step 4: Run the tests and the full suite.** Expected: PASS.

- [ ] **Step 5: Stop for the user to commit**

---

### Task 5: Queue worker container and docs

**Files:**
- Modify: `docker-compose.yml` (new `queue` service), `docker-compose.prod.yml` (`queue` override)
- Modify: `docs/aws/upgrade.md` (runbook), `docs/aws/README.md` (`t2.micro` → `t3.micro`, plus the worker in the memory table)
- Modify: `README.md` ("How it fits together" diagram/list, a "User settings" row in "What it does", and the deploy steps)

- [ ] **Step 1: Add the `queue` service** in `docker-compose.yml`:
  - Same `build`, `volumes`, `user`, `environment` and `depends_on` as `backend` (use a YAML anchor `x-backend: &backend` to avoid duplication).
  - `container_name: jlwc-queue`.
  - `command: php artisan queue:work --sleep=10 --tries=3 --max-time=3600 --max-jobs=500`.
  - No `expose`.
- [ ] **Step 2: Add the production override** in `docker-compose.prod.yml`: `queue:` with `restart: unless-stopped`, `mem_limit: 128m`, and the same `environment` keys as `backend`'s override.
- [ ] **Step 3: Verify the config**
  Run: `docker compose config --services` and `docker compose -f docker-compose.yml -f docker-compose.prod.yml config --services` (with dummy `APP_DOMAIN=x DB_PASSWORD=x`).
  Expected: both list `queue`.
- [ ] **Step 4: Verify it processes a job**
  Run: `docker compose up -d queue`, create a user in the admin panel (with email off, the email goes to the log), then `docker compose logs queue --tail=20`.
  Expected: a `NewUserNotification ... DONE` line, and `storage/logs/laravel.log` contains the rendered welcome email.
- [ ] **Step 5: Docs**
  - `upgrade.md`:
    - Add `dc up -d` noting the new `queue` container.
    - Add `dc exec backend php artisan queue:restart` after `filament:optimize`, in both first-time setup and upgrade.
    - Add `dc logs queue` to troubleshooting.
  - `docs/aws/README.md`: `t3.micro`, plus the queue worker's ~40–70 MB (capped at 128 MB).
  - `README.md`: the queue container in the architecture section, and "User settings: edit the welcome email" under Users.
- [ ] **Step 6: Full suite**
  Run: `docker compose exec -T backend php artisan test`. Expected: PASS.
- [ ] **Step 7: Stop for the user to commit.** Remind them that production needs `dc up -d` (to start `queue`) and the deploy's `migrate` / `optimize` / `queue:restart`.
