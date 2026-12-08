# Editable user emails: "New user added"

**Status:** approved 2026-12-08 (sending changed to queued Notifications; separate queue container). Amended 2026-12-08: the password is shown through an editable **password sentence** (`{{ password_sentence }}`), replacing the `{{#password}}` section; the password is hidden when mail only goes to the log. Builds on the Microsoft 365 email work (`2026-12-04-microsoft-email-design.md`), which delivers mail through the `integrations` mailer.

## 1. Intent

Staff with permission can edit the email the app sends when a user account is created, without a code change. It is the first of what will become a set of editable user emails. The new user gets a welcome with a way to sign in. An admin can also choose roles whose members get a copy.

### Goals

- A **User settings** tab in the Users section (next to **Users**), behind its own permission, with an editor for the "New user added" email: subject, rich-text body, and placeholders inserted from a list.
- The email is sent to the new user whenever an account is created: by an admin through the create form, or automatically on first Microsoft sign-in.
- An optional **Also send to** list of roles. Each member of those roles gets a copy.
- Sending never blocks or undoes creating the user: emails go out as **queued Laravel notifications**, processed by a new queue worker.

### Non-goals

- A "set your password" link or switching on password reset (decided: sign-in link only; the password is a fallback for when Microsoft sign-in is unavailable).
- A separate admin-worded notification template (the copy uses the same template).
- Resending the welcome later, other templates (password reset, sign-in notices), and other notification channels (the Filament bell). Notifications make these easy to add later.

### Anti-goals (a failure even if it "works")

- The password sent to anyone other than the new user, logged, or stored in readable form. It is stored only **encrypted** in the queued job, until sent (or in `failed_jobs` if sending fails for good). This is an accepted trade-off for queueing.
- A failed or unconfigured email stopping a user from being created, or a Microsoft sign-in from completing.
- The role copies revealing who else got them, or revealing the new user's password.
- Editors being able to inject content that breaks the email for every recipient, through an unescaped placeholder value.

## 2. How it works today

- `UserResource` (Settings → Users): list, create, view and edit pages. There are no tabs. The create form (`UserForm`) takes first and last name, email, an optional verified date, a **password (required on create)** and roles. Super admin can only be granted by a super admin.
- Microsoft sign-in creates users in `SignInAccounts::create()`: password `null`, email verified, default role from the integration.
- Permissions come from Filament Shield. Custom Filament pages get a page permission (`View:<PageClass>`) that appears in the Roles editor. Super admin bypasses all checks.
- Mail: the default mailer `integrations` sends through Microsoft Graph when email is on, and to the log otherwise. A Graph failure throws `TransportException` after retries.
- Queue: `QUEUE_CONNECTION=database`, and the `jobs` / `failed_jobs` tables already exist, but **no worker runs** in either compose file. Anything queued today would never be processed.
- `User` already uses `Notifiable`.
- Filament's `RichEditor` is already used for pages. It has a **merge tags** tool that inserts tags as `<span data-type="mergeTag" data-id="first_name">`.

## 3. Approaches

**Templates and sending** (decided by you: B)

- A. Our own `email_templates` table and mailable. Exactly fits our needs, but it's all our own code.
- **B. `spatie/laravel-database-mail-templates` (chosen).** v3.7.x, supports Laravel 12/13. Templates live in its `mail_templates` table, one row per mailable class. Placeholders use Mustache (`{{ first_name }}`, HTML-escaped), filled from the mailable's public properties. You said there's no need for the earlier `:word` syntax, so we use the package's own placeholders.

**How it's sent** (decided by you: Notifications, queued)

- **Laravel Notifications, queued (chosen).** `NewUserNotification implements ShouldQueue, ShouldBeEncrypted`, with a `toMail()` that returns the template mailable. The page never waits for Microsoft. Failed sends are retried by the queue and kept in `failed_jobs`. Role members get their own email. Cost: a worker service is needed, and the password sits encrypted in the job until sent.
- Notifications sent immediately. No worker or stored password, but the page waits for every email and there are no later retries.
- A plain mailable sent directly (the first draft). Rejected in favour of Notifications.

**Where the editor lives** (decided by you: A, named "User settings")

- **A. Sub-navigation tabs on the Users resource (chosen): "Users | User settings".** A new resource page at `/users/settings`. Existing URLs are unchanged.
- B. A Filament cluster. Rejected because it would change every Users URL.

## 4. Data

