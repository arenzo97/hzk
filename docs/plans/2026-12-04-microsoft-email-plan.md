# Microsoft 365 email: implementation plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let a super admin set up, test and switch on sending email through Microsoft Graph from the existing Microsoft 365 integration, with every Laravel mail routed through it when on.

**Architecture:** Mail settings live on the existing `microsoft` integration row (`settings.mail_*`), saved through `IntegrationSettingsWriter`. A Laravel mail driver `integrations` decides per message: send through Symfony's `MicrosoftGraphApiTransport` (with a retrying HTTP client) when Microsoft email is usable, otherwise hand off to the fallback mailer. Send outcomes are recorded in three new columns and shown on the view page.

**Tech Stack:** Laravel 12, Filament 4, PHP 8.4, `symfony/microsoft-graph-mailer` ^7.4 (pulls in `symfony/http-client`), PHPUnit 11 (SQLite in memory).

**Spec:** `docs/plans/2026-12-04-microsoft-email-design.md`

## Global Constraints

- Run tests with `docker compose exec -T backend php artisan test --filter=<Name>` from the repo root.
- `symfony/microsoft-graph-mailer` version constraint `^7.4`, to match installed `symfony/mailer` 7.4.24.
- Retries: 3 retries (4 attempts), delays 500ms × 2 (0.5s, 1s, 2s), max delay 5000ms, per-attempt timeout 5s. Retry only on transport errors (status 0), 429, 500, 502, 503 and 504, for **all** methods (POST included). Everything else fails on the first attempt.
- `mail_last_error` is truncated to 500 characters.
- Last-send times are shown in the app timezone, formatted `j M Y, H:i`.
- Docs say "Project Hezekiah" only: no organisation names or real domains.
- No commits by the agent: each task ends by stopping for the user to commit.

## Review Focus

1. **Unreadable credentials (rotated APP_KEY) while mail is on:** mail must fall back to the fallback mailer, not throw. Test in Task 3.
2. **Sender typed with different case or spaces (" Noreply@Example.org "):** stored trimmed, and Graph is called with that address. Test in Task 1 (trim on save).
3. **Sign-in turned off while email is on:** email keeps sending. Test in Task 3 (`enabled = false`, `mail_enabled = true` → Graph).
4. **Saving the connection or sign-in sections must not reset `mail_*` settings or send-status columns.** Test in Task 1 (settings merge) and Task 3 (status columns survive a writer save).
5. **Multiple sign-in tenants and no `mail_tenant`:** email is not set up and can't be turned on. Test in Task 1.

---

### Task 1: Mail settings on the Microsoft integration

**Files:**
- Create: `backend/app/Integrations/Contracts/MailIntegration.php`
- Create: `backend/app/Integrations/Mail/MailConfig.php`
- Modify: `backend/app/Integrations/Microsoft/MicrosoftIntegration.php`
- Modify: `backend/app/Integrations/IntegrationRegistry.php`
- Modify: `backend/app/Integrations/IntegrationSettingsWriter.php`
- Test: `backend/tests/Feature/Integrations/MicrosoftMailSettingsTest.php`

**Interfaces:**
- Produces:
  - `interface MailIntegration { key(): string; label(): string; mailIsSetUp(Integration $i): bool; mailIsUsable(Integration $i): bool; mailConfig(Integration $i, bool $ignoreSwitch = false): ?MailConfig /* null unless usable, or unless set up when $ignoreSwitch */; mailSettingsErrors(array $settings): array /* keyed 'settings.mail_*' */; mailInstructions(): string /* Markdown */; }`
  - `final readonly class MailConfig { __construct(string $integrationKey, string $tenantId, string $clientId, string $clientSecret, string $fromAddress, ?string $fromName); fingerprint(): string /* sha256 of tenant|client|secret|from */ }`
  - `IntegrationRegistry::mail(): array<string, MailIntegration>`, `IntegrationRegistry::usableMailConfig(): ?MailConfig` (first usable, in registry order), `IntegrationRegistry::mailFor(string $key): ?MailIntegration`
  - `MicrosoftIntegration implements SignInIntegration, MailIntegration`; `MicrosoftIntegration::mailTenant(Integration $i): ?string`

