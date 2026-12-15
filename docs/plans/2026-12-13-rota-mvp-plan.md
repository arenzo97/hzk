# Rota MVP Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Sections get rotas:
- Dates are chosen on a month calendar.
- Members give availability.
- Portal Admins build a dates × roles grid with tag-aware picking.
- Publishing and "Publish changes" email only the affected people.
- A revocable read-only share link.

**Architecture:** New `rotas*` tables plus a generic `public_shares` table. All writes go through services in `App\Portal\Rotas\…`. Portal pages and Livewire components in `App\Filament\Portal\…` render a plain-CSS month grid and a build grid, polling every 5 seconds. Members and the share view read a denormalised published snapshot.

**Tech Stack:** Laravel 12, Filament 4, Livewire 3, Pest (SQLite in memory), PostgreSQL in production, Docker Compose.

**Spec:** `docs/plans/2026-12-13-rota-mvp-design.md` (binding, including "Rules settled during the builder check").

## Global Constraints

- **Rota management** uses `SectionDirectory::canManageRotas()`: Portal Admin of the active section **or** `ManageAllMembers:PortalSection`. Never Gate/`can()` on a section (super_admin bypass).
- **Viewing and availability:** members of the section. Non-members get a **404** on every rota URL. Rota and section ids in Livewire are `#[Locked]` and re-resolved on every request.
- **Past dates are read-only.** "Today" uses `config('portal.timezone')` = `env('PORTAL_TIMEZONE', config('app.timezone'))`.
- **Members and the share view read only `rota_published_assignments`** (the snapshot), never the draft.
- **Emails** extend `App\Mail\BrandedTemplateMailable`, are queued with `afterCommit()`, use fixed copy, and go only to users with an email address. Each affected person gets one email per publish.
- **Polling:** `wire:poll.5s.visible` on the Build and Availability views.
- **No front-end build.** CSS goes in `backend/public/css/portal.css`.
- **Tests:** `docker compose exec -T backend php artisan test …` from the repo root. TDD: write each test before the code it covers.
- **Writes go through services.** Pages never write Eloquent directly.
- Docs stay generic.

## Review Focus

1. **Two managers edit the same cell, or remove a date while another assigns it:** there's no 500; the last write wins and the grid refreshes. Tested in Task 4 (service) and Task 8 (component).
2. **A date passes between publish and Publish changes:** past dates never appear in the diff or the emails. Tested in Task 5.
3. **A member leaves the section with future and past assignments:** future draft and snapshot rows go, past rows stay, and nobody is emailed. Tested in Task 3.
4. **A share token for an unpublished, deleted or inactive-section rota:** returns 404 and never 500. Tested in Task 9.
5. **A month containing no rota dates, or a pattern range spanning a DST change:** the grid renders, and the pattern adds the right weekdays. Tested in Task 3.

---

### Task 1: Data, models and config

**Files:**
- Create:
  - Migrations: `…_add_tags_to_portal_section_user`, `…_create_rotas_table`, `…_create_rota_roles_table`, `…_create_rota_dates_table`, `…_create_rota_availabilities_table`, `…_create_rota_assignments_table`, `…_create_rota_published_assignments_table`, `…_create_public_shares_table`.
  - Models: `App\Models\Rota`, `RotaRole`, `RotaDate`, `RotaAvailability`, `RotaAssignment`, `RotaPublishedAssignment`, `PublicShare`.
  - Enums: `App\Enums\RotaStatus` (Draft, Published) and `App\Enums\AvailabilityStatus` (Available, Unavailable).
  - Factories for `Rota`, `RotaRole` and `RotaDate`.
- Modify: `backend/config/portal.php` (`timezone`), `backend/app/Models/PortalMembership.php` (`tags` array cast), `backend/app/Models/PortalSection.php` (`rotas()`).
- Test: `backend/tests/Feature/Rota/RotaModelTest.php`

