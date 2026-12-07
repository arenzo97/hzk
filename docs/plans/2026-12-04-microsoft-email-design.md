# Microsoft 365 integration: sending email

**Status:** draft, waiting on approval. Builds on `2026-12-03-microsoft-sso-design.md` and `2026-12-04-integrations-index-design.md`.

## 1. Intent

The app needs to send a small number of admin emails (password reset, "your account was created", possibly sign-in notices). Bulk or marketing email is out of scope. The organisation already runs Microsoft 365 and has an Entra app registration for sign-in, so mail should go out through Microsoft Graph from a mailbox on its own domain, at no extra cost, set up by a super admin on the existing **Microsoft 365** integration card.

This piece delivers the **plumbing**: the setting, the mail transport and a test email. Writing the actual emails (password reset, welcome) is the next piece of work.

### Goals

- A super admin can configure, test, turn on and turn off email from the Microsoft 365 view page.
- When email is on, every Laravel `Mail`/`Notification` goes out through Graph as the configured sender.
- Email works from web requests, artisan commands and (if one is ever added) a queue worker.
- Credentials stay where they are today: encrypted in the `integrations` row.

### Non-goals

- Writing the admin emails themselves (next piece).
- Receiving mail, shared calendars or any other Graph feature.
- A separate app registration for mail (decided: option A, one registration).
- Changes to the setup wizard (see §5).

### Anti-goals (a failure even if it "works")

- The app can send as **any** mailbox in the tenant. The setup instructions must lead the admin through restricting it to the one sender mailbox.
- Email failing breaks sign-in, or sign-in's on/off switch silently disables email (or vice versa).
- A broken or half-set-up email config throws errors on pages that happen to send mail. It must fail the same way Laravel mail normally does, and nothing else in the app.

## 2. How it works today

- `MicrosoftIntegration` implements `SignInIntegration`. `IntegrationRegistry::signIn()` is the only list of integrations. The index cards hard-code `'capabilities' => ['Sign-in']`.
- One `integrations` row per key: `enabled` (the sign-in switch), `credentials` (encrypted: `client_id`, `client_secret`, `secret_expires_at`), `settings` (JSON: `tenants`, `domains`, `auto_register`, `default_role_id`).
- `IntegrationSettingsWriter::save()` is the single place settings are saved. It merges, re-validates and saves atomically. The "only `enabled => false`" path is the kill switch.
- `IntegrationView` shows read-only sections, each with an Edit modal saved through the writer. Header actions are Turn on / Turn off / Run setup again.
- Mail: `config/mail.php` default is `env('MAIL_MAILER', 'log')`, and `.env.example` sets `log`. Nothing sends today. `symfony/mailer` is 7.4.24 and PHP is 8.4.
- No queue worker runs in either compose file (`QUEUE_CONNECTION=database`), so queued mail would never leave.

## 3. Approaches

**Where email lives** (decided by you):

- **A. A capability on the existing Microsoft 365 integration (chosen).** One app registration, one secret, one place to manage. Trade-off: the sign-in app also holds `Mail.Send`, and an expired secret stops both.
- B. A separate integration with its own app registration. Least privilege and independent failure, but two secrets and duplicated Entra setup.

**How mail is sent** (decided by you):

- **1. Symfony's official `symfony/microsoft-graph-mailer` bridge, built from the stored integration at send time (chosen).** Maintained alongside Laravel's own mailer, and handles the OAuth token and MIME for you.
- 2. `innoge/laravel-msgraph-mail`. Configured from config/env, which would mean overriding config at runtime. Doesn't fit DB-stored settings.
- 3. A hand-written transport. No dependency, but you own token caching and Graph errors.

## 4. Data model

New keys on the existing `microsoft` row:

| Where | Key | Meaning |
|---|---|---|
| `settings` | `mail_enabled` | bool, default false. Email's own on/off switch, independent of `enabled` (sign-in). |
| `settings` | `mail_from_address` | the sender mailbox, e.g. `noreply@example.org` |
| `settings` | `mail_from_name` | display name. Blank falls back to the site name from Site settings, then `APP_NAME`. |
| `settings` | `mail_tenant` | the tenant ID mail is sent through. Defaults to the only allowed sign-in tenant when there is exactly one. Must be a GUID and not the consumer tenant. |

Client ID, secret and expiry are shared with sign-in and stay in `credentials`.

**Send status: one small migration** adding three nullable columns to `integrations`:

| Column | Type | Meaning |
|---|---|---|
| `mail_last_success_at` | timestamp | when the last email (real or test) was accepted by Graph |
| `mail_last_failure_at` | timestamp | when the last send failed after all retries |
| `mail_last_error` | text | that failure's message, truncated to 500 characters |