- [ ] **Step 1: Write the failing tests** in `MicrosoftMailSettingsTest` (use the `fullSetup()` / `rawRow()` helper style from `IntegrationSettingsWriterTest`):
  - `test_mail_is_not_set_up_without_a_sender`: full sign-in setup, no `mail_from_address` → `mailIsSetUp()` false.
  - `test_mail_tenant_defaults_to_the_only_sign_in_tenant`: one tenant, no `mail_tenant` → `mailTenant()` returns that tenant, and `mailIsSetUp()` is true with `mail_from_address = 'noreply@example.com'`.
  - `test_multiple_tenants_need_an_explicit_mail_tenant`: two tenants, no `mail_tenant` → `mailTenant()` null, `mailIsSetUp()` false. Saving `mail_enabled => true` throws with key `settings.mail_enabled`.
  - `test_mail_settings_are_validated`: rejected with nothing written: `mail_from_address = 'not-an-email'` (key `settings.mail_from_address`), `mail_tenant = 'abc'` and `mail_tenant = CONSUMER_TENANT` (key `settings.mail_tenant`), `mail_from_name` longer than 100 characters (key `settings.mail_from_name`).
  - `test_sender_is_trimmed_on_save`: `' noreply@example.com '` stored as `'noreply@example.com'`.
  - `test_mail_cannot_be_turned_on_until_set_up`: `settings.mail_enabled = true` without a sender → throws `settings.mail_enabled` with "Finish setting up email before turning it on."
  - `test_mail_kill_switch_writes_only_mail_enabled`: stored row with mail on, then corrupt a stored setting directly in the DB (e.g. `default_role_id` → a deleted role). `save('microsoft', ['settings' => ['mail_enabled' => false]])` succeeds, and only `mail_enabled` changed.
  - `test_saving_mail_settings_leaves_sign_in_alone_and_vice_versa`: save mail settings → `enabled` unchanged. Save `['enabled' => false]` → `mail_*` unchanged.
  - `test_mail_usable_ignores_sign_in_switch`: `enabled = false`, `mail_enabled = true`, set up → `usableMailConfig()` returns a `MailConfig` with the stored values.
  - `test_unreadable_credentials_make_mail_unusable`: write garbage into the raw `credentials` column → `usableMailConfig()` null.
  - `test_from_name_falls_back_to_site_name_then_app_name`.
  - `test_config_ignoring_switch`: set up but `mail_enabled = false` → `mailConfig($i)` null, `mailConfig($i, ignoreSwitch: true)` returns the config.

- [ ] **Step 2: Run them to see them fail**
  Run: `docker compose exec -T backend php artisan test --filter=MicrosoftMailSettingsTest`
  Expected: FAIL (class/methods not defined).

