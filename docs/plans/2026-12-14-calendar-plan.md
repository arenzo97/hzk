# Calendar, people and rota refactor: implementation plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task by task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** (Task 13 also adds a demo seeder with fake emails.) A shared, permission-based Calendar is the hub for each team's information. Rota dates point at calendar entries. Section members can be people without an account. Teams add text modules and share them one way. Rotas gain a trust-based public link, an "unavailable only" mode and per-assignment notes.

**Architecture:** There are three stages, and each one leaves the app working.
1. **People.** Who serves is re-keyed from `users` to a new `people` record with an optional account.
2. **Calendar.** Entries and series are added, and `rota_dates` becomes a link (rota, calendar entry).
3. **Modules and the UI.** Per-team modules behind a `CalendarModuleType` contract, read through `CalendarDirectory`. Then the Calendar and Calendar settings tabs, the calendar manager page and admin resource, the public rota, availability mode and assignment notes.

The rota migrations are **edited in place** because nothing has shipped yet (owner).

**Tech stack:** Laravel 12, Filament 4 (admin and portal panels), Livewire 3, Shield (spatie permissions), Pest on SQLite, plus checks on a throwaway PostgreSQL database.

**Spec:** `docs/plans/2026-12-14-calendar-design.md`. Acceptance scenarios are in issue #79. The rota background is in `docs/plans/2026-12-13-rota-mvp-design.md`.

## Global constraints

- Branch `hzk-37-calendar`, which ships inside PR #70.
- **Never push. Never run `gh` write commands.** Commit only if the owner has allowed it for this run; otherwise stop after each reviewed task. No Claude attribution in commits.
- Tests run in Docker: `docker compose exec -T backend php artisan test …`. Ignore host PHP. TDD: write the failing test first.
- **Edit the `2026_12_13_*` portal and rota migrations in place.** `users` is shipped, so it gets a **new** migration.
- Never run destructive commands against the dev database `church`. For PostgreSQL checks, run `docker compose exec -T db createdb -U postgres <tmp>`, then `docker compose exec -T -e DB_DATABASE=<tmp> backend php artisan migrate`, then run the tests the same way, then `dropdb`.
- Portal authorisation lives in services and is based on membership or permissions. **Never use `Gate`/policies for section rules**, because Shield's `Gate::before` lets super_admin bypass them. A non-member gets a 404.
- Docs stay generic: "Project Hezekiah", with no organisation name or real domain. Shell commands in docs have no `#` comments.
- New permission: `Manage:CalendarEntry`. This is the Shield name for the design's "Manage calendar". It's added as a custom method on `CalendarEntryResource` in `config/filament-shield.php`, like `manageAllMembers`.
- Exact values:
  - assignment note: at most **80** characters;
  - series horizon: **12 months**;
  - text-module links: `http`, `https` and `mailto` only, with `target="_blank" rel="noopener noreferrer"`;
  - `availability_mode` is `available_unavailable` (default) or `unavailable_only`;
  - availability `source` is `portal` (default) or `public_link`;
  - `public_shares.kind` is `view` (default) or `public_rota`;
  - public rota route: `/r/{token}` on the portal host.
- Shared test helper: `Tests\Support\Members::add(PortalSection $section, User|Person $who, PortalRole $role = PortalRole::Member, array $tags = []): Person`. Every test that attaches members uses it.

## Review focus

1. **The same person twice.** Inviting an email that already belongs to a non-account person, or to a user, must link to that record and never create a second person or user. Tested in Task 2.
2. **An entry moved or deleted under a published rota.** Members still see the old published version until Publish changes, the diff lists the affected people, and nothing crashes on a missing entry. Tested in Task 5.
3. **A shared module leaking.** A shared module must not appear on entries the viewer's section isn't linked to, or for a section the module wasn't shared with. ViewAll and Manage:CalendarEntry holders who aren't members must not see module content. Tested in Task 7.
4. **The public link.** It must not reveal account holders, emails, phones, tags or drafts. It must not accept a person id from another section or an account holder (a tampered id gives 404). A revoked token gives 404. Tested in Task 10.
5. **Text HTML.** `<script>`, `onclick`, `javascript:` links and `<iframe>` are stripped on save and on output. Bare URLs become safe links. Tested in Task 7.

---

## Stage 1: People

### Task 1: People and the re-keyed membership

**Files:**
- Create:
  - `backend/database/migrations/2026_12_13_099999_create_people_table.php`
  - `backend/database/migrations/2026_12_14_000000_add_person_id_to_users_table.php`
  - `backend/app/Models/Person.php`
  - `backend/database/factories/PersonFactory.php`
  - `backend/app/Portal/People/People.php`
  - `backend/tests/Support/Members.php`
  - `backend/tests/Feature/People/PersonModelTest.php`
- Modify:
  - `2026_12_13_100001_create_portal_section_user_table.php`: rename the table to `portal_section_person`, key it by `person_id`, unique (`portal_section_id`, `person_id`).
  - `2026_12_13_100006_add_tags_to_portal_section_user.php`: point it at the new table.
  - `app/Models/PortalMembership.php`: `$table = 'portal_section_person'`.
  - `app/Models/PortalSection.php`: `members()` and `admins()` now relate to `Person`.
  - `app/Models/User.php`: add `person()`; `portalSections()` goes through `person_id`.
  - `app/Portal/Sections/SectionDirectory.php`, `SectionMembers.php`, `app/Portal/Tags.php`, `app/Filament/Portal/Pages/SectionMembersPage.php`, `app/Filament/Resources/PortalSections/RelationManagers/MembersRelationManager.php`, `app/Filament/Support/SectionMemberFields.php`.
  - Every test that attaches members (24 files): switch to `Members::add`.
  - `composer.json` autoload-dev, only if `Tests\` doesn't already map `tests/`.

**Interfaces:**
- Produces:
  - `people`: `id, first_name, last_name, email? (unique), phone?, created_by? (users, nullOnDelete), timestamps`.
  - `users.person_id`: nullable, unique, FK `people` nullOnDelete. *(Implementation choice: the link lives on `users` so that `User::portalSections()` stays a real `belongsToMany` relation. The design's "optional link" is unchanged.)*
  - `Person`:
    - `user(): HasOne`
    - `sections(): BelongsToMany` (pivot `PortalMembership`, with `role`, `tags`, `invited_by`)
    - `name` attribute
    - `hasAccount(): bool`
    - uses `Notifiable`
    - `routeNotificationForMail(): ?string` returns the email
  - `User`:
    - `person(): BelongsTo`
    - `portalSections()` = `belongsToMany(PortalSection, 'portal_section_person', 'person_id', 'portal_section_id', 'person_id')`
    - `portalRoleIn()` behaves as before
  - `People::forUser(User $user): Person`: returns the linked person, or creates one from the user's name and email and links it (in a transaction).
  - `People::findByEmail(string $email): ?Person`.
  - People are created **on demand** (when a user is first added to a section, or by `forUser`), not for every user. *(My call. Admin-only users never need one.)*
  - `PortalSection::members()`: `belongsToMany(Person::class, 'portal_section_person')->using(PortalMembership::class)->withPivot(['role','tags','invited_by'])->withTimestamps()`.

- [ ] **Step 1: Write failing tests** in `tests/Feature/People/PersonModelTest.php`:
  - `forUser creates and links a person once`: call it twice, get the same id, and `$user->fresh()->person_id` equals it.
  - `a user's portalSections go through their person`: `Members::add($section, $user)`, then `$user->portalSections()->pluck('id')` equals `[$section->id]`.
  - `portalRoleIn reads the person's membership role`.
  - `a person without an account has no user`: `hasAccount()` is false.
  - `a person routes mail to their email`, and is null without one.