- Publish and run the package migration (`mail_templates`: `mailable`, `subject`, `html_template`, `text_template`, timestamps).
- A second migration adds `settings` (JSON, nullable) to `mail_templates`. For this template it holds `also_send_to_role_ids` (array of role IDs) and `enabled` (bool, default true).
- `App\Models\MailTemplate extends Spatie\MailTemplates\Models\MailTemplate`, set as the template model on our mailables. It casts `settings` and converts Filament merge-tag spans to Mustache before rendering (§6).
- A seeder (and a migration-safe "create if missing" when the page first opens) creates the row for `NewUserMail` with default copy (§7), so mail never fails with `MissingMailTemplate`.

## 5. The User settings tab

```
Users
┌─────────┬────────────────┐
│ Users   │ User settings  │
└─────────┴────────────────┘
 Emails
 ┌──────────────────────────────────────────────────────────────┐
 │ New user added                                    [ On  ● ]   │
 │ Sent to the new user when their account is created.          │
 │ Subject   [ Welcome to {{ site_name }}                     ]  │
 │ Body      [ rich text … Hi [first_name], …  (Merge tags ▾) ]  │
 │ Also send to  [ Editors × ] [ + role ]                        │
 │ Placeholders: first_name, last_name, email, password,         │
 │   site_name, sign_in_url, roles                               │
 │                                 [Send me a preview] [Save]    │
 └──────────────────────────────────────────────────────────────┘
```

- **Page:** `App\Filament\Resources\Users\Pages\UserSettings`, a resource page at route `/settings` in `UserResource::getPages()`. `ListUsers` and `UserSettings` both return the two items from `getSubNavigation()` so the tabs show on both. The tab is hidden for users who can't access it.
- **Permission:** `ManageSettings:User`. Shield only creates page permissions for top-level panel pages, not resource pages, so this follows the existing `Embed:Page` pattern: add `'manageSettings'` to `UserResource`'s `manage` list in `config/filament-shield.php`, and add `UserPolicy::manageSettings()` checking `ManageSettings:User`. It appears as a checkbox under Users in the Roles editor, and Shield creates the permission row when a role first ticks it. It controls viewing, saving and preview; each action re-checks it server-side.
- **Fields:**
  - Enabled toggle.
  - Subject: a text input. Placeholders are typed as `{{ name }}`, with the list shown in helper text.
  - Body: a `RichEditor` with `mergeTags([...])` for the placeholder list and no file attachments (images in email would need public URLs; out of scope).
  - Also send to: a multi-select of roles. The super admin role is allowed, since super admins may want copies.
- **Validation on save:** the subject is required, at most 200 characters. The body is required. A subject `{{ … }}` that isn't a known placeholder is rejected with "Unknown placeholder: {{ frist_name }}", so typos are caught before sending.
- **Send me a preview** sends the email to the signed-in user, filled with their own details and the password shown as `••••••••`. It uses the same mailer, so it also tests delivery. Failures show the readable error, as on the integration page.

## 6. Placeholders and rendering

`App\Mail\NewUserMail extends Spatie\MailTemplates\TemplateMailable`. Its public properties are the placeholders:

| Placeholder | Value |
|---|---|
| `first_name`, `last_name`, `email` | the new user's |
| `password` | the password the admin typed on the create form. Empty for Microsoft-created users and in the role copies (see below). Never stored. |
| `site_name` | Site settings name, falling back to `APP_NAME` |
| `sign_in_url` | the admin panel login URL |
| `roles` | the user's role names, comma-separated |

- `MailTemplate::getHtmlTemplate()` replaces each `<span data-type="mergeTag" data-id="X">…</span>` with `{{ X }}` (known placeholders only; unknown ids are removed), then Mustache fills and escapes the values.
- Layout: a minimal HTML layout (site name header, body, small footer "Sent by <site name>"), returned from `NewUserMail::getHtmlLayout()`. Plain-text part: generated from the HTML with tags stripped.
- **Empty password:** the default copy wraps the password line in a Mustache section, `{{#password}}Your password: {{ password }}{{/password}}`, so it disappears when empty. The editor's helper text explains this.

## 7. Default copy (seeded)

Subject: `Welcome to {{ site_name }}`

Body:

> Hi {{ first_name }},
>
> An account has been created for you on {{ site_name }}.
>
> Sign in at {{ sign_in_url }} with your Microsoft 365 account.
>
> {{#password}}If Microsoft sign-in is unavailable, you can sign in with your email address and this password: {{ password }}{{/password}}
>
> Your role: {{ roles }}

## 8. Sending

`App\Notifications\NewUserNotification implements ShouldQueue, ShouldBeEncrypted`, constructed with `User $newUser` and `?string $password`.

- **Recipient vs subject:** inside the notification, `$notifiable` is whoever receives it. All placeholders come from `$this->newUser`, never from `$notifiable`, so a role member's copy describes the new user, not themselves. `password` is filled only when `$notifiable` is the new user (same model key); otherwise it is empty.
- `via($notifiable)`: `['mail']`.
- `toMail($notifiable)`: returns `NewUserMail` (the template mailable, §6), filled from `$this->newUser` and addressed `->to($notifiable->email)`.
- Queue settings: `$tries = 3` and `backoff()` of `[60, 300]` seconds. These sit on top of the transport's quick retries. Then the job goes to `failed_jobs`.
- `ShouldBeEncrypted`: the serialized job, including the password, is encrypted with `APP_KEY` in `jobs` and `failed_jobs`.

A small `App\Notifications\NewUserNotifier::send(User $newUser, ?string $password): void` does the dispatching:

1. Do nothing if the template is disabled or the user has no email.
2. `$newUser->notify(new NewUserNotification($newUser, $password))`.
3. If `also_send_to_role_ids` is set: `Notification::send($members, new NewUserNotification($newUser, null))`. `$members` are the users with those roles, excluding the new user, de-duplicated. Each gets their own email, so there's no Bcc, and no copy carries the password.
4. Dispatch only after the database transaction commits (`afterCommit()`), so a rolled-back user is never emailed.

Called from:

- `CreateUser::afterCreate()`: the plain password is read from the form data before it's hashed (`mutateFormDataBeforeCreate` keeps it in a private property, never on the model). The admin sees "User created. A welcome email is on its way to <email>." (it's queued, so a later failure can't be shown here).
- `SignInAccounts::create()`: password `null`.

**Failures:** a send that still fails after the queue's tries ends in `failed_jobs`, and the Microsoft 365 integration's **Last failure** line records it, since every Graph send updates it. When mail is off, the emails go to the log as today; that's not an error.

**Queue worker** (new infrastructure):

- A **separate `queue` container** (decided), built from the backend image, running `php artisan queue:work --sleep=10 --tries=3 --max-time=3600 --max-jobs=500`, with the same volumes and env as `backend`. The production override gives it `restart: unless-stopped`, the production env and `mem_limit: 128m`. Production is a `t3.micro` (1 GiB) that's already near its memory; the cap keeps the worker (about 40–70 MB) from squeezing the site.
- Correct `docs/aws/README.md`, which still says `t2.micro`, to `t3.micro`.
- The upgrade runbook (`docs/aws/upgrade.md`) gains `dc exec backend php artisan queue:restart` after `optimize`, so the worker picks up new code and config. The README notes the worker in "How it fits together" and the deploy steps.

## 9. Testing

- Template model: merge-tag spans become `{{ }}`, unknown ids are dropped, values are escaped (`<script>` in a first name arrives escaped), and the password section disappears when empty.
- Notification (with `Notification::fake()` and by rendering `toMail()`):
  - The new user's mail has the password. Each role member gets their own mail, filled with the **new user's** details and no password, and the new user is excluded from the copies.
  - Disabled → nothing sent.
  - It implements `ShouldQueue` and `ShouldBeEncrypted`, and the raw `jobs` payload doesn't contain the password.
  - Dispatch happens after commit.
- Create page: creating a user queues the notification with the typed password, the password is not in the `users` table or logs, and the "on its way" notice shows.
- Microsoft sign-in: auto-registration sends the welcome with no password line.
- User settings page:
  - Tabs on both pages.
  - Hidden and 403 without the permission; saving re-checks it.
  - Unknown subject placeholder rejected.
  - Preview goes to the signed-in user with a masked password.
  - The missing template row is created with the default copy.

## 10. Left to the builder

- Exact layout HTML and styling (inline styles, email-safe).
- Whether the preview button is a header action or sits by Save.
- Package config publishing details (we only need its migration and model override).
- Worker container details (healthcheck, `--sleep`, memory limit).

## 11. Amendment: password sentence (2026-12-08)

- `{{ password }}` is no longer a body or subject placeholder. The body uses **`{{ password_sentence }}`**: the template's editable *Password sentence* (a plain-text setting, default "If Microsoft sign-in is unavailable, you can sign in with your email address and this password: {{ password }}") with the password filled in. It is empty when there is no password: Microsoft-created users, role copies.
- The Password sentence may only contain `{{ password }}`. The subject and body may not contain it.
- When the email would only be written to the log (`MAIL_MAILER=log`, or `integrations` with email off and the fallback `log`), the password is replaced by `[hidden]`.
- Templates saved before this change that use `{{#password}} … {{/password}}` no longer show a password line. Replace that block with `{{ password_sentence }}`.