- [ ] **Step 3: Implement**
  - `MailIntegration` and `MailConfig` as in Interfaces.
  - `MicrosoftIntegration`:
    - `mailTenant()`: a valid, non-consumer GUID in `settings.mail_tenant`. Otherwise, the single entry of `tenants()` when there is exactly one. Otherwise null.
    - `mailIsSetUp()`: client ID and secret filled, `mail_from_address` passes `filter_var(FILTER_VALIDATE_EMAIL)`, and `mailTenant()` is not null.
    - `mailIsUsable()`: set up and `settings.mail_enabled` true.
    - `mailConfig()`: null unless usable (or, with `$ignoreSwitch`, unless set up). `fromName` = `mail_from_name` ?: `SiteSetting::current()->site_name` ?: `config('app.name')`.
    - `mailSettingsErrors()`: checks only the `mail_*` keys present, with the messages "Enter a valid email address." / "The tenant ID must be a GUID." / "The personal Microsoft account tenant is not allowed." / "The sender name may be at most 100 characters."
    - `mailInstructions()`: the four steps from spec §5 "Setup instructions". Write the exact Exchange Online commands with `<placeholders>`: `Connect-ExchangeOnline`, `New-ServicePrincipal -AppId <client-id> -ObjectId <enterprise-app-object-id> -DisplayName <name>`, `New-ManagementScope -Name "<scope>" -RecipientRestrictionFilter "PrimarySmtpAddress -eq '<sender>'"`, `New-ManagementRoleAssignment -App <client-id> -Role "Application Mail.Send" -CustomResourceScope "<scope>"`. Then the step to remove the tenant-wide **Mail.Send** API permission from the app registration, and to grant admin consent for it first if testing before restricting.
    - Update `description()` to "Let editors sign in, and send admin email, with Microsoft 365."
  - `IntegrationRegistry`: `mail()` returns `['microsoft' => $microsoft]` using the same instance list as `signIn()`. Plus `mailFor()` and `usableMailConfig()`. `usableMailConfig()` uses `Integration::for($key)` and the definition's `mailConfig()`.
  - `IntegrationSettingsWriter::save()`:
    - A new kill-switch branch when `$data` is exactly `['settings' => ['mail_enabled' => false]]`: update only that JSON key, with a direct query that rewrites `settings`, without going through validation.
    - Trim `mail_from_address` / `mail_from_name` / `mail_tenant` in the input.
    - Merge the definition's `mailSettingsErrors($settingsInput)` (only when the definition is a `MailIntegration`).
    - After fill, if `settings.mail_enabled` is true and `! mailIsSetUp()`, add `settings.mail_enabled` => "Finish setting up email before turning it on."

- [ ] **Step 4: Run the new tests and the existing integration tests**
  Run: `docker compose exec -T backend php artisan test --filter=Integrations`
  Expected: all PASS.

- [ ] **Step 5: Stop for the user to commit**

---

### Task 2: Graph transport with retries

**Files:**
- Modify: `backend/composer.json`, `backend/composer.lock` (`composer require symfony/microsoft-graph-mailer:^7.4`)
- Create: `backend/app/Integrations/Mail/GraphTransportFactory.php`
- Test: `backend/tests/Feature/Integrations/GraphTransportFactoryTest.php`

**Interfaces:**
- Consumes: `MailConfig` (Task 1).
- Produces: `GraphTransportFactory::__construct(?HttpClientInterface $client = null, int $delayMs = 500)` and `GraphTransportFactory::make(MailConfig $config): MicrosoftGraphApiTransport`. Bound as a singleton in `AppServiceProvider::register()`. Tests rebind it with a `MockHttpClient` and `delayMs: 0`.

- [ ] **Step 1: Install the package**
  Run: `docker compose exec -T backend composer require symfony/microsoft-graph-mailer:^7.4`
  Expected: installs `symfony/microsoft-graph-mailer` 7.4.x and `symfony/http-client`.

- [ ] **Step 2: Write the failing tests** (a `MockHttpClient` with a response queue. The first response is always the token `200 {"access_token":"t","expires_in":3600}`.)
  - `test_sends_to_the_sender_mailbox`: queue token + `202`. Sending an `Email` from `noreply@example.com` hits `POST https://graph.microsoft.com/v1.0/users/noreply@example.com/sendMail` with `Authorization: Bearer t`. The token request went to `https://login.microsoftonline.com/<tenant>/oauth2/v2.0/token`.
  - `test_retries_transient_errors_then_succeeds`: token, `503`, `202` → sends, 3 requests total.
  - `test_gives_up_after_three_retries`: token, then `503` ×4 → throws `HttpTransportException`, 5 requests total.
  - `test_retries_429_and_timeouts`: token, `429`, a `MockResponse` with `['error' => 'timeout']`, `202` → sends.
  - `test_does_not_retry_permanent_errors`: token, `403 {"error":{"code":"ErrorAccessDenied"}}` → throws, message contains `ErrorAccessDenied`, 2 requests total. The same for `400`.
  - `test_retries_the_token_request`: `503`, token, `202` → sends.