**Interfaces:**
- Produces:
  - Columns exactly as in the spec's Data table, plus `availability_requested_at`.
  - `rota_published_assignments`: `id`, `rota_id`, `user_id`, `rota_date_id` (nullable, `nullOnDelete`), `rota_role_id` (nullable, `nullOnDelete`), `date` (date), `label`, `notes`, `role_name`, `role_sort`, timestamps.
  - Relations:
    - `Rota`: `section()`, `roles()` (ordered by sort), `dates()` (ordered by date), `assignments()` through dates, `publishedAssignments()`, `share()` (morphOne active PublicShare where `revoked_at` is null).
    - `RotaDate`: `availabilities()`, `assignments()`.
  - `PortalSection::rotas()`.
  - Casts: the two enums; `tags` and `suggested_tags` as arrays.
  - `Rota::isPublished(): bool`.
  - `PortalTime::today(): CarbonImmutable` in `App\Portal\PortalTime`, using `config('portal.timezone')`.
- [ ] **Step 1: Write the failing tests.**
  - The relations resolve.
  - The cascades work: deleting a section deletes its rotas, and deleting a rota deletes its dates, availability and assignments.
  - Unique (`rota_id`, `date`) is enforced.
  - Unique availability per (date, user) is enforced.
  - Membership `tags` round-trips as an array.
  - `PortalTime::today()` uses `PORTAL_TIMEZONE`: freeze time at 2026-01-01 23:30 UTC with the timezone set to `Pacific/Auckland` and expect 2026-01-02.
- [ ] **Step 2: Run them and check they fail.**
- [ ] **Step 3: Implement it.** Also add `PORTAL_TIMEZONE` to compose next to `SITE_URL`, with no default value, so it falls back to the app's timezone.
- [ ] **Step 4: Run them and check they pass, then run the full suite.**
- [ ] **Step 5: Commit**: `feat: add rota data model`.

### Task 2: Membership tags (service, portal and admin)

**Files:** Modify `App\Portal\Sections\SectionMembers` (add `setTags`), `App\Filament\Support\SectionMemberFields` (TagsInput), `App\Filament\Portal\Pages\SectionMembersPage` and `App\Filament\Resources\PortalSections\RelationManagers\MembersRelationManager` (Tags column and an "Edit tags" action). Tests: `backend/tests/Feature/Rota/MemberTagsTest.php`.

**Interfaces:**
- `SectionMembers::setTags(PortalSection $section, User $member, array $tags): array` lowercases, trims, drops empty values and deduplicates, then stores the tags and returns them.
- In the portal, the action is gated by `SectionDirectory::canManageMembers()`. In admin, it's gated by `Update:PortalSection`, like the other member actions.
- [ ] **Step 1: Write the failing tests.**
  - `setTags` normalises (`[' Keys', 'keys', 'Vocals ', '']` → `['keys','vocals']`).
  - A Portal Admin can edit tags in the portal, and an ordinary member can't (no action, and a direct call is refused).
  - An HZK Admin with Update can edit tags in admin.
  - The tags show in both tables.
- [ ] **Step 2: Run them and check they fail. Step 3: Implement it. Step 4: Run them and check they pass, then run the full suite.**
- [ ] **Step 5: Commit**: `feat: add tags to section memberships`.

### Task 3: Calendar, availability and member-removal cleanup (services)

**Files:**
- Create: `App\Portal\Rotas\RotaCalendar`, `App\Portal\Rotas\RotaAvailability`, `App\Portal\Rotas\RotaCleanup`.
- Modify: `App\Portal\Sections\SectionDirectory` (add `canManageRotas`), `App\Portal\Sections\SectionMembers::remove()` (call `RotaCleanup::memberLeft`).
- Test: `backend/tests/Feature/Rota/RotaCalendarTest.php`, `RotaAvailabilityTest.php`.

