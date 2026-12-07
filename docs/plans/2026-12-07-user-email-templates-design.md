# Editable user emails: "New user added"

**Status:** draft, waiting on approval. Builds on the Microsoft 365 email work (`2026-12-04-microsoft-email-design.md`), which delivers mail through the `integrations` mailer.

## 1. Intent

Staff with permission can edit the email the app sends when a user account is created, without a code change. It is the first of what will become a set of editable user emails. The new user gets a welcome with a way to sign in. An admin can also choose roles whose members get a copy.

### Goals

- A **User settings** tab in the Users section (next to **Users**), behind its own permission, with an editor for the "New user added" email: subject, rich-text body, and placeholders inserted from a list.
- The email is sent to the new user whenever an account is created: by an admin through the create form, or automatically on first Microsoft sign-in.
- An optional **Also send to** list of roles. Each member of those roles gets a copy.
- Sending never blocks or undoes creating the user.

### Non-goals

- A "set your password" link or switching on password reset (decided: sign-in link only; the password is a fallback for when Microsoft sign-in is unavailable).
- A separate admin-worded notification template (the copy uses the same template).
- Resending the welcome later, other templates (password reset, sign-in notices), and queued sending.

### Anti-goals (a failure even if it "works")

- The password stored, logged or sent to anyone other than the new user.
- A failed or unconfigured email stopping a user from being created, or a Microsoft sign-in from completing.
- The role copies revealing who else got them, or revealing the new user's password.
- Editors being able to inject content that breaks the email for every recipient, through an unescaped placeholder value.

## 2. How it works today

- `UserResource` (Settings → Users): list, create, view and edit pages. There are no tabs. The create form (`UserForm`) takes first and last name, email, an optional verified date, a **password (required on create)** and roles. Super admin can only be granted by a super admin.
- Microsoft sign-in creates users in `SignInAccounts::create()`: password `null`, email verified, default role from the integration.
- Permissions come from Filament Shield. Custom Filament pages get a page permission (`View:<PageClass>`) that appears in the Roles editor. Super admin bypasses all checks.
- Mail: the default mailer `integrations` sends through Microsoft Graph when email is on, and to the log otherwise. There is no queue worker, so mail is sent while the request waits. A Graph failure throws `TransportException` after retries.
- Filament's `RichEditor` is already used for pages. It has a **merge tags** tool that inserts tags as `<span data-type="mergeTag" data-id="first_name">`.

## 3. Approaches

**Templates and sending** (decided by you: B)

- A. Our own `email_templates` table and mailable. Exactly fits our needs, but it's all our own code.
- **B. `spatie/laravel-database-mail-templates` (chosen).** v3.7.x, supports Laravel 12/13. Templates live in its `mail_templates` table, one row per mailable class. Placeholders use Mustache (`{{ first_name }}`, HTML-escaped), filled from the mailable's public properties. You said there's no need for the earlier `:word` syntax, so we use the package's own placeholders.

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
- **Permission:** the page's Shield permission (`View:UserSettings`), shown in the Roles editor as "User settings". It controls both viewing and saving. Saving re-checks it server-side.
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

A small `App\Mail\NewUserNotifier` with `send(User $user, ?string $plainPassword): void`:

1. Do nothing if the template is disabled or the user has no email.
2. **To the new user:** `NewUserMail` with `password = $plainPassword`.
3. **Copies:** if `also_send_to_role_ids` is set, one more message, sent To the sender address with all role members (excluding the new user, de-duplicated) in **Bcc**, and with `password` empty. Recipients never see each other, and no password leaves the new user's inbox.
4. Each send is in its own try/catch. Failures are `report()`ed and returned so the caller can tell the admin. A failed copy doesn't affect the user's email, and the reverse.

Called from:

- `CreateUser::afterCreate()`: the plain password is read from the form data before it's hashed (`mutateFormDataBeforeCreate` keeps it in a private property, never on the model). On failure the admin sees a warning notification, "User created, but the welcome email couldn't be sent: <readable error>", and the user is still created.
- `SignInAccounts::create()`: password `null`. On failure, log only; the sign-in carries on.

When mail is off (`integrations` falls back to `log`), the emails go to the log as today. That's not an error.

## 9. Testing

- Template model: merge-tag spans become `{{ }}`, unknown ids are dropped, values are escaped (`<script>` in a first name arrives escaped), and the password section disappears when empty.
- Notifier: the user gets the password. Role copies are a single Bcc message without the password, excluding the new user. Disabled → nothing sent. A failing transport is reported and doesn't throw.
- Create page: creating a user sends the email with the typed password, and the password is not in the DB or logs. A failed send still creates the user and shows the warning.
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