- [ ] **Step 3: Run them to see them fail**
  Run: `docker compose exec -T backend php artisan test --filter=GraphTransportFactoryTest`
  Expected: FAIL (class not found).

- [ ] **Step 4: Implement `GraphTransportFactory::make()`**
  - Build `new RetryableHttpClient($base->withOptions(['timeout' => 5]), new GenericRetryStrategy([0, 429, 500, 502, 503, 504], $this->delayMs, 2.0, 5000, 0.0), 3)`. `$base` is the injected client or `HttpClient::create()`.
  - Then `new TokenManager('graph.microsoft.com', 'login.microsoftonline.com', $config->tenantId, $config->clientId, $config->clientSecret, $retrying)` and `new MicrosoftGraphApiTransport('graph.microsoft.com', $tokenManager, false, $retrying)`.
  - Plain status ints in the codes list mean "all methods", which is how POST gets retried. Check this against `GenericRetryStrategy` in vendor. If it differs, pass `[code => ['POST', ...]]`.
  - `Retry-After` is honoured by `RetryableHttpClient` and capped by `maxDelayMs`.

- [ ] **Step 5: Run the tests**
  Run: `docker compose exec -T backend php artisan test --filter=GraphTransportFactoryTest`
  Expected: PASS.

- [ ] **Step 6: Stop for the user to commit**

---

### Task 3: The `integrations` mail driver and send status

**Files:**
- Create: `backend/database/migrations/2026_12_05_100000_add_mail_status_to_integrations_table.php`
- Create: `backend/app/Integrations/Mail/IntegrationMailTransport.php`
- Modify: `backend/app/Models/Integration.php` (casts for the new columns)
- Modify: `backend/app/Providers/AppServiceProvider.php`
- Modify: `backend/config/mail.php`, `backend/.env.example`
- Test: `backend/tests/Feature/Integrations/IntegrationMailTransportTest.php`

**Interfaces:**
- Consumes: `IntegrationRegistry::usableMailConfig()` (Task 1), `GraphTransportFactory::make()` (Task 2).
- Produces:
  - Columns `mail_last_success_at` (timestamp, nullable), `mail_last_failure_at` (timestamp, nullable), `mail_last_error` (text, nullable), cast to `datetime` / `datetime` / string on `Integration`.
  - `IntegrationMailTransport extends AbstractTransport`, with `__toString()` returning `'integrations'`.
  - `IntegrationMailTransport::sendThroughGraph(RawMessage $message, MailConfig $config, ?Envelope $envelope = null): ?SentMessage`. This is public and used by Task 4's test send. It forces From, records status and rethrows on failure.
  - Mailer `integrations` in `config/mail.php` (`['transport' => 'integrations']`). `'default' => env('MAIL_MAILER', 'integrations')`. `'fallback_mailer' => env('MAIL_FALLBACK_MAILER', 'log')` at the top level of `config/mail.php`.

- [ ] **Step 1: Write the failing tests** (bind `GraphTransportFactory` with a `MockHttpClient` and `delayMs: 0`. Set `config(['mail.default' => 'integrations'])` in `setUp`, because phpunit.xml forces `array`. Set `mail.fallback_mailer` to `array`.)
  - `test_sends_through_graph_when_mail_is_usable`: `Mail::raw('hi', fn ($m) => $m->to('a@example.com')->from('someone@else.com'))` → the Graph request body's `message.from.emailAddress.address` is `noreply@example.com` and the name is the configured name. `mail_last_success_at` is set.
  - `test_uses_the_fallback_when_mail_is_off`: `mail_enabled = false` → no HTTP requests, and the `array` fallback mailer has 1 message.
  - `test_uses_the_fallback_when_credentials_are_unreadable`: garbage `credentials` → fallback, no exception.
  - `test_sign_in_off_does_not_stop_mail`: `enabled = false`, `mail_enabled = true` → Graph.
  - `test_records_failure_after_retries`: token + `403` → `Mail::raw()` throws `TransportException`. `mail_last_failure_at` is set, `mail_last_error` contains `ErrorAccessDenied` and is ≤ 500 characters. `mail_last_success_at` is unchanged.
  - `test_success_after_failure_keeps_failure_history`: both timestamps are kept, and success is newer.
  - `test_status_survives_a_settings_save`: record a success, then save via the writer → `mail_last_success_at` is still set.
  - `test_new_credentials_build_a_new_graph_transport`: change the secret between two sends → two token requests. With the same values → one token request.