**Interfaces:**
- `SectionDirectory::canManageRotas(User $user, PortalSection $section): bool` uses the same rule as `canManageMembers`.
- `RotaCalendar`:
  - `toggleDate(Rota $rota, CarbonImmutable $date): ?RotaDate` returns the new date, or null if it was removed. It refuses past dates (`InvalidArgumentException`). Removing a date deletes its availability and assignments.
  - `addPattern(Rota $rota, int $isoWeekday, CarbonImmutable $from, CarbonImmutable $to): int` returns how many dates were added. It skips existing and past dates, and throws when the range would yield more than 60 dates.
  - `updateDate(RotaDate $date, ?string $label, ?string $notes): void` refuses past dates.
  - `month(Rota $rota, int $year, int $month): array` returns weeks of days `{date, inMonth, isToday, isPast, rotaDate: ?RotaDate}`, with Monday as the first day of the week.
- `RotaAvailability`:
  - `set(RotaDate $date, User $user, ?AvailabilityStatus $status): void`. Null deletes the answer. It refuses non-members, a closed `availability_open` and past dates.
  - `cycle(RotaDate $date, User $user): ?AvailabilityStatus` cycles none → Available → Unavailable → none.
  - `forMember(Rota $rota, User $user): array<int dateId, AvailabilityStatus>`.
  - `summary(Rota $rota): array<int dateId, array{available:int, unavailable:int, unanswered:int}>`. "Unanswered" counts members of the section only.
- `RotaCleanup::memberLeft(PortalSection $section, User $user): void` deletes future (≥ today) assignments, availability and snapshot rows for that user in the section's rotas, and sends nothing.

- [ ] **Step 1: Write the failing tests.**
  - Toggle on and off.
  - A past date is refused.
  - The pattern produces only Sundays between 2026-03-01 and 2026-04-30 (spanning the UK DST change), skips existing dates, and throws above 60.
  - Removing a date clears its children.
  - `month()` shape: a February that starts on a Sunday, `isToday` and `isPast` in the configured timezone, and a month with no rota dates.
  - The availability cycle.
  - Non-members, closed collection and past dates are refused.
  - Summary counts.
  - `memberLeft` keeps past rows and deletes future ones (draft and snapshot), and no email is faked as sent.
  - `canManageRotas` cases: Portal Admin, ManageAllMembers non-member, member, inactive section.
- [ ] **Step 2: Run them and check they fail. Step 3: Implement it. Step 4: Run them and check they pass, then run the full suite.**
- [ ] **Step 5: Commit**: `feat: add rota calendar and availability services`.

### Task 4: Builder (roles and assignments)

**Files:** Create `App\Portal\Rotas\RotaBuilder`. Test: `backend/tests/Feature/Rota/RotaBuilderTest.php`.

**Interfaces:**
- `addRole(Rota, string $name, array $suggestedTags): RotaRole` normalises the tags like `setTags` and appends to `sort`.
- `updateRole(RotaRole, string $name, array $suggestedTags)`.
- `reorderRoles(Rota, array $roleIds)`.
- `removeRole(RotaRole)` deletes its assignments.
- `assign(RotaDate $date, User $user, ?RotaRole $role): RotaAssignment`. It refuses past dates, non-members, a role from another rota, and a duplicate (date, user, role), including a null role. On a concurrent duplicate it returns the existing row instead of a 500.
- `unassign(RotaDate $date, User $user, ?RotaRole $role): void` does nothing if the row is missing.
- `candidates(Rota $rota, RotaDate $date, ?RotaRole $role): Collection<int, array{user: User, tags: array, matches: int, availability: ?AvailabilityStatus}>` returns the section's **members** only, sorted by:
  1. `matches` desc (shared tags with the role's `suggested_tags`; 0 when there's no role).
  2. Availability (Available, null, Unavailable).
  3. Name.