- [ ] **Step 2:** Run `docker compose exec -T backend php artisan test tests/Feature/People`. Expect FAIL: class `Person` not found.
- [ ] **Step 3:** Add the migrations, models, factory, `People` and `Members` helper. Re-point `PortalSection`, `User`, `SectionDirectory`, `SectionMembers`, `Tags`, the Members page and the admin relation manager at people.
  - `SectionMembers` methods that took `User $member` now take `Person $member`. The `User $actor` and `User $invitedBy` parameters are unchanged.
  - `invite()` resolves the person through `People::forUser`.
- [ ] **Step 4:** Update every test that attaches members to use `Members::add`.
- [ ] **Step 5:** Run `docker compose exec -T backend php artisan test`. Expect everything to pass.
- [ ] **Step 6:** Commit with `refactor: key section memberships to people`.

### Task 2: Members without an account

**Files:**
- Modify:
  - `app/Portal/Sections/SectionMembers.php`
  - `app/Filament/Portal/Pages/SectionMembersPage.php` and its view `resources/views/filament/portal/section-members.blade.php`
  - `app/Filament/Resources/PortalSections/RelationManagers/MembersRelationManager.php`
- Test: `tests/Feature/People/MembersWithoutAccountTest.php`

**Interfaces:**
- Consumes: `Person`, `People`, `Members::add` (Task 1).
- Produces:
  - `SectionMembers::addWithoutAccount(PortalSection $section, string $firstName, string $lastName, ?string $email, ?string $phone, User $actor): Person`.
    - Throws `InvalidArgumentException('That email belongs to someone already. Invite them instead.')` when the email matches a user.
    - When it matches an account-less person, it reuses that person.
  - `SectionMembers::inviteExisting(PortalSection $section, Person $person, string $email, User $invitedBy): InviteResult`. It creates a pending user, links it with `users.person_id`, and sends the usual invite.
  - `invite()` with an email that matches an account-less person links a new user to **that** person.
  - `changeRole(..., PortalRole::Admin)` on a person without an account throws `InvalidArgumentException('Only people with an account can be Portal Admins.')`.
  - Removing a member, then `People::pruneOrphan(Person $p): void`: deletes the person only when they have no sections and no user.

- [ ] **Step 1: Write failing tests:**
  - `adds a member without an account`: the person exists, is in the section, and `users` count is unchanged.
  - `reuses an account-less person with the same email`.
  - `refuses an email that belongs to a user`.
  - `invite links a new account to the existing person`: same person id; the person's `user` is pending.
  - `invite with an account-less person's email links rather than duplicates`.
  - `account-less people cannot be made Portal Admin`.
  - `removing the last section deletes an orphan account-less person, but keeps one with an account`.
  - Livewire: on `SectionMembersPage`, the "Add without account" action as a Portal Admin creates the person. A plain member doesn't see it.
  - Admin: the relation manager's "Add without account" action works for `Update:PortalSection`.