These are columns rather than `settings` keys (my call). They're written by the transport on every Graph send with a direct `update()` on just these columns, so they never go through the writer's validation. That also stops a concurrent settings save from overwriting them with stale values, or the reverse. Only Graph sends are recorded. Mail that goes to the fallback (`log`) is not. A success leaves `mail_last_failure_at` and `mail_last_error` in place: the history is kept, and the view page decides what to show.

**"Email is set up"** = `client_id` and `client_secret` are set, `mail_from_address` is a valid email address, and `mail_tenant` is a valid GUID. **"Email is usable"** = set up and `mail_enabled`. Sign-in being on is **not** required.

## 5. Screens

### Index card

The capabilities line lists **Sign-in** and **Email**, each marked on or off:

```
┌──────────────────────────────┐
│ [MS logo]                    │
│ Microsoft 365                │
│ Sign in and send email with  │
│ your Microsoft 365 account.  │
│ ● On · Sign-in ✓ · Email ✓   │
└──────────────────────────────┘
```

The status badge (Not set up / Off / On) keeps meaning **sign-in**, so nothing about sign-in changes. Updated description: "Let editors sign in, and send admin email, with Microsoft 365."

### View page: new "Email" section

Placed after "New users":

```
Email                                         [Edit] [Send test email]
  Status        On  ·  [Turn off email]
  Sender        Website <noreply@example.org>
  Tenant        1a2b3c4d-…
  Last send     ✓ Last successful: 5 Dec 2026, 14:10
                (or)  ✗ Last failure: 5 Dec 2026, 14:02 · ErrorAccessDenied: …
                (or)  No emails sent yet
  ⓘ How to set this up (collapsible: Mail.Send + admin consent + restrict to one mailbox)
```