- `hasRolelessAssignments(Rota): bool`.
- [ ] **Step 1: Write the failing tests.**
  - The candidate ordering, with a fixture of 5 members with different tags and availability.
  - A non-member and a ManageAllMembers holder who isn't a member are excluded.
  - Unavailable members can still be assigned.
  - Duplicates are refused, including a null role.
  - A concurrent duplicate (insert the same row first, then call `assign`) returns the existing row.
  - A past date and a role from another rota are refused.
  - `removeRole` removes its assignments.
  - Roleless assignments survive adding a role and are reported by `hasRolelessAssignments`.
- [ ] **Step 2: Run them and check they fail. Step 3: Implement it. Step 4: Run them and check they pass, then run the full suite.**
- [ ] **Step 5: Commit**: `feat: add rota builder service`.

### Task 5: Publishing, emails and shares (services)

**Files:**
- Create:
  - `App\Portal\Rotas\RotaPublisher` and `App\Portal\Rotas\RotaChanges` (a value object).
  - `App\Portal\Shares\PublicShares`.
  - Mailables `RotaPublishedMail`, `RotaChangedMail`, `RotaWithdrawnMail` and `RotaAvailabilityRequestMail`, each with a matching queued notification. All extend `BrandedTemplateMailable` with fixed copy and override the template resolution so no `MailTemplate` row is required. If that's awkward, seed default rows; explain the choice in the report.
- Test: `backend/tests/Feature/Rota/RotaPublisherTest.php`, `PublicSharesTest.php`.

**Interfaces:**
- `RotaPublisher`:
  - `publish(Rota): void` handles the first publish, and republishing after unpublish. It snapshots the **future and past** assignments with denormalised date and role data, sets the status, `published_at` and `changes_published_at = null`, and emails every assigned user once with their **future** dates.
  - `pendingChanges(Rota): RotaChanges` compares the current future assignments with the future snapshot. `->added` and `->removed` are lists of `{user, date, label, role_name}`. `->detailsChanged` is true when only labels, notes or role names differ. `->isEmpty()`.
  - `publishChanges(Rota): RotaChanges` re-snapshots and emails each affected user once (added and removed), then sets `changes_published_at`.
  - `unpublish(Rota): void` returns the rota to draft and emails users in the future snapshot "withdrawn", once each.
  - `delete(Rota): void` emails those users "withdrawn" if the rota is published, then deletes it.
  - `requestAvailability(Rota): void` turns `availability_open` on. On the first time only (`availability_requested_at` null), it emails every section member who has an email and sets the timestamp.
  - `closeAvailability(Rota): void`.
- `PublicShares`:
  - `activeFor(Model): ?PublicShare`.
  - `create(Model, User $by): PublicShare` returns the existing active share if there is one.
  - `revoke(PublicShare)`.
  - `regenerate(Model, User $by): PublicShare` revokes the old share and creates a new one.
  - `resolve(string $token): ?Model` returns null if the share is revoked or the model is gone.
  - Tokens are `Str::random(64)`.
- [ ] **Step 1: Write the failing tests** (`Notification::fake()`).
  - First publish: each assigned user is notified once, a user in two roles gets one email listing both, a user without an email is skipped, and the snapshot has the denormalised fields.
  - `pendingChanges`: added, removed, a role change (one removed plus one added), a deleted date (everyone in it removed), labels or notes only (`detailsChanged`, no added or removed), and a past date excluded.
  - `publishChanges` emails only the affected users and then reports no pending changes.
  - Unpublish and delete email users in the future snapshot "withdrawn"; deleting a draft sends nothing.
  - Republishing after unpublish emails everyone again.
  - `requestAvailability` emails members once, and a second call sends nothing.
  - Shares: create returns the existing share, regenerate revokes the old one, revoked tokens resolve to null, and a token for a deleted rota resolves to null.
- [ ] **Step 2: Run them and check they fail. Step 3: Implement it. Step 4: Run them and check they pass, then run the full suite.**
- [ ] **Step 5: Commit**: `feat: add rota publishing, emails and public shares`.

### Task 6: Rotas list, new rota, section button and strip