- [ ] **Step 2: Run them to see them fail**
  Run: `docker compose exec -T backend php artisan test --filter=IntegrationMailTransportTest`
  Expected: FAIL.

- [ ] **Step 3: Implement**
  - Migration with the three columns (`down()` drops them).
  - `IntegrationMailTransport::doSend(SentMessage $message)`:
    - Call `usableMailConfig()`.
    - If null: send `$message->getOriginalMessage()` with `$message->getEnvelope()` through `app('mail.manager')->mailer(config('mail.fallback_mailer'))->getSymfonyTransport()`.
    - Otherwise: `sendThroughGraph()`.
    - Cache Graph transports in a private array keyed by `MailConfig::fingerprint()`.
  - `sendThroughGraph()`:
    - Clone the `Email`, `->from(new Address($config->fromAddress, $config->fromName ?? ''))`, then build a new `Envelope` with sender = that address and the original recipients.
    - Send through the Graph transport.
    - On success: update `mail_last_success_at = now()` with `Integration::query()->where('key', $config->integrationKey)->update([...])`.
    - On a `TransportExceptionInterface`: update `mail_last_failure_at` and `mail_last_error = Str::limit($e->getMessage(), 500, '')`, then rethrow.
  - `AppServiceProvider::boot()`: `Mail::extend('integrations', fn () => app(IntegrationMailTransport::class))`. Register `GraphTransportFactory` as a singleton in `register()`.
  - `config/mail.php` and `.env.example`: `MAIL_MAILER=integrations`, `MAIL_FALLBACK_MAILER=log`.

- [ ] **Step 4: Run all integration tests**
  Run: `docker compose exec -T backend php artisan test --filter=Integrations`
  Expected: PASS.

- [ ] **Step 5: Stop for the user to commit.** Remind the user that a production `.env` with `MAIL_MAILER=log` must change to `integrations`, and to run `php artisan migrate`.

---

### Task 4: Email section on the view page

**Files:**
- Modify: `backend/app/Filament/Pages/IntegrationView.php`
- Create: `backend/app/Integrations/Mail/TestEmail.php` (`final class TestEmail { static toSymfony(string $to): Email }`: subject "Test email from <site name>", plain-text body saying email is working and naming the sender)
- Test: `backend/tests/Feature/Integrations/IntegrationViewMailTest.php`

**Interfaces:**
- Consumes: `MicrosoftIntegration::mailIsSetUp()/mailIsUsable()/mailTenant()/mailInstructions()`, `IntegrationMailTransport::sendThroughGraph()`, the status columns.
- Produces: Livewire actions `editMail`, `sendTestEmail`, `turnOnMail`, `turnOffMail`, and header actions renamed to `Turn on sign-in` / `Turn off sign-in` (action names `turnOn` / `turnOff` are unchanged).

- [ ] **Step 1: Write the failing tests** (Livewire tests in the style of `IntegrationViewTest`, with the `GraphTransportFactory` mock):
  - `test_email_section_shows_settings_and_no_emails_yet`.
  - `test_last_send_shows_failure_when_newer_than_success`: assert "Last failure: 5 Dec 2026, 14:02" and the error text. When success is newer, assert "Last successful: 5 Dec 2026, 14:10".
  - `test_send_test_email_goes_through_graph_even_when_mail_is_off`: the request goes to the signed-in user's address, with a success notification.
  - `test_send_test_email_failure_shows_the_graph_error`: a persistent danger notification containing `ErrorAccessDenied`.
  - `test_turn_on_mail_requires_a_successful_test`: on failure `mail_enabled` stays false. On success it becomes true.
  - `test_turn_off_mail_only_changes_mail_enabled`.
  - `test_edit_mail_prefills_the_single_tenant_and_saves_through_the_writer`.
  - `test_header_actions_are_labelled_for_sign_in`.
  - `test_non_super_admins_cannot_call_mail_actions` (403).