- **Last send** (you asked for this): shows **Last failure** in red, with its date/time and error, when the most recent Graph send failed, i.e. `mail_last_failure_at` is newer than `mail_last_success_at` or there's been no success. Otherwise shows **Last successful** in green with its date/time, or "No emails sent yet". So a failure line turns back into "Last successful" as soon as a send succeeds after it. Times are shown in the app timezone, formatted `j M Y, H:i`.
- **Edit** (modal): sender address, sender name, tenant ID. Saved through the writer.
- **Send test email**: sends a plain test message to the signed-in super admin's own address **through Graph, directly** (it ignores `mail_enabled`, so you can test before turning email on). Success shows a notification. Failure shows Graph's error message (e.g. "ErrorAccessDenied: … not authorized to send as …") in a persistent danger notification.
- **Turn on email**: runs the same test send first. It turns on only if the test succeeds, otherwise it stays off and shows the error. This way email can never be switched on in a state that can't send.
- **Turn off email**: confirmation, then writes only `settings.mail_enabled = false` (a kill switch like sign-in's).
- When the shared secret is expiring, the existing "Secret expires soon" badge stays. Its tooltip/helper text notes that sign-in **and email** stop when it expires.

The header's Turn on / Turn off stay **sign-in only** and are relabelled **Turn on sign-in / Turn off sign-in** to avoid ambiguity.

**Setup wizard: unchanged** (my call). It stays about first-time sign-in setup. Email is added afterwards from the view page. The wizard's Review step is unaffected.

### Setup instructions (shown in the Email section's collapsible help)

1. In the app registration, **API permissions → Add → Microsoft Graph → Application permissions → Mail.Send**, then **Grant admin consent**.
2. Create the sender, ideally a **shared mailbox** (no licence needed), e.g. `noreply@…`.
3. **Restrict the app to that mailbox** (strongly recommended: without it the app can send as anyone), using Exchange Online PowerShell. Use **RBAC for Applications**, Microsoft's current method:
   `New-ServicePrincipal`, then a management scope matching the mailbox, then `New-ManagementRoleAssignment -Role "Application Mail.Send"` scoped to it, and remove the tenant-wide `Mail.Send` grant. The builder writes the exact commands with placeholders.
4. Enter the sender address and tenant here, then **Send test email**.

## 6. How mail is routed

A Laravel mail driver named **`integrations`**, registered with `Mail::extend()` in `AppServiceProvider`, plus a matching mailer entry in `config/mail.php`.

- It is a thin Symfony transport (`IntegrationMailTransport`) that decides **per message**:
  - If Microsoft email is **usable**: send through Symfony's `MicrosoftGraphTransport`, built from the stored client ID, secret, tenant and sender. The built Graph transport is reused while those values are unchanged (keyed by a hash of them), so the access token is reused too.
  - Otherwise: hand the message to the **fallback mailer** `env('MAIL_FALLBACK_MAILER', 'log')`, i.e. today's behaviour.
- `config/mail.php` default becomes `env('MAIL_MAILER', 'integrations')`, and `.env.example` sets `MAIL_MAILER=integrations` and `MAIL_FALLBACK_MAILER=log`. Anyone who sets `MAIL_MAILER=smtp` etc. bypasses the integration entirely, which is the escape hatch.
- The **From** address is forced to the configured sender when sending through Graph, because Graph only lets the app send as that mailbox. `MAIL_FROM_ADDRESS` still applies to the fallback.
- Why per message and not at boot: config is fixed when a long-running process (a queue worker, Octane) starts, and the existing `ApplyIntegrationConfig` middleware only runs on web requests. Reading the row at send time means turning email on or off, or changing the sender, takes effect immediately everywhere.
- Unreadable credentials (rotated `APP_KEY`): `safeCredentials()` returns `[]`, email counts as not set up, and mail goes to the fallback. The view page already shows the connection as not set.
- **Retries (you asked for at least 3).** The Graph transport is given a Symfony `RetryableHttpClient` wrapping an HTTP client with a 5s timeout, using `GenericRetryStrategy` with 3 retries (4 attempts) and backoff of 0.5s, 1s, 2s. It honours `Retry-After`, capped at 5s. It retries transient failures only: network errors and timeouts, 429, 500, 502, 503 and 504. That covers both the token request and `sendMail`. Permanent errors (401/403, bad sender, 400) fail on the first attempt, since retrying them can't succeed (your decision). Worst case about 25s before an error, typical recovered failure +1–3s. Accepted risk: a timeout after Graph actually accepted the message can produce a duplicate email. The test send uses the same retries.
- After the last attempt fails, Graph failures throw Symfony's `TransportException`, which is what any Laravel mailer throws. Callers handle it as they would for SMTP.
- **No queue worker exists**, so the follow-on admin emails are sent synchronously (no `ShouldQueue`). At admin volumes (a handful a day) this is fine: each send is one Graph call, usually under a second, with the token reused for about an hour. A worker would only be worth adding for bulk sends. What the next piece must handle is failure: an email that fails must not undo the action that triggered it (e.g. the user is still created, and the admin is told the email didn't send).

## 7. Code changes (outline)

- `composer require symfony/microsoft-graph-mailer` (pulls in `symfony/http-client`).
- `MicrosoftIntegration`: `mailIsSetUp()`, `mailIsUsable()`, `mailTransportConfig()`, mail instructions and field hints, updated description.
- A small `MailIntegration` contract (or methods on a new interface) so the transport and pages don't hard-code Microsoft. `IntegrationRegistry::mail()` returns the integrations that can send mail, today only Microsoft. The transport uses the first usable one.
- `IntegrationSettingsWriter`: validate `mail_*` settings (email format, GUID, not consumer tenant). Refuse `mail_enabled = true` unless mail is set up. Add a kill-switch path for `['settings' => ['mail_enabled' => false]]` only, mirroring `enabled`. The existing sign-in validation keeps running on every save as today.
- Migration: `mail_last_success_at`, `mail_last_failure_at`, `mail_last_error` on `integrations`.
- `IntegrationMailTransport` (records send status after each Graph send) + driver registration + `config/mail.php` + `.env.example`.
- `IntegrationView`: Email section, Edit modal, Send test / Turn on email / Turn off email actions, relabelled sign-in header actions.
- `Integrations` index: capability list built from what the definition supports, with per-capability on/off.
- README: a short "Sending email with Microsoft 365" section (generic wording, no org names).

## 8. Testing

Feature tests in `tests/Feature/Integrations/`, with Graph faked via Symfony's `MockHttpClient` (injected into the transport) or by swapping the transport factory in the container:

- Retries: a 503 then 202 sends once and succeeds. Four 503s throw after 4 attempts. A 403 throws after 1 attempt. A 429 with `Retry-After` waits as told (delays faked or set to 0 in tests).
- Send status: a success sets `mail_last_success_at`. A failure after retries sets `mail_last_failure_at` and `mail_last_error` (truncated). Fallback sends record nothing. A settings save doesn't clobber the status columns. The view page shows failure when it's newer than the last success, success otherwise, and "No emails sent yet" when both are empty.
- Transport: usable → sends through Graph to `/users/{sender}/sendMail` with the right From. Not usable / mail off / unreadable credentials → fallback mailer gets the message. Credential change → new Graph transport.
- Writer: mail field validation, can't turn on mail when not set up, mail kill switch works even with invalid stored settings, saving mail settings doesn't change `enabled` and vice versa.
- View page: section visible to super admins only, test send success and failure notifications, Turn on email refuses when the test fails, turn off.
- Index card: capabilities reflect sign-in and email state.

## 9. Left to the builder

- Exact Exchange PowerShell commands for the RBAC-for-Applications restriction (with placeholders).
- Whether the per-capability indicator on the card is badges or text.
- The test email's wording.