**Files:**
- Create: `App\Filament\Portal\Pages\SectionRotasPage` (route `sections/{slug}/rotas`) and its view.
- Modify: `SectionPage` (Rotas header action, and a strip below the cards when rotas are visible), `portal.css`.
- Test: `backend/tests/Feature/Rota/RotaListTest.php`.

**Interfaces:**
- The list shows members the published rotas, plus any with availability open (badge "Give your availability"). Managers (`canManageRotas`) also see drafts (badge "Draft").
- **New rota** (managers only) is a modal with a name (required, max 120), an optional description, and optional roles (repeater: name plus tags). It calls `Rota::create` through a new `RotaBuilder::createRota(PortalSection, array $data): Rota` (add to the service with a test), then redirects to the rota page (Task 7).
- The section page's Rotas header action shows when the viewer can see at least one rota, or can manage rotas.
- [ ] **Step 1: Write the failing tests.**
  - A member sees published rotas only.
  - A manager sees drafts and can create a rota (with and without roles).
  - A non-member gets 404.
  - An ordinary member has no New action, and a direct call is refused.
  - The header action and strip show under the right conditions.
- [ ] **Step 2: Run them and check they fail. Step 3: Implement it. Step 4: Run them and check they pass, then run the full suite.**
- [ ] **Step 5: Commit**: `feat: add portal rotas list`.

### Task 7: Rota page with the Calendar and Availability tabs (month grid)

**Files:**
- Create:
  - `App\Filament\Portal\Pages\RotaPage` (route `sections/{slug}/rotas/{rota}`, with tabs held in a query string `?tab=`).
  - Livewire components `App\Livewire\Portal\RotaMonthGrid` (modes `dates` and `availability`) and `App\Livewire\Portal\RotaAvailabilityTable`, with their views.
- Modify: `portal.css` (month grid).
- Test: `backend/tests/Feature/Rota/RotaPageCalendarTest.php`.

**Interfaces:**
- `RotaPage` resolves the section via `SectionDirectory::findForUser` and the rota scoped to that section (404 otherwise). The tabs shown depend on the viewer: managers get Calendar, Availability, Build and Publish & share; members get Availability and the published Rota view (Task 9).
- `RotaMonthGrid`:
  - Locked properties `rotaId` and `mode`.
  - `previousMonth()` and `nextMonth()`.
  - `clickDay(string $date)`. In `dates` mode it calls `RotaCalendar::toggleDate` and requires a manager. In `availability` mode it calls `RotaAvailability::cycle` for the current user.
  - Day cells show rota dates highlighted, past days dimmed, today marked, and the member's answer badge.
  - Every action re-resolves the rota and checks permissions.
- On the Calendar tab, a "Repeat…" modal (weekday, from, to) calls `addPattern`, a date edit modal handles label and notes, and a **Collect availability** toggle calls `requestAvailability` or `closeAvailability`.
- `RotaAvailabilityTable` (managers) is a dates × members grid of answers, plus the summary row, with `wire:poll.5s.visible`.
- [ ] **Step 1: Write the failing tests** (Livewire).
  - A manager's clickDay adds and removes dates.
  - A member's clickDay in dates mode is refused.
  - A member cycles availability.
  - A past day is refused with a friendly notification.
  - Month navigation works.
  - The pattern modal adds Sundays.
  - The toggle sends the request email once.
  - The table polls and shows the answers.
  - Tampering with a locked `rotaId` is refused.
  - A rota from another section gets 404.
- [ ] **Step 2: Run them and check they fail. Step 3: Implement it. Step 4: Run them and check they pass, then run the full suite.**
- [ ] **Step 5: Commit**: `feat: add rota calendar and availability views`.

### Task 8: Build tab (grid, roles editor, picker, polling)

**Files:** Create the Livewire component `App\Livewire\Portal\RotaBuildGrid` and its view. Modify `RotaPage` and `portal.css`. Test: `backend/tests/Feature/Rota/RotaBuildGridTest.php`.