- [ ] **Step 2: Run them to see them fail**
  Run: `docker compose exec -T backend php artisan test --filter=IntegrationViewMailTest`
  Expected: FAIL.

- [ ] **Step 3: Implement**
  - Section "Email" (key `email`) after "New users".
    - Entries: Status (On/Off), Sender (`Name <address>`), Tenant, Last send (rules in spec §5).
    - A collapsible Markdown help section from `mailInstructions()`, rendered with `SignInForm::markdown()`.
    - Section header actions: Edit (via the existing `editAction()` helper, with fields `settings.mail_from_address`, `settings.mail_from_name` and `settings.mail_tenant`; tenant prefilled from `mailTenant()`), Send test email, and Turn on email / Turn off email (shown according to state).
    - Turn on requires `mailIsSetUp()`. Otherwise it is disabled with a tooltip "Add a sender first".
  - Test send / turn on: build the config with `mailConfig($stored, ignoreSwitch: true)` and call `sendThroughGraph()` with a Symfony `Email` built by `TestEmail::toSymfony(string $to): Email` (subject and body as above). On `TransportExceptionInterface`: a persistent danger notification "Test email failed" with the message. Turn on then calls `save(['settings' => ['mail_enabled' => true]])`.
  - Turn off: `requiresConfirmation()`, modal text "Emails will stop being sent through Microsoft 365 until it is turned on again. The setup is kept.", then `save(['settings' => ['mail_enabled' => false]])`.
  - Header: labels "Turn on sign-in" / "Turn off sign-in". The `turnOff` modal text is unchanged.
  - The "Secret expires soon" badge gets a tooltip: "Sign-in and email stop working when the secret expires."

- [ ] **Step 4: Run all integration tests**
  Run: `docker compose exec -T backend php artisan test --filter=Integrations`
  Expected: PASS.

- [ ] **Step 5: Stop for the user to commit**

---

### Task 5: Index card capabilities and README

**Files:**
- Modify: `backend/app/Filament/Pages/Integrations.php`, `backend/resources/views/filament/pages/integrations.blade.php`
- Modify: `README.md` (Integrations row, plus a new "Sending email with Microsoft 365" section after "Sign in with Microsoft 365")
- Test: `backend/tests/Feature/Integrations/IntegrationsPageTest.php` (extend)

**Interfaces:**
- Consumes: `IntegrationRegistry::mailFor()`, `mailIsUsable()`.
- Produces: the card `capabilities` key becomes `array<int, array{label: string, on: bool}>`: `['label' => 'Sign-in', 'on' => <sign-in On>]` and, for mail integrations, `['label' => 'Email', 'on' => mailIsUsable()]`.

- [ ] **Step 1: Write the failing tests:** `test_card_lists_sign_in_and_email_capabilities_with_state` (email off → shown as off; on → shown as on), `test_card_description_mentions_email`.
- [ ] **Step 2: Run them to see them fail:** `docker compose exec -T backend php artisan test --filter=IntegrationsPageTest` → FAIL.
- [ ] **Step 3: Implement** the capabilities array and render each capability with a check (on) or a muted dash (off) in the blade view. In the README:
  - Change the "Integrations" feature row to "sign-in and admin email with Microsoft 365".
  - Add a short section: what it does, the Entra/Exchange steps (point to the in-app help), `MAIL_MAILER=integrations` / `MAIL_FALLBACK_MAILER`, and that mail falls back to the log when email is off.
  - Generic wording only.
- [ ] **Step 4: Run the full suite:** `docker compose exec -T backend php artisan test` → PASS.
- [ ] **Step 5: Stop for the user to commit**