- [ ] **Step 2:** Run `… test tests/Feature/People/MembersWithoutAccountTest.php`. Expect FAIL.
- [ ] **Step 3:** Implement the service methods.
  - Add a header action **Add without account** (first name, last name, optional email and phone) to the portal Members page and the admin relation manager.
  - Add a row action **Invite** to account-less rows (needs an email; it's prefilled from the person).
  - In the members list, show "No account" as a gray badge.
- [ ] **Step 4:** Run the same command. Expect PASS. Then run the whole suite. Expect PASS.
- [ ] **Step 5:** Commit with `feat: section members without an account`.

### Task 3: Rotas keyed to people, with emails to anyone with an email

**Files:**
- Modify the migrations in place:
  - `2026_12_13_100010_create_rota_availabilities_table.php`: `person_id` instead of `user_id`; unique (`rota_date_id`, `person_id`).
  - `…100011_create_rota_assignments_table.php` and `…100014_add_null_role_unique_index…`: `person_id`.
  - `…100012_create_rota_published_assignments_table.php`: `person_id`.
- Modify:
  - `app/Models/RotaAvailability.php`, `RotaAssignment.php`, `RotaPublishedAssignment.php`: `person()` instead of `user()`.
  - `app/Portal/Rotas/{RotaAvailability,RotaBuilder,RotaPublisher,RotaStats,RotaCleanup,PublishedRotaTable}.php`
  - `app/Livewire/Portal/{RotaAvailabilityTable,RotaBuildGrid,RotaMonthGrid}.php` and their views
  - `app/Mail/Rota*.php`, `app/Mail/RotaMailLines.php`, `app/Notifications/Rota*.php`
  - `resources/views/portal/share.blade.php`
  - `tests/Feature/Rota/*`
- Test: `tests/Feature/Rota/RotaPeopleTest.php`

**Interfaces:**
- Consumes: `Person`, `People::forUser` (Task 1).
- Produces:
  - `RotaBuilder::assign(RotaDate $date, Person $person, ?RotaRole $role): RotaAssignment`
  - `RotaBuilder::unassign(RotaDate $date, Person $person, ?RotaRole $role): void`
  - `RotaBuilder::candidateGroups(...)` returns `Person` models.
  - `RotaAvailability::set(RotaDate $date, Person $person, ?AvailabilityStatus $status): void`, and the same for `cycle`.
  - `RotaAvailability::forMember(Rota $rota, Person $person): array`
  - `RotaCleanup::memberLeft(PortalSection $section, Person $person): void`
  - `PublishedRotaTable` cells are `array{name: string, person_id: int}`; `mine(int $personId)`.
  - Livewire actions take `int $personId`. The signed-in member acts as `People::forUser(auth()->user())`.
  - Notifications are sent with `RotaPublisher::notifyPerson(Person $p, Notification $n): void`:
    - If the person has a user, it calls `$user->notify($n)` (mail plus the bell, as today).
    - Else if they have an email, it calls `$person->notify($n)` (mail only).
    - Otherwise it skips them.
  - Mail and notification `toMail` methods accept `User|Person $notifiable` and use `->name` and the routed email.
  - The bell-only `RotaAnnouncementNotification` goes to users only.
  - The availability-request email goes to account-less people only once Task 10 adds the public link. Until then it goes to account holders only.

- [ ] **Step 1: Write failing tests:**
  - `an account-less person can be assigned and published`.
  - `publish emails an account-less person who has an email`: `Notification::assertSentTo($person, RotaPublishedNotification::class)`.
  - `publish skips an account-less person without an email` and doesn't fail.
  - `the bell announcement only goes to account holders`.
  - `the share page lists account-less people by name`.
  - `memberLeft clears a person's future rows`.
- [ ] **Step 2:** Run `… test tests/Feature/Rota/RotaPeopleTest.php`. Expect FAIL.
- [ ] **Step 3:** Re-key the migrations, models, services, Livewire, mails and views. Update the existing rota tests to use people.
- [ ] **Step 4:** Run `… test tests/Feature/Rota tests/Feature/People tests/Feature/Portal`. Expect PASS. Then the whole suite. Expect PASS.
- [ ] **Step 5:** Commit with `refactor: rotas keyed to people; email account-less people`.

## Stage 2: Calendar and the rota link

### Task 4: Calendar entries, series and the Manage calendar permission

**Files:**
- Create:
  - Migrations:
    - `2026_12_13_099000_create_calendar_series_table.php`
    - `…099001_create_calendar_series_section_table.php`
    - `…099002_create_calendar_entries_table.php`
    - `…099003_create_calendar_entry_section_table.php`
  - Models: `app/Models/CalendarSeries.php`, `app/Models/CalendarEntry.php`
  - Factories for both.
  - `app/Enums/CalendarEntryType.php` (`Event = 'event'`, `Holiday = 'holiday'`)
  - `app/Portal/Calendar/CalendarEntries.php`, `app/Portal/Calendar/CalendarSeriesService.php`
  - `app/Console/Commands/ExtendCalendarSeries.php`
  - Tests: `tests/Feature/Calendar/CalendarEntriesTest.php`, `tests/Feature/Calendar/CalendarSeriesTest.php`
- Modify:
  - `config/filament-shield.php`: `CalendarEntryResource::class => ['manage']`. The resource class itself is created in Task 9. Until then, `Manage:CalendarEntry` is created in tests with `Permission::findOrCreate`.
  - `app/Models/User.php`: portal access also for `Manage:CalendarEntry`.
  - `routes/console.php`: schedule `calendar:extend-series` daily.

**Interfaces:**
- Produces:
  - `calendar_series`: `id, title, venue?, starts_at? (time), ends_at? (time), rule (json), starts_on (date), until? (date), owner_section_id? (nullOnDelete), created_by? (nullOnDelete), timestamps`.
  - `rule`: `{"freq":"weekly","interval":1,"weekday":7}` or `{"freq":"monthly","nth":1,"weekday":7}`, where `nth` is 1 to 4 or `-1` for last, and `weekday` is ISO 1 to 7.
  - `calendar_entries`: `id, calendar_series_id? (nullOnDelete), is_detached (bool, default false), type, date, starts_at?, ends_at?, title, venue?, owner_section_id? (nullOnDelete), created_by?, timestamps`, indexed (`date`).
  - `CalendarEntry`:
    - `sections(): BelongsToMany`
    - `series(): BelongsTo`
    - `ownerSection(): BelongsTo`
    - `isCentral(): bool` (owner null)
    - `isPast(): bool` (via `PortalTime::today()`)
  - `CalendarEntries`:
    - `canManageEntry(User $u, CalendarEntry $e): bool`. Holders of `Manage:CalendarEntry`: always. For a team entry owned by S: also S's Portal Admins (`SectionDirectory::canManageRotas`), and only if the entry isn't past.
    - `canCreateFor(User $u, ?PortalSection $owner): bool`
    - `create(User $by, array $data, ?PortalSection $owner): CalendarEntry`. `$data` holds `type, date, starts_at?, ends_at?, title, venue?, section_ids` (team entries are always linked to `$owner`; holidays get no sections).
    - `update(User $by, CalendarEntry $e, array $data): CalendarEntry`. It sets `is_detached = true` when the entry belongs to a series.
    - `delete(User $by, CalendarEntry $e): void`
    - `unlinkSection(User $by, CalendarEntry $e, PortalSection $s): void`. Deletes S's `rota_dates` and S's `calendar_texts` on that entry. Those tables don't exist until Tasks 5 and 7; each of those tasks adds its own cleanup to this method.
    - Every method throws `AuthorizationException` when not allowed, and `InvalidArgumentException` for past entries unless the caller holds `Manage:CalendarEntry`.
  - `CalendarSeriesService`:
    - `create(User $by, array $data, ?PortalSection $owner): CalendarSeries`. It generates entries from `starts_on` up to `min(until, today + 12 months)`.
    - `extend(CalendarSeries $s): int`: entries added.
    - `updateFollowing(User $by, CalendarEntry $from, array $data): CalendarSeries`. Splits at `$from->date`: the old series' `until` becomes the day before, and a new series takes the data. Its non-detached future entries are moved across and updated.
    - `deleteFuture(User $by, CalendarSeries $s): void`. Deletes today's and future entries, and keeps past ones.
    - `occurrences(array $rule, CarbonImmutable $from, CarbonImmutable $to): list<string>` (Y-m-d).
  - `calendar:extend-series` calls `extend()` on every series without a past `until`.

- [ ] **Step 1: Write failing tests:**
  - `CalendarSeriesTest`:
    - `weekly every Sunday` gives 4 or 5 dates in a month.
    - `every 2 weeks`.
    - `monthly first Sunday` and `monthly last Friday` over 3 months (exact dates).
    - `creates entries up to 12 months ahead`.
    - `extend adds the next month after time passes` (use `travelTo`) and is idempotent.
    - `series entries copy the series' sections`.
    - `updateFollowing splits the series and skips detached entries`.
    - `deleteFuture keeps past entries`.
  - `CalendarEntriesTest`:
    - `a Portal Admin creates a team entry linked to their section`.
    - `a Portal Admin cannot edit a central entry`.
    - `Manage:CalendarEntry holders create central entries and holidays`.
    - `holidays have no sections`.
    - `editing one series entry detaches it`.
    - `past entries are read-only except for Manage:CalendarEntry`.
    - `super_admin can manage via Manage:CalendarEntry`: grant it to the super_admin role in the test, as is done for `ManageAllMembers`.
    - `Manage:CalendarEntry alone grants portal access`.
- [ ] **Step 2:** Run `… test tests/Feature/Calendar`. Expect FAIL.
- [ ] **Step 3:** Implement the migrations, models, enum, services, command and schedule. Store times as `H:i`. Validation: `title` required, max 120; `venue` max 120; `ends_at` after `starts_at` when both are set.
- [ ] **Step 4:** Run `… test tests/Feature/Calendar`. Expect PASS.
- [ ] **Step 5:** Commit with `feat: calendar entries, series and Manage calendar permission`.

### Task 5: Rota dates point at calendar entries

**Files:**
- Modify:
  - `2026_12_13_100009_create_rota_dates_table.php`: `id, rota_id, calendar_entry_id (cascade), completed_at?, timestamps`, unique (`rota_id`, `calendar_entry_id`).
  - Delete `2026_12_13_100015_add_completed_at_to_rota_dates.php`, since it's folded in.
  - `…100012_create_rota_published_assignments_table.php`: add `calendar_entry_id?` (nullOnDelete) and drop `notes`.
  - `app/Models/RotaDate.php`: `entry(): BelongsTo`, plus `date` and `label` accessors that read the entry's date and title. `label` and `notes` are no longer fillable.
  - `database/factories/RotaDateFactory.php`: creates an entry linked to the rota's section.
  - `app/Portal/Rotas/RotaCalendar.php`, `RotaBuilder.php`, `RotaPublisher.php`, `RotaStats.php`, `RotaSummary.php`, `RotaCleanup.php`, `RotaAvailability.php`, `PublishedRotaTable.php`
  - `app/Livewire/Portal/RotaMonthGrid.php`, its view, and `RotaBuildGrid.php`
  - `app/Portal/Calendar/CalendarEntries.php`: `unlinkSection` also deletes that section's rotas' `rota_dates` on the entry.
  - `app/Filament/Portal/Pages/SectionRotasPage.php`: the "New rota" form no longer touches dates.
  - `tests/Feature/Rota/*`
- Test: `tests/Feature/Rota/RotaCalendarEntriesTest.php`

**Interfaces:**
- Consumes: `CalendarEntry`, `CalendarEntries`, `CalendarSeriesService` (Task 4).
- Produces:
  - `RotaCalendar::toggleEntry(Rota $rota, CalendarEntry $entry): ?RotaDate`. The entry must be linked to the rota's section and not past; otherwise `InvalidArgumentException`.
  - `RotaCalendar::addSeries(Rota $rota, CalendarSeries $series): int`. Adds its future entries that are linked to the section. It's a one-off.
  - `RotaCalendar::createTeamEntry(Rota $rota, User $by, array $data): RotaDate`
  - `RotaCalendar::createTeamSeries(Rota $rota, User $by, array $data): int`
  - `RotaCalendar::month(Rota $rota, int $year, int $month)`: each day now holds `entries: list<array{entry: CalendarEntry, rotaDate: ?RotaDate}>` instead of `rotaDate`.
  - `updateDate` and `addPattern` are removed.
  - Date filters (`whereDate('date', …)` on `rota_dates`) join `calendar_entries`. Add a `RotaDate::scopeFrom(Builder $q, string $ymd)` scope.
  - The publisher snapshot sets `calendar_entry_id`, `date` = entry date, `label` = entry title.
  - `pendingChanges` treats a changed date or title for a person's row as a change for that person.
  - `dateStatus` and `rota_dates` are ordered by entry date and then `starts_at`.

- [ ] **Step 1: Write failing tests:**
  - `toggling an entry adds and removes a rota date`.
  - `cannot add an entry not linked to the section`.
  - `cannot add a past entry`.
  - `a rota can cover two entries on the same day`.
  - `addSeries adds the series' future entries once`.
  - `createTeamEntry creates an entry owned by and linked to the section`.
  - `moving a published entry shows in pending changes for the people on it`.
  - `retitling a published entry shows in pending changes`.
  - `deleting an entry removes its rota dates; the snapshot keeps the row until Publish changes, which reports it removed`.
  - `unlinking the section from an entry removes the section's rota dates on it`.
  - `the published table reads label from the entry title at publish time`.
- [ ] **Step 2:** Run `… test tests/Feature/Rota/RotaCalendarEntriesTest.php`. Expect FAIL.
- [ ] **Step 3:** Implement. In the dates mode of `RotaMonthGrid`:
  - each day shows the section's entries as chips (title, time);
  - clicking a chip toggles it in the rota;
  - header actions are **New entry** (date, times, title, venue, which calls `createTeamEntry`), **Add a series** (a select of series that have entries linked to the section) and **New repeating entry** (rule fields, which calls `createTeamSeries`).
  
  Remove the label and notes edit action.
- [ ] **Step 4:** Run `… test tests/Feature/Rota tests/Feature/Calendar`. Expect PASS. Then the whole suite. Expect PASS.
- [ ] **Step 5:** Run the **PostgreSQL check**: migrate a throwaway database, then run `tests/Feature/Rota tests/Feature/Calendar tests/Feature/People` against it. Expect PASS. Then drop the database.
- [ ] **Step 6:** Commit with `refactor: rota dates point at calendar entries`.

## Stage 3: Modules, the UI and rota extras

### Task 6: Modules, sharing and the module contract

**Files:**
- Create:
  - Migrations:
    - `2026_12_13_099004_create_calendar_modules_table.php`
    - `…099005_create_calendar_module_shares_table.php`
    - `…099006_create_calendar_texts_table.php`
  - Models: `CalendarModule`, `CalendarText`
  - `app/Enums/CalendarModuleKind.php` (`Rota = 'rota'`, `Text = 'text'`)
  - `app/Portal/Calendar/Modules/CalendarModuleType.php` (interface)
  - `app/Portal/Calendar/Modules/{ModuleTypes,TextModule,RotaModule}.php`
  - `app/Portal/Calendar/CalendarModules.php`
  - `app/Portal/Calendar/CalendarHtml.php`
  - Test: `tests/Feature/Calendar/CalendarModulesTest.php`
- Modify:
  - `app/Models/PortalSection.php`: a `booted()` `created` hook adds the default Rota module.
  - `CalendarEntries::unlinkSection`: deletes that section's `calendar_texts` on the entry.

**Interfaces:**
- Produces:
  - `calendar_modules`: `id, portal_section_id (cascade), kind, name (max 60), sort, timestamps`. A partial unique index means one `rota` per section. On SQLite, check it in the service.
  - `calendar_module_shares`: (`calendar_module_id`, `portal_section_id`), both cascade, unique.
  - `calendar_texts`: `id, calendar_module_id, calendar_entry_id (both cascade), body (text), updated_by? (users, nullOnDelete), timestamps`, unique pair.
  - `CalendarModuleType` (the design's contract):
    - `key(): string`
    - `forEntry(CalendarModule $module, CalendarEntry $entry): ?array`
    - `render(CalendarModule $module, CalendarEntry $entry): ?\Illuminate\Contracts\View\View`
  - `ModuleTypes::for(CalendarModule $m): CalendarModuleType`. It's the registry, with `rota` and `text`.
  - Data shapes:
    - `TextModule::forEntry` gives `['html' => string]`.
    - `RotaModule::forEntry` gives `['rotas' => list<array{name: string, roles: list<array{name: ?string, people: list<array{name: string, note: ?string}>}>}>]`. It reads **only** `rota_published_assignments` for the module's section's published rotas, where `calendar_entry_id` = the entry.
  - `CalendarModules`:
    - `canManage(User $u, PortalSection $s): bool`: the same rule as `SectionDirectory::canManageMembers`.
    - `addText(User $u, PortalSection $s, string $name): CalendarModule`
    - `rename(User $u, CalendarModule $m, string $name): void`
    - `reorder(User $u, PortalSection $s, array $moduleIds): void`
    - `delete(User $u, CalendarModule $m): void`: throws for `rota`.
    - `shareWith(User $u, CalendarModule $m, array $sectionIds): void`: active sections other than the owner only.
    - `saveText(User $u, CalendarModule $m, CalendarEntry $e, ?string $html): void`. Only the module section's Portal Admins may save, and only on an entry linked to that section that isn't past. Blank deletes the row.
  - `CalendarHtml::clean(?string $html): ?string`:
    - runs `Str::sanitizeHtml`;
    - keeps `p, br, strong, em, ul, ol, li, a`;
    - keeps `a[href]` only for `http`, `https` and `mailto`, and adds `target="_blank" rel="noopener noreferrer"`;
    - auto-links bare `http(s)://` URLs in text nodes.
    
    It runs on save and on output.

- [ ] **Step 1: Write failing tests:**
  - `a new section gets one private Rota module`.
  - `a second Rota module is refused`.
  - `the Rota module cannot be deleted`.
  - `Portal Admins add, rename, reorder and delete text modules; members cannot`.
  - `shareWith ignores the owner section and inactive sections`.
  - `saveText requires a linked, non-past entry and a Portal Admin of the module's section`.
  - `blank text deletes the row`.
  - `CalendarHtml strips script, on* attributes, iframes and javascript: links`.
  - `CalendarHtml autolinks bare URLs` (e.g. `https://youtu.be/abc`).
  - `links get target _blank and rel noopener`.
  - `RotaModule::forEntry reads the published snapshot only, not draft assignments`, including notes and several people in one role.
  - `TextModule::forEntry returns cleaned html`.
- [ ] **Step 2:** Run `… test tests/Feature/Calendar/CalendarModulesTest.php`. Expect FAIL.
- [ ] **Step 3:** Implement. The `note` column used by `RotaModule` arrives in Task 12; until then return `note => null`.
- [ ] **Step 4:** Run the same command. Expect PASS.
- [ ] **Step 5:** Commit with `feat: calendar modules, sharing and module contract`.

### Task 7: CalendarDirectory, who sees what

**Files:**
- Create:
  - `app/Portal/Calendar/CalendarDirectory.php`
  - Test: `tests/Feature/Calendar/CalendarVisibilityTest.php`

**Interfaces:**
- Consumes: Tasks 4 and 6.
- Produces:
  - `CalendarDirectory::entriesFor(User $viewer, PortalSection $section, CarbonImmutable $from, CarbonImmutable $to): Collection<CalendarEntry>`.
    - It returns entries linked to `$section`, plus all holidays, in the range, ordered by date and then `starts_at`.
    - It goes through `SectionDirectory::findForUser`-style visibility; it 404s otherwise.
  - `CalendarDirectory::modulesFor(User $viewer, PortalSection $section, CalendarEntry $entry): list<array{module: CalendarModule, team: PortalSection, own: bool, data: array}>`. The rules:
    1. Return empty if the entry isn't linked to `$section` (holidays: empty).
    2. Include `$section`'s own modules, by `sort`.
    3. Then include modules of **other sections linked to the entry** that are shared with `$section`, ordered by section `sort`, then module `sort`.
    4. Skip modules whose `forEntry` is null.
    5. Return empty when the viewer is neither a member of `$section` nor a `ViewAll:PortalSection` holder. So a `Manage:CalendarEntry`-only viewer sees entry details only.
  - `CalendarDirectory::findEntry(User $viewer, PortalSection $section, int $entryId): CalendarEntry`: 404 unless it is in `entriesFor`'s scope.

- [ ] **Step 1: Write failing tests.** Use Music, Media and Ushers as in #79:
  - `members see entries linked to their section and holidays only`.
  - `own modules show; another team's private module does not`.
  - `a module shared with Media shows to Media on a shared entry`.
  - `a module shared with Media does not show on an entry Media isn't linked to`.
  - `sharing is one-directional`.
  - `Ushers with nothing shared see the entry and their own modules only`.
  - `ViewAll sees the section's view read-only`.
  - `a Manage:CalendarEntry holder who isn't a member sees no module content`.
  - `a tampered entry id from another section 404s`.
  - `unpublished rota changes are not shown`.
- [ ] **Step 2:** Run `… test tests/Feature/Calendar/CalendarVisibilityTest.php`. Expect FAIL.
- [ ] **Step 3:** Implement. Batch-load modules, shares and texts per call. Don't run a query per module.
- [ ] **Step 4:** Run the same command. Expect PASS.
- [ ] **Step 5:** Commit with `feat: calendar visibility rules`.

### Task 8: Section Calendar and Calendar settings tabs

**Files:**
- Create:
  - `app/Livewire/Portal/SectionCalendar.php` and `resources/views/livewire/portal/section-calendar.blade.php`
  - `app/Livewire/Portal/SectionCalendarSettings.php` and its view
  - `resources/views/filament/portal/partials/calendar-entry.blade.php` (pop-up content)
  - Test: `tests/Feature/Calendar/SectionCalendarTabsTest.php`
- Modify:
  - `app/Filament/Portal/Pages/SectionPage.php` and `resources/views/filament/portal/section.blade.php`: the tabs become `website`, `calendar` and `calendar-settings` (Portal Admins only), and `rotas` is removed. The header "Rotas" button stays.
  - `public/css/portal.css`
  - `tests/Feature/Portal/SectionTabsTest.php`

**Interfaces:**
- Consumes: `CalendarDirectory`, `CalendarModules`, `CalendarEntries`, `ModuleTypes`.
- Produces:
  - `SectionCalendar` (`#[Locked] sectionSlug`):
    - `view` is `agenda|month`;
    - `showPast` is a bool;
    - `openEntry(int $entryId)` and `saveText(int $moduleId, int $entryId, string $html)`;
    - a `newTeamEntryAction` and a `newEntryAction` (Manage:CalendarEntry).
    - Every action re-resolves through `CalendarDirectory`.
  - `SectionCalendarSettings`: `addModule(string $name)`, `rename(int $id, string $name)`, `reorder(array $ids)` (via `x-sortable`), `delete(int $id)` (the confirm names the module and says its notes on every entry are deleted), and `share(int $id, array $sectionIds)`.
- The calendar tab is visible to anyone who can see the section. It's empty-state friendly.

- [ ] **Step 1: Write failing tests:**
  - `the section shows Calendar instead of Rotas`.
  - `Calendar settings is only for Portal Admins`.
  - `the agenda lists upcoming entries with time, venue and team badges`.
  - `show past lists past entries`.
  - `opening an entry shows own and shared modules`, with the shared ones labelled by team.
  - `a Portal Admin saves a Setlist with links and it renders sanitised`.
  - `a member cannot save text` (404 or forbidden).
  - `a new team entry from the tab is linked to the section`.
  - `settings: add, rename, reorder, delete and share a module`.
  - `settings: the Rota module has no delete`.
- [ ] **Step 2:** Run `… test tests/Feature/Calendar/SectionCalendarTabsTest.php tests/Feature/Portal/SectionTabsTest.php`. Expect FAIL.
- [ ] **Step 3:** Implement.
  - **Agenda:** upcoming entries grouped by month, 50 per page with "Load more", and a month toggle that reuses the `portal-rota-month` styles.
  - **Pop-up:** opened with `@teleport('body')`, like the picker.
  - **Text editing:** Filament `RichEditor` with the toolbar `bold, italic, bulletList, orderedList, link`.
  - Layout follows the text sketch in the design ("Portal UI").
- [ ] **Step 4:** Run the same command. Expect PASS. Then the whole suite. Expect PASS.
- [ ] **Step 5:** Commit with `feat: section Calendar and Calendar settings tabs`.

### Task 9: Calendar manager page (portal) and Admin → Portal → Calendar

**Files:**
- Create:
  - `app/Filament/Portal/Pages/CalendarManager.php` and `resources/views/filament/portal/calendar-manager.blade.php`
  - `app/Filament/Resources/CalendarEntries/CalendarEntryResource.php`, with `Pages/{List,Create,Edit}CalendarEntry.php`, `Schemas/CalendarEntryForm.php` and `Tables/CalendarEntriesTable.php`
  - `app/Policies/CalendarEntryPolicy.php`
  - Tests: `tests/Feature/Calendar/CalendarManagerPageTest.php`, `tests/Feature/Portal/Admin/CalendarEntryResourceTest.php`
- Modify:
  - `app/Portal/PortalNavigation.php`: add a **Calendar** item before Support, only for `Manage:CalendarEntry`.
  - `config/filament-shield.php`: confirm the `manage` entry from Task 4.
  - `docs/aws/upgrade.md`: grant `Manage:CalendarEntry`.

**Interfaces:**
- Consumes: `CalendarEntries`, `CalendarSeriesService`.
- Produces:
  - **Portal page** `/calendar`: a 404 without `Manage:CalendarEntry`. A table of entries with filters (team, type, from date). Create and edit entries and series: type, date, times, title, venue and sections (a multi-select of active sections; hidden for holidays). For series entries, edit offers **This one** or **This and following**. Delete entry, and delete a series' future entries.
  - **Admin resource:** the same fields. The policy maps every ability to `Manage:CalendarEntry`. No module or text editing.

- [ ] **Step 1: Write failing tests:**
  - `the Calendar nav item and page are only for Manage:CalendarEntry`.
  - `creates a central entry linked to two sections`.
  - `creates a holiday with no sections`.
  - `creates a monthly-first-Sunday series`.
  - `edit this and following splits the series`.
  - `the admin resource lists and edits entries for Manage:CalendarEntry and is forbidden without it`.
  - `super_admin sees the admin resource`.
- [ ] **Step 2:** Run `… test tests/Feature/Calendar/CalendarManagerPageTest.php tests/Feature/Portal/Admin/CalendarEntryResourceTest.php`. Expect FAIL.
- [ ] **Step 3:** Implement. Run `shield:generate --all --panel=admin --option=permissions` only as the upgrade-doc step. In tests, create permissions with `Permission::findOrCreate`, as the existing tests do.
- [ ] **Step 4:** Run the same command. Expect PASS.
- [ ] **Step 5:** Commit with `feat: calendar manager page and admin calendar resource`.

### Task 10: Public rota (trust-based)

**Files:**
- Modify:
  - `2026_12_13_100013_create_public_shares_table.php`: add `kind` (string, default `view`) and index (`shareable_type`, `shareable_id`, `kind`).
  - `…100010_create_rota_availabilities_table.php`: add `source` (string, default `portal`).
  - `app/Portal/Shares/PublicShares.php`: add a `string $kind = 'view'` parameter to `activeFor`, `create` and `regenerate`. `resolve(string $token, string $kind = 'view')`.
  - `app/Portal/Rotas/RotaAvailability.php`: `set(..., string $source = 'portal')`.
  - `app/Portal/Rotas/RotaPublisher.php`: the availability request emails account-less people with an email when a `public_rota` share is active, using the public link. For account-less people, the published, changed and withdrawn emails link to the public rota link if one is active, and otherwise carry no link.
  - `app/Filament/Portal/Pages/RotaPage.php`: "⋯" menu actions **Make public** / **Copy public link** / **Turn off public link**.
  - `app/Livewire/Portal/RotaBuildGrid.php` and its view: a small marker on public-link availability.
  - `app/Providers/Filament/PortalPanelProvider.php`: route `r/{token}`, with `throttle:60,1`.
- Create:
  - `app/Livewire/Portal/PublicRota.php` and `resources/views/livewire/portal/public-rota.blade.php` (it uses the share page layout)
  - Test: `tests/Feature/Rota/PublicRotaTest.php`

**Interfaces:**
- Consumes: `People`, `RotaAvailability`, `PublishedRotaTable`, `RotaCalendar::month`.
- Produces: `PublicRota` with `#[Locked] string $token` and `?int $personId`.
  - `pick(int $personId)`: valid only for an account-less member of the rota's section, otherwise 404. Nothing is persisted between visits.
  - `setAvailability(int $rotaDateId, ?string $status)`: only while the rota is collecting availability, only for future dates of this rota, and it saves with `source = public_link`.
  - `back()`: returns to the picker.
  - The page uses names only. Account holders see "Have an account? Sign in" linking to the rota page.

- [ ] **Step 1: Write failing tests:**
  - `the picker lists only account-less members of the section`.
  - `picking an account holder or a person from another section 404s`.
  - `availability saves with source public_link`.
  - `cannot set availability when the rota isn't collecting, or for past dates`.
  - `the rota view shows only the published version`.
  - `the page shows no emails, phones or tags` (assert they're absent from the HTML).
  - `revoked or unknown token 404s`.
  - `a revisit starts at the picker`.
  - `the view share and the public rota link are revoked independently`.
  - `the builder marks public-link availability`.
  - `availability request emails account-less people with an email when public`.
  - `the route is throttled`.
- [ ] **Step 2:** Run `… test tests/Feature/Rota/PublicRotaTest.php`. Expect FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run `… test tests/Feature/Rota`. Expect PASS.
- [ ] **Step 5:** Commit with `feat: public rota link for people without an account`.

### Task 11: Availability mode

**Files:**
- Modify:
  - `2026_12_13_100007_create_rotas_table.php`: add `availability_mode` (string, default `available_unavailable`).
  - Create `app/Enums/AvailabilityMode.php` (`AvailableUnavailable = 'available_unavailable'`, `UnavailableOnly = 'unavailable_only'`).
  - `app/Models/Rota.php` (cast)
  - `app/Portal/Rotas/{RotaAvailability,RotaBuilder,RotaStats}.php`
  - `app/Livewire/Portal/{RotaMonthGrid,RotaAvailabilityTable,PublicRota}.php` and their views
  - `app/Filament/Portal/Pages/{SectionRotasPage,RotaPage}.php`: a mode select on create and in a "⋯" **Settings** action.
- Test: `tests/Feature/Rota/AvailabilityModeTest.php`

**Interfaces:**
- Produces:
  - `RotaAvailability::effective(Rota $rota, ?AvailabilityStatus $stored): ?AvailabilityStatus`. In `UnavailableOnly`, `Available` maps to `null` (Not set).
  - `RotaAvailability::cycle` in `UnavailableOnly` toggles `null` and `Unavailable` only.
  - `set()` refuses `Available` in that mode.
  - `candidateGroups` treats Not set as available in `UnavailableOnly`: Suggested, with no warning.
  - `RotaStats::for` returns the key `mode`. In `UnavailableOnly` it reports `unavailable` counts per date and per person instead of responded or not responded.

- [ ] **Step 1: Write failing tests:**
  - `unavailable-only offers Not set and Unavailable only` (cycle and set refuse Available).
  - `Not set counts as available in the picker`.
  - `stats report unavailable counts in unavailable-only`.
  - `switching mode keeps rows; Available reads as Not set and returns when switched back`.
  - `the public rota respects the mode`.
- [ ] **Step 2:** Run `… test tests/Feature/Rota/AvailabilityModeTest.php`. Expect FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run `… test tests/Feature/Rota`. Expect PASS.
- [ ] **Step 5:** Commit with `feat: unavailable-only availability mode`.

### Task 12: Assignment notes, docs and the final check

**Files:**
- Modify:
  - `…100011_create_rota_assignments_table.php` and `…100012_…published…`: add `note` (string 80, nullable).
  - `app/Portal/Rotas/RotaBuilder.php`: `setNote(RotaAssignment $a, ?string $note): void`, trimmed, with blank meaning null and more than 80 characters throwing.
  - `app/Portal/Rotas/RotaPublisher.php`: snapshot `note`. `pendingChanges` counts a note change as a change for that person only.
  - `app/Portal/Rotas/PublishedRotaTable.php`: cells gain `note`.
  - `app/Portal/Calendar/Modules/RotaModule.php`: real `note`.
  - `app/Livewire/Portal/RotaBuildGrid.php` and its view: an inline note control per assigned name in the cell pop-up, `saveNote(int $assignmentId, string $note)`.
  - Views that render names (share page, public rota, rota page, module, emails via `RotaMailLines`): `Name (note)`, escaped.
  - `README.md`: a Calendar section; Portal and Rotas updated for people without accounts, the public rota, availability mode and notes.
  - `docs/aws/upgrade.md`: grant `Manage:CalendarEntry`; schedule (`schedule:run` already covers `calendar:extend-series`).
  - Mark `docs/plans/2026-12-13-rota-mvp-design.md`'s non-goal "More than one entry per day" as superseded.
  - `pr.md`: add Calendar, people, public rota, mode and notes to PR #70's description (no attribution).
- Test: `tests/Feature/Rota/AssignmentNotesTest.php`

**Interfaces:**
- Consumes: `RotaBuilder::assign`, `RotaPublisher::pendingChanges`.
- Produces: `RotaBuilder::setNote` as above, and the `note` key in `PublishedRotaTable` cells and the `RotaModule` data.

- [ ] **Step 1: Write failing tests:**
  - `a note shows as "James (support back up)" on the published rota, the calendar module, the share page and the public rota`.
  - `a note over 80 characters is refused`.
  - `a note is escaped` (`<b>` is shown as text).
  - `changing a note on a published rota is a pending change for that person only` and only they are emailed.
  - `several people in one role all show`.
- [ ] **Step 2:** Run `… test tests/Feature/Rota/AssignmentNotesTest.php`. Expect FAIL.
- [ ] **Step 3:** Implement, then update the docs and `pr.md`.
- [ ] **Step 4:** Run the whole suite with `docker compose exec -T backend php artisan test`. Expect everything to pass.
- [ ] **Step 5:** Run the **PostgreSQL check** with every migration, then `tests/Feature/Rota tests/Feature/Calendar tests/Feature/People tests/Feature/Portal`. Expect PASS. Drop the database afterwards.
- [ ] **Step 6:** Commit with `feat: rota assignment notes; docs for calendar`.

### Task 13: Portal demo seeder (sections, members, calendar, rotas)

The owner wants the current dev rota data back after `migrate:fresh`, plus realistic members, sections and calendars, **with fake emails only** so nobody real is ever emailed.

**Source:** `notes/2026-12-14-dev-rota-snapshot.json`. It's git-excluded and captured read-only from the dev database on 2026-12-14, with emails already replaced by `userN@example.test`. It contains:
- sections "EG Worship" and "Media and Tech EG";
- rotas "Sunday Services" (Worship, published), "Sunday Services" (Media, draft) and "Special events" (Worship, draft);
- roles Guitar, Worship lead, Keyboard and Backup, with tags;
- 8 Sunday dates;
- user 1 as Admin of both, tagged guitarist and keyboardist.

The seeder **hard-codes** this content. It does not read the notes file, so it works on any machine.

**Files:**
- Create: `backend/database/seeders/PortalDemoSeeder.php`, test `backend/tests/Feature/Seeders/PortalDemoSeederTest.php`
- Modify: `README.md` (a "Demo portal data" line: `docker compose exec -T backend php artisan db:seed --class=PortalDemoSeeder`)

**Interfaces:**
- Consumes: all models from Tasks 1–12.
- Produces: `PortalDemoSeeder::run(): void`. It's opt-in and **not** called by `DatabaseSeeder`. It refuses to run when `app()->environment('production')`.
- **It sends nothing.** It writes rows directly: no `RotaPublisher`, no invites, no notifications. It wraps the run in `Notification::fake()` and `Mail::fake()` as a belt-and-braces measure.
- **Every email** it creates ends in `@example.test`.
- What it seeds (dates are relative to `PortalTime::today()` so the data stays current):
  - **Sections:**
    - "EG Worship" (slug `eg-worship`);
    - "Media and Tech EG" (`media-and-tech-eg`);
    - "Ushers" (`ushers`).
  - **The existing first user** (the `DatabaseSeeder` admin), if present, is Portal Admin of EG Worship and Media and Tech EG, tagged guitarist and keyboardist, as in the snapshot.
  - **People in EG Worship** (the anonymised names from #79):
    - Jane (vocal), Louis, Stephen and John (vocal);
    - Bob (electric guitar);
    - Kevin (drums);
    - Joseph and Mary (bass);
    - James (acoustic, vocal);
    - Peter and Matthew (keys);
    - Henry (keys).

    Half have accounts with `first.last@example.test` and no password (pending). Half have **no account**, a few of those with an `@example.test` email and a few with none.
  - **People elsewhere:** 3 in Media and Tech EG and 3 in Ushers, with a mix of with and without accounts.
  - **Calendar:**
    - a central series "Sunday Service", every Sunday 10:30 to 12:30, at "Main hall", linked to all three sections;
    - a team series "Band rehearsal", every Thursday 19:30, owned by EG Worship;
    - one holiday about 3 weeks ahead.
  - **Modules:**
    - EG Worship: Rota (private), **Setlist** (text, shared with Media and Tech EG) and **Setup** (text, private).
    - Media and Tech EG: Rota and **Preacher** (text, private).
    - Ushers: Rota only.
  - **Text:** the next Sunday's Setlist holds the three songs from #79 with keys, each linking to `https://www.youtube.com/results?search_query=<song>`.
  - **Rotas:**
    - "Sunday Services" (EG Worship): roles Song Leader, Back ups, Electric Guitar, Drum, Bass, Acoustic G and Piano (with tags), covering the next 8 Sunday Service entries. It is **published**, with assignments and a matching snapshot that mirror the #79 line-up: Joseph and Mary both on Bass, "James (support back up)" and "Henry (supervising keys)". It has a `public_rota` share link.
    - "Sunday Services" (Media and Tech EG): draft, with roles Sound, Presentation and Stream, and some availability.
    - "Special events" (EG Worship): draft, roles Worship lead, Backup, Keyboard and Guitar, no dates.
    - "Door team" (Ushers): `unavailable_only` mode, collecting availability, with a few Unavailable answers.
  - It is idempotent: running it twice doesn't duplicate anything. It matches on section slug, email or name, and rota name plus section.

- [ ] **Step 1: Write failing tests:**
  - `seeds the sections, people, calendar, modules and rotas`: counts and key names.
  - `every seeded email ends in @example.test`.
  - `sends no mail or notifications`: `Notification::fake()` and `Mail::fake()` in the test, then assert nothing sent.
  - `running twice does not duplicate`.
  - `refuses in production`.
  - `the published Worship rota shows Joseph and Mary on Bass and James's note on the calendar module`: via `CalendarDirectory::modulesFor`.
- [ ] **Step 2:** Run `… test tests/Feature/Seeders/PortalDemoSeederTest.php`. Expect FAIL.
- [ ] **Step 3:** Implement the seeder and the README line.
- [ ] **Step 4:** Run the same command. Expect PASS. Then run the whole suite. Expect PASS.
- [ ] **Step 5:** Commit with `chore: portal demo seeder with fake emails`.

---

## Owner notes after the build

- The dev database's 18 portal migrations (batches 23–28) were **rolled back on 2026-12-14** at the owner's request, after the snapshot (`notes/2026-12-14-dev-rota-snapshot.json`, which now also holds the 9 FAQ topics) was captured. Users and the rest of the site are untouched. After the build, the owner runs `docker compose exec -T backend php artisan migrate`, then `docker compose exec -T backend php artisan db:seed --class=PortalDemoSeeder`. No `migrate:fresh` is needed. **Never run destructive database commands from Claude without the owner asking.**
- Deploy: the existing #70 steps, plus granting `Manage:CalendarEntry`. The scheduler must run (`schedule:run`) for series top-up.