**Interfaces:**
- Rows are future and past dates (past ones read-only). Columns are the roles in sort order, plus "People (no role)" when `hasRolelessAssignments`, or a single "People" column when the rota has no roles.
- Each cell lists the assigned people, with × to unassign, and an add picker (searchable select) fed by `RotaBuilder::candidates`. Options show the name, tag chips, the number of matching tags and an availability badge. Unavailable members show a warning label.
- Above the grid is the roles editor: add, rename, set tags, reorder and remove (with a confirmation).
- `wire:poll.5s.visible`. Every action re-resolves the rota and checks `canManageRotas`.
- [ ] **Step 1: Write the failing tests.**
  - Assign and unassign through the component.
  - Picker options are ordered as `candidates()` orders them.
  - Unavailable members are labelled.
  - A past row is read-only (assign refused).
  - Role add, rename and remove.
  - The roleless column appears when needed.
  - The component has `wire:poll`.
  - A member (not a manager) can't mount it or call it.
  - Two calls assigning the same person return no error.
- [ ] **Step 2: Run them and check they fail. Step 3: Implement it. Step 4: Run them and check they pass, then run the full suite.**
- [ ] **Step 5: Commit**: `feat: add rota build grid`.

### Task 9: Publish & share tab, member rota view, share page

**Files:**
- Create: the share route `share/{token}` (guest) on the portal panel, `App\Http\Controllers\Portal\ShareController` (or a simple Filament page), and its view.
- Modify: `RotaPage` (Publish & share tab, member "Rota" tab, Unpublish and Delete actions), `portal.css`, `README.md` (one paragraph: rotas, the share links, `PORTAL_TIMEZONE`).
- Test: `backend/tests/Feature/Rota/RotaPublishShareTest.php`.

**Interfaces:**
- **Publish & share tab:**
  - The status line.
  - **Publish** (draft) or **Publish changes**, enabled when `!pendingChanges()->isEmpty()` or `detailsChanged`. A preview lists the added and removed people.
  - **Unpublish** and **Delete**, each after a confirmation.
  - Share: create, copy (the URL `PortalHosts::homeUrl()`-based `…/share/{token}`), regenerate and revoke.
- **Member Rota tab:** a "Your dates" list, then a dates × roles table from the snapshot (future dates first, then past dates collapsed), with the member's own entries highlighted.
- **Share page:**
  - Guest only, with `noindex`.
  - Resolves the token through `PublicShares::resolve`. Returns 404 unless the model is a `Rota` that is published and whose section is active.
  - Renders the rota name and description, and a dates × roles table of full names with labels and notes, from the snapshot.
  - Shows no emails and no portal links.
- [ ] **Step 1: Write the failing tests.**
  - Publish and Publish changes through the page send the right notifications.
  - The preview lists the changes.
  - Unpublish and Delete send withdrawn emails and the share page then returns 404.
  - A member sees the snapshot, not a draft edit made after publishing.
  - The share page shows names and labels, contains no `@`, and carries `noindex`.
  - A revoked or regenerated old token returns 404.
  - An inactive section returns 404.
  - A non-manager has no Publish or Share actions.
- [ ] **Step 2: Run them and check they fail. Step 3: Implement it. Step 4: Run them and check they pass, then run the full suite.**
- [ ] **Step 5: Commit**: `feat: add rota publishing, member view and share page`.

---

## Revision tasks (owner testing, 2026-12-13)

### Task 10: Mini status calendar and "mark complete" on Build

**Files:** migration adding `completed_at` to `rota_dates`. Modify `RotaBuilder` (`setComplete(RotaDate, bool)`, `dateStatus(Rota): array<int dateId, 'complete'|'partial'|'empty'>`), `RotaBuildGrid` and its view (mini calendar above the table, reusing `RotaCalendar::month()` data, plus a per-row Complete toggle), and `portal.css`. Tests in `RotaBuildGridTest`/`RotaBuilderTest`.

