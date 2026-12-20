# Share the calendar agenda for chosen dates: implementation plan (#88)

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Team members can share a public, read-only agenda for chosen dates (`/agenda/{token}`), plus a "Copy as text" version for Messenger, and revoke those links.

**Architecture:**
- The links are `public_shares` rows of a new kind `agenda`, attached to the `PortalSection`, with `starts_on`/`ends_on` columns.
- A new `AgendaShares` service owns the rules: who can share, who can revoke, and when a link is live.
- `CalendarDirectory` gets viewer-free "as the team" reads. The public page and `AgendaText` (the plain-text formatter) both build from one `SharedAgenda` data shape.

**Tech Stack:** Laravel 12, Filament 4 (portal panel actions), Livewire 3, Alpine, Pest (SQLite).

**Spec:** `docs/plans/2026-12-20-agenda-share-design.md` (read it first). The ticket is GitHub #88.

## Global Constraints

- Run tests in Docker: `docker compose exec -T backend php artisan test --filter=<Name>`. Run the full suite at the end. Ignore host PHP.
- TDD: write the failing test first, every task.
- Commits: only when the user has said commits are authorised for this run. Otherwise stop after each reviewed task and report the files changed. No attribution lines.
- Authorisation goes through services (`AgendaShares`), not Gate. `super_admin` means `$user->hasRole(config('filament-shield.super_admin.name'))`. Never hard-code the role name (see #83).
- Copy and dates:
  - date shorthand `D dd/mm/yy`, e.g. `Sun 03/01/27`;
  - ranges joined with ` – `, e.g. `03/01/27 – 24/01/27`;
  - 24-hour times from `SectionCalendar::timeLabel()`;
  - "today" is always `PortalTime::today()`.
- Limits:
  - the range is at most 3 months (`to <= from->addMonthsNoOverflow(3)`), and `to >= from`;
  - a link expires once `today > ends_on + 30 days`.
- Sharing never notifies anyone: no mail, no bell.
- The public page shows names only: no emails, availability, draft rota data, edit controls or "you" highlight. A dead link is a plain 404.
- Don't edit already-deployed migrations. Add a new one.
- Shell commands in docs and reports are bare, with no `#` comments.

## Review Focus

1. **Module visibility changes after a link is made:** a module unshared from the team after the link was created must disappear from the page on the next load (Task 2 test `it resolves visibility at view time`).
2. **Draft rota edits:** changes made after publishing, but not yet published, must not show on the page or in the text (Task 2 test `it shows published rota data only`).
3. **Expiry boundary:** live on `ends_on + 30 days`, 404 the day after (Task 1 test `it expires 30 days after the last date`).
4. **HTML in titles and text modules:** `&`, `<`, entities and links in rich text must come out as clean plain text in "Copy as text", and stay escaped on the page (Task 3 test `it turns rich text into plain lines with links`; Task 4 test `it escapes entry titles`).
5. **Bad custom ranges:** an end before the start, or more than 3 months, shows a form error and creates no link (Task 5 test `it rejects bad custom ranges`).

---

### Task 1: Agenda links: storage and rules

**Files:**
- Create: `backend/database/migrations/2026_12_20_000000_add_agenda_dates_to_public_shares_table.php`
- Modify: `backend/app/Models/PublicShare.php` (fillable plus `date` casts for `starts_on`/`ends_on`)
- Modify: `backend/app/Portal/Shares/PublicShares.php` (add the kind)
- Create: `backend/app/Portal/Calendar/AgendaShares.php`
- Test: `backend/tests/Feature/Calendar/AgendaSharesTest.php`

**Interfaces:**
- Produces:
  - `PublicShares::AGENDA = 'agenda'`, accepted by `kind()`. The existing one-per-model `create()` stays as it is, for rotas.
  - `AgendaShares::canShare(User $user, PortalSection $section): bool`: the section is active, and the user has `portalRoleIn($section) !== null` or is super_admin.
  - `AgendaShares::create(User $by, PortalSection $section, CarbonImmutable $from, CarbonImmutable $to): PublicShare`:
    - always makes a new row (several live links per team), with a 64-char `Str::random` token;
    - throws `AuthorizationException` unless `canShare`;
    - throws `InvalidArgumentException` with message `The end date must be on or after the start date.` or `Share at most 3 months at a time.`
  - `AgendaShares::canRevoke(User $user, PublicShare $share): bool`: the user is the creator, or has `PortalRole::Admin` in the share's section, or is super_admin.
  - `AgendaShares::revoke(User $by, PublicShare $share): void`: throws `AuthorizationException` unless `canRevoke`, then calls `PublicShares::revoke`.
  - `AgendaShares::listFor(User $user, PortalSection $section): Collection<int, PublicShare>`: live links only, with `creator` loaded, ordered by `starts_on` then `id`. The user's own links, or all of the team's for its Portal Admins and super_admins.
  - `AgendaShares::live(string $token): ?PublicShare`: the share, with `shareable` (the section) and `creator` loaded. Returns null unless all of these hold:
    - kind is `agenda` and it isn't revoked;
    - the section exists and is active;
    - the creator exists and `canShare(creator, section)`;
    - `PortalTime::today() <= ends_on->addDays(30)`.

- [ ] **Step 1: Write the failing tests** in `AgendaSharesTest.php`. Use the namespace-per-file style of `tests/Feature/Rota/PublicSharesTest.php` and the `Tests\Support\Members` helper. Freeze time with `$this->travelTo(...)`, and set `config(['portal.timezone' => 'Europe/London'])`.
  - `it lets members, portal admins and super admins share`: `canShare` is true for a Member and an Admin of Music and for a super_admin who isn't a member. It's false for a Media-only member, for a ViewAll holder who isn't a member, and for anyone when Music is inactive.
  - `it creates a new link each time`: two `create` calls give two different tokens (64 chars), both live, with `kind` `agenda`, the right dates and `created_by`.
  - `it refuses outsiders and bad ranges`: a Media-only member gets `AuthorizationException`. Range 2027-01-10 → 2027-01-09 throws `InvalidArgumentException` with `The end date must be on or after the start date.` Range 2027-01-01 → 2027-04-02 throws with `Share at most 3 months at a time.` Range 2027-01-01 → 2027-04-01 is allowed.
  - `it expires 30 days after the last date`: for a link ending 2027-01-24, `live()` returns the share on 2027-02-23 and null on 2027-02-24.
  - `it dies with its team or its creator`: `live()` is null after the section is deactivated, after the creator is removed from the team (`Members` / `People` removal as the code does it), and after the creator's user is deleted. A super_admin creator's link stays live while they aren't a member.
  - `it ignores other kinds of token`: a rota `view` share's token gives `live()` null.
  - `it lists and revokes by role`:
    - member A sees only their own link in `listFor`; a Music Admin and a super_admin see A's and B's;
    - B can't revoke A's link (`AuthorizationException`); the Admin can;
    - a revoked link drops out of `listFor` and `live()`.

- [ ] **Step 2: Run** `docker compose exec -T backend php artisan test --filter=AgendaSharesTest`. Expected: FAIL (the class is missing).

- [ ] **Step 3: Implement.**
  - The migration adds nullable `date` columns `starts_on` and `ends_on` after `kind`, and updates the `kind` comment to `view | public_rota | agenda`. Its `down()` drops them.
  - Then add the model casts, `PublicShares::AGENDA` and `AgendaShares` as specified.

- [ ] **Step 4: Run** the same filter, plus `--filter=PublicSharesTest`. Expected: PASS.

- [ ] **Step 5: Commit** (if authorised): `feat: agenda share links (storage and rules)`.

---

### Task 2: The shared agenda's data, as the team

**Files:**
- Modify: `backend/app/Portal/Calendar/CalendarDirectory.php`
- Modify: `backend/app/Livewire/Portal/SectionCalendar.php` (use the moved `agendaOrder`)
- Create: `backend/app/Portal/Calendar/SharedAgenda.php`
- Test: `backend/tests/Feature/Calendar/SharedAgendaTest.php`

**Interfaces:**
- Consumes: `AgendaShares::live()` (Task 1).
- Produces:
  - `CalendarDirectory::entriesForSection(PortalSection $section, CarbonImmutable $from, CarbonImmutable $to): Collection<int, CalendarEntry>`: the body of `entriesFor` without the viewer check. `entriesFor` becomes "assert, then call this".
  - `CalendarDirectory::modulesForSection(PortalSection $section, BaseCollection $entries): array`: the body of `modulesForEntries` after the viewer checks, so what a member sees is unchanged. `modulesForEntries` becomes "assert, `seesModules` check, then call this".
  - `CalendarDirectory::agendaOrder(array $blocks): array` (public static), moved from `SectionCalendar::agendaOrder`. `SectionCalendar` calls it from here.
  - `SharedAgenda::for(PortalSection $section, CarbonImmutable $from, CarbonImmutable $to): array{section: PortalSection, from: CarbonImmutable, to: CarbonImmutable, months: Collection<string, Collection<int, CalendarEntry>>, blocks: array<int, list<array{module: CalendarModule, team: PortalSection, own: bool, data: array}>>}`. `months` uses the `Y-m` keys and grouping of `SectionCalendar::agenda()`, and `blocks` is in `agendaOrder` order. There's no paging: everything in range, oldest first.

- [ ] **Step 1: Write the failing tests** in `SharedAgendaTest.php`. Copy the fixture helpers of `SectionCalendarAgendaContentTest.php` under new names (e.g. `sEntry`, `sText`, `sAssign`).
  - `it returns the team's entries, holidays and visible modules for the dates`:
    - included: Music's entry inside the range, a holiday inside the range, Music's own text, and Media's "Setup" module shared with Music;
    - excluded: Media's unshared text, an entry outside the range, and a Media-only entry.
  - `it shows published rota data only`: after publishing, change the draft assignment (or add one without publishing). `blocks` shows the published name, not the draft one.
  - `it resolves visibility at view time`: detach Media's module share with Music. The next `SharedAgenda::for` call no longer includes it.
  - `it leaves member views unchanged`: run the existing calendar tests unchanged (see Step 4).

- [ ] **Step 2: Run** `--filter=SharedAgendaTest`. Expected: FAIL.

- [ ] **Step 3: Implement** the refactor and `SharedAgenda::for` as specified. `CalendarDirectory`'s viewer methods keep their exact behaviour, including `ViewAll` and `seesModules`.

- [ ] **Step 4: Run** `--filter=SharedAgendaTest`, then `docker compose exec -T backend php artisan test tests/Feature/Calendar`. Expected: all PASS.

- [ ] **Step 5: Commit** (if authorised): `refactor: read the calendar as a team; SharedAgenda data`.

---

### Task 3: Copy as text

**Files:**
- Create: `backend/app/Portal/Calendar/AgendaText.php`
- Test: `backend/tests/Feature/Calendar/AgendaTextTest.php`

**Interfaces:**
- Consumes: the `SharedAgenda::for()` array (Task 2).
- Produces: `AgendaText::render(array $agenda, string $url): string`. Plain text with `\n` line endings, no HTML and no trailing whitespace.

Format (exact). A blank line separates the header, each month and each entry:

```
Music agenda · 03/01/27 – 24/01/27

January 2027

Sun 03/01/27 · Sunday service · 10:30–12:00 · Main hall
Sunday rota
Bass: Alex Smith (bring DI), Sam Lee
Vocals: Jo Bloggs
Setlist:
Way Maker (https://example.test/way-maker)
Build My Life

Mon 18/01/27 · Bank holiday (holiday)

See it live: https://portal.hzk.test/agenda/TOKEN
```

- The entry line is `D dd/mm/yy` · title · time (if any) · venue (if any). A holiday gets ` (holiday)` and no modules.
- Rota module: each rota's name on its own line, then `Role: Name (note), Name`.
- Text module: `<Module name>:` for the team's own module, or `<Module name> (<Team>):` for a shared one, then its lines.
- Rich text to plain:
  - each `<p>`, `<li>` and `<br>` starts a new line, and `<li>` items keep no bullet;
  - `<a href="X">label</a>` becomes `label (X)`, or just `X` when the label equals X;
  - entities are decoded and empty lines dropped.
- Entries with nothing added are just the entry line. Months appear only when they have entries.

- [ ] **Step 1: Write the failing tests** with hand-built `$agenda` arrays (no database needed beyond unsaved models; use `new CalendarEntry([...])` with `date`, `starts_at`, etc.).
  - `it renders the agenda as plain text`: the whole example above, as an exact string.
  - `it turns rich text into plain lines with links`:
    - `<p>Tom &amp; Jerry</p><ul><li><a href="https://x.test/a">A</a></li><li><a href="https://x.test/b">https://x.test/b</a></li></ul>` gives lines `Tom & Jerry`, `A (https://x.test/a)` and `https://x.test/b`;
    - the output contains no `<`.
  - `it labels shared modules with their team`: `Setup (Media):`.
  - `it handles an empty range`: the header, then `Nothing on the calendar for these dates.`, then the link line.

- [ ] **Step 2: Run** `--filter=AgendaTextTest`. Expected: FAIL.

- [ ] **Step 3: Implement** `AgendaText::render` (use `DOMDocument` or a tag-aware pass for the rich text, not regex on raw HTML).

- [ ] **Step 4: Run** `--filter=AgendaTextTest`. Expected: PASS.

- [ ] **Step 5: Commit** (if authorised): `feat: agenda as plain text`.

---

### Task 4: The public page `/agenda/{token}`

**Files:**
- Create: `backend/app/Http/Controllers/Portal/AgendaShareController.php` (`ROUTE = 'public-agenda'`)
- Create: `backend/resources/views/portal/agenda-share.blade.php`
- Modify: `backend/app/Providers/Filament/PortalPanelProvider.php` (route `agenda/{token}`, `throttle:60,1`, next to `share/{token}`)
- Modify: `backend/resources/views/livewire/portal/partials/calendar-agenda-card.blade.php`: add `$readonly ?? false`. When true:
  - the row is a `<div class="portal-cal__row">`, not a button;
  - there's no `x-on:click` or `wire:click`;
  - `me` is null.
- Modify: `backend/public/css/portal.css` (only if the read-only row needs it)
- Test: `backend/tests/Feature/Calendar/AgendaSharePageTest.php`; add the page to `tests/Feature/Portal/PortalAccessibilityTest.php`

**Interfaces:**
- Consumes: `AgendaShares::live()`, `SharedAgenda::for()`, `AgendaText::render()`.
- Produces: `route('public-agenda', ['token' => $t])` on the portal host. Task 5 links to it.

Page (inside `<x-portal.public-layout>`):
- `<h1>`: `{Team} agenda`; under it, `03/01/27 – 24/01/27`.
- Month `<h2>`s, each with a `<ul class="portal-cal__list">` of `calendar-agenda-card` with `readonly => true`.
- Empty range: the text `Nothing on the calendar for these dates.`
- Buttons:
  - **Copy as text**: Alpine, with the text in a hidden `<textarea x-ref="text">`, using the clipboard-with-fallback pattern from `filament/portal/partials/public-rota-link.blade.php` and a polite "Copied" status;
  - **Open in the portal**: `SectionPage::getUrl(['slug' => $section->slug], panel: 'portal')`, which leads to sign-in when signed out.

- [ ] **Step 1: Write the failing tests:**
  - `it shows the shared agenda without signing in`: a guest GET on the portal host returns 200 and shows the title, the rota names, the shared module's text and the `Open in the portal` link. It doesn't show the unshared module, the draft name or any person's email.
  - `it 404s dead links`: returns 404 for an unknown token, a revoked link, an expired link (travel to the day after), a link to an inactive team, and a rota `view` token.
  - `it escapes entry titles`: an entry titled `<b>Hi</b>` shows as escaped text.
  - `it is read-only`: the response has no `wire:click`.
  - `it is throttled`: the route has `throttle:60,1` (assert on the route's middleware, as other route tests do).
  - In `PortalAccessibilityTest`: the page has one `h1`, the copy button has a name, and the status is `aria-live="polite"`.

- [ ] **Step 2: Run** `--filter=AgendaSharePageTest`. Expected: FAIL.

- [ ] **Step 3: Implement** the controller (`abort_unless($share = AgendaShares::live($token), 404)`), the route, the view and the read-only flag on the card.

- [ ] **Step 4: Run** `--filter=AgendaSharePageTest`, `--filter=PortalAccessibilityTest` and `tests/Feature/Calendar`. Expected: PASS.

- [ ] **Step 5: Commit** (if authorised): `feat: public shared agenda page`.

---

### Task 5: Share from the calendar

**Files:**
- Modify: `backend/app/Livewire/Portal/SectionCalendar.php`
- Modify: `backend/resources/views/livewire/portal/section-calendar.blade.php` (the "⋯" menu)
- Modify: `backend/resources/views/filament/portal/partials/calendar-entry.blade.php` (Share this day)
- Create: `backend/resources/views/filament/portal/partials/agenda-link.blade.php` (the link modal body)
- Test: `backend/tests/Feature/Calendar/ShareAgendaActionTest.php`

**Interfaces:**
- Consumes: `AgendaShares::canShare/create`, `SharedAgenda::for`, `AgendaText::render`, `route('public-agenda')`.
- Produces:
  - `SectionCalendar::canShareAgenda(): bool`.
  - `shareAgendaAction(): Action` (name `shareAgenda`). It opens a form:
    - `range` radio: `week` = This week, `4w` = Next 4 weeks (the default), `custom` = Custom;
    - `from`/`to` DatePickers, shown only for custom.
  - `shareDayAction(): Action` (name `shareDay`, argument `entry`).
  - `agendaLinkAction(): Action` (name `agendaLink`, argument `share`). A modal with no submit, showing:
    - the link in a read-only input, with **Copy link**;
    - **Copy as text**, with the text in a read-only textarea;
    - **Open** (new tab).
  - Both share actions create the link, then `$this->replaceMountedAction('agendaLink', ['share' => $share->id])`.
  - Ranges:
    - `week` = today → the Sunday of this week (`endOfWeek(CarbonInterface::SUNDAY)`);
    - `4w` = today → today + 27 days;
    - `day` = the entry's date for both ends.

The "⋯" menu shows when `canManageSettings() || canShareAgenda()`. It lists:
- **Share agenda** (`heroicon-o-share`) when the user can share;
- **Shared agenda links** (Task 6);
- **Calendar settings**, only when `canManageSettings()`.

**Share this day** sits next to the entry pop-up's actions and shows whenever `canShareAgenda()`, including for members who can't edit the entry.

- [ ] **Step 1: Write the failing tests** (Livewire, using the fixtures from Task 2's test file):
  - `it shares the next 4 weeks by default`: a Member calls `shareAgenda` with defaults. There's one agenda link from today to today+27. The mounted action is now `agendaLink`, showing a URL that contains `/agenda/`.
  - `it shares this week and a custom range`: `week` ends on Sunday. `custom` 2027-01-03 → 2027-01-24 stores those dates.
  - `it rejects bad custom ranges`: `to` before `from`, and over 3 months, each give a form error on `to` with the service's message, and create no link.
  - `it shares a single day from an entry`: `shareDay` with the entry gives `starts_on = ends_on = entry date`.
  - `it offers sharing to members and super admins only`:
    - a Member sees the "⋯" menu with Share agenda but no Calendar settings;
    - a super_admin non-member can share on Music;
    - a ViewAll non-member can't (the action is hidden, and calling it creates nothing).
  - `it sends nothing`: `Notification::fake()` and `Mail::fake()`, then share; nothing is sent.
  - `it shows copy text in the link modal`: the `agendaLink` modal contains `See it live:` and the link.

- [ ] **Step 2: Run** `--filter=ShareAgendaActionTest`. Expected: FAIL.

- [ ] **Step 3: Implement** the actions, the menu change and the modal partial. Map `InvalidArgumentException` to a validation error on `to`. Every action re-checks `canShareAgenda()` server-side.

- [ ] **Step 4: Run** `--filter=ShareAgendaActionTest` and `tests/Feature/Calendar`. Expected: PASS.

- [ ] **Step 5: Commit** (if authorised): `feat: share the agenda from the calendar`.

---

### Task 6: Shared agenda links list, docs and the /gh skill

**Files:**
- Modify: `backend/app/Livewire/Portal/SectionCalendar.php`
- Modify: `backend/resources/views/livewire/portal/section-calendar.blade.php`
- Create: `backend/resources/views/filament/portal/partials/agenda-links.blade.php`
- Modify: `README.md` (the Calendar section: a short "Sharing the agenda" paragraph, generic wording with no org names)
- Add: `.claude/skills/gh/SKILL.md` (already written; stage it with this task)
- Test: `backend/tests/Feature/Calendar/AgendaLinksListTest.php`

**Interfaces:**
- Consumes: `AgendaShares::listFor/canRevoke/revoke`, `agendaLink` (Task 5).
- Produces:
  - `agendaLinksAction(): Action` (name `agendaLinks`): a modal with no submit. It lists each live link as `03/01/27 – 24/01/27 · by {creator name}`, with **Copy link** and **Revoke**. Revoke shows only when `canRevoke`.
  - `revokeAgendaLink(int $shareId): void`: re-checks `canRevoke`, and finds the share only within this section's agenda links (otherwise 404).
  - Empty state: `No shared agenda links yet.`

- [ ] **Step 1: Write the failing tests:**
  - `it lists own links for members and all for admins`: matches `listFor` as seen through the modal's rendered HTML.
  - `it revokes by role`:
    - a member revokes their own link; the link is dead (`AgendaShares::live` is null) and drops off the list;
    - a member calling `revokeAgendaLink` on another member's link changes nothing and gets the existing `refuse` notification;
    - a Music Admin can revoke it.
  - `it ignores tampered ids`: `revokeAgendaLink` with a Media agenda link's id, or a rota share's id, from the Music calendar changes nothing.

- [ ] **Step 2: Run** `--filter=AgendaLinksListTest`. Expected: FAIL.

- [ ] **Step 3: Implement** the action, the partial and the method. Write the README paragraph.

- [ ] **Step 4: Run** the full suite: `docker compose exec -T backend php artisan test`. Expected: all PASS, apart from the known flaky `UserManagementTest` global search, which passes on rerun.

- [ ] **Step 5: Commit** (if authorised): `feat: manage shared agenda links; /gh skill`.