**Rules:**
- `complete` when `completed_at` is set, **or** every role has at least one assignment (no roles: at least one assignment).
- `partial` when there's some assignment but the date isn't complete.
- `empty` when there are no assignments.
- Past dates are read-only: their toggle is refused.
- Clicking a dotted date in the mini calendar scrolls to and highlights its row (Alpine; no server call needed).
- `dateStatus` is computed in one query batch, with no per-date N+1.

- [ ] Tests first (RED):
  - Status rules for each case, including a rota without roles and the completed override.
  - Toggle by a manager, refused for a non-manager and for past dates.
  - The mini calendar shows the right dot classes.
- [ ] Implement it. Run the focused tests, then the full suite.

### Task 11: Review & publish (stats, Delete moved)

**Files:** create `App\Portal\Rotas\RotaStats` (`for(Rota): array`). Modify `RotaPage` (rename the tab to "Review & publish", move Delete into a header action group "⋯", add the stats section) and `rota.blade.php`. Tests in `RotaPublishShareTest` and a new `RotaStatsTest`.

**Stats (draft assignments, future dates):**
- Per member: their assignment count, and dates where they hold more than one role.
- Unfilled role slots per date (roles with nobody; ignored when the date is marked complete).
- Assignments where the member marked the date Unavailable.
- Members with no assignments.
- Availability: answered versus not answered, per member count.

Managers only.

- [ ] Tests first (RED):
  - `RotaStats` numbers for a fixture.
  - The tab is renamed.
  - Delete is in the header menu with a confirmation and is gone from the tab.
  - A non-manager sees no stats and no delete.
- [ ] Implement it. Run the focused tests, then the full suite.

### Task 12: Announcement with email and portal notification

**Files:**
- Migrations:
  - add `announcement` (text, nullable) and `published_announcement` (text, nullable) to `rotas`;
  - Laravel's `notifications` table (`php artisan make:notifications-table`), if it's missing.
- Modify:
  - `PortalPanelProvider` (`->databaseNotifications()`);
  - `RotaPublisher` (snapshot the announcement on publish and publishChanges; announcement change counts in pendingChanges);
  - a new `RotaAnnouncementNotification` (mail plus database channels, plain values only, queued `afterCommit`, `deleteWhenMissingModels`);
  - `RotaPage` (an announcement textarea on Review & publish, saved as a draft);
  - the member view and share page (show `published_announcement`).
- Tests in `RotaPublisherTest` and `RotaPublishShareTest`.

**Rules:**
- Announcements are plain text: escaped and line breaks kept.
- On publish or publish changes, when `announcement` ≠ `published_announcement`, store it and notify **everyone in the future snapshot** once (mail plus database) with the announcement text and a link to the rota.
- Clearing the announcement publishes the removal with no notification.
- The member view and share page show only the published announcement.

- [ ] Tests first (RED):
  - An announcement change makes changes pending.
  - Publish changes snapshots it and notifies the future snapshot users once via the mail and database channels; the database notification is stored in the `notifications` table.
  - A draft announcement isn't visible to members or on the share page.
  - Clearing it sends no notification.
  - The text is escaped.
  - The portal bell renders for a member.
- [ ] Implement it. Run the focused tests, then the full suite.

### Task 13: Copy roles and rota summary line

**Files:** modify `RotaBuilder::createRota` (optional `copy_roles_from` rota id; it must belong to the same section, and the copy runs in the same transaction), `SectionRotasPage` (a "Copy roles from…" select in the New rota form), and the rota list partials (the summary line above the description). Create `App\Portal\Rotas\RotaSummary::for(Rota): string`. Tests in `RotaListTest`, `RotaBuilderTest` and a new `RotaSummaryTest`.

- [ ] Tests first (RED):
  - Copying roles copies names, tags and order only.
  - A rota from another section is refused.
  - Each summary rule: weekly, gaps, mixed, single and none, with formatted ranges.
  - The list shows the summary and description, both escaped.
- [ ] Implement it. Run the focused tests, then the full suite.
