# Rota MVP: design

> Builds on [portals release 1](2026-12-13-portals-design.md) and [website pages in sections](2026-12-13-portal-section-pages-design.md). The planning notes and every owner decision are in [2026-12-13-portals-rota-design.md](2026-12-13-portals-rota-design.md). This document turns them into a buildable design.

## Intent

Rotas are currently organised ad hoc in group chats. People miss messages, last-minute changes cause clashes, and an admin has to be around to sort out every change. The rota gives each section **one place everyone trusts for who's on when**:
- Portal Admins collect availability on a calendar.
- They build the rota from the section's members, using tags and availability to pick.
- They publish it, and the people on it are emailed their dates.
- They can share a read-only link with anyone.

The rota is the portal's main selling point.

## Goals

- A Portal Admin can create rotas in their section, choose dates on a large month calendar (or with a repeating pattern), and optionally define roles.
- Members give their availability (Available or Unavailable) for a rota's dates on the same calendar.
- The Portal Admin builds the rota in a dates × roles grid. Each change saves immediately, and the grid stays in sync with other admins by polling.
- The member picker puts people whose **tags** match the role first, and shows each person's availability.
- Publishing emails everyone on the rota their dates. Later changes stay unpublished until **Publish changes**, which emails **only the people affected**.
- Members see the published rota. A **revocable shareable link** shows it read-only to anyone, always the latest published version.
- Tags on section memberships, set by Portal Admins (portal) and HZK Admins (admin).

## Non-goals (MVP)

- "Can't make it", swaps, drop-out requests or approvals. Admins fix the rota themselves.
- Reminders before a date. (The only extra emails are the one-off "give your availability" request and "rota withdrawn".)
- Websockets (Laravel Reverb) and instant sync. Polling only.
- ChurchSuite sync (designed for later; see "Data ownership").
- ~~More than one entry per day in one rota. Use two rotas (for example "Morning" and "Evening") or the date's label.~~ Superseded by the [calendar design](2026-12-14-calendar-design.md): rota dates point at calendar entries, and a day can have several.
- Times and calendar invites (`.ics`).
- Admin-panel screens for building rotas. Rotas are managed in the portal.
- Editable rota email templates. They use fixed copy for now and can join Portal → Email settings later.

## Anti-goals

- Members or the public seeing **unpublished** edits.
- Someone getting an email for a change that didn't affect them.
- A member of one section seeing or editing another section's rota.
- Shareable links that can't be revoked, or that reveal anything beyond the rota itself (no emails, no member list).

## Approaches considered

**Calendar** (owner chose A):

| | Approach | Trade-off |
|---|---|---|
| **A (chosen)** | A month grid built in Livewire, drawn on the server with plain CSS (no front-end build) | No new dependencies, fits the portal's look, easy to test. Month view only. |
| B | FullCalendar through a Filament plugin | Polished, with several views, but a large third-party JS bundle, plugin assets and harder styling and testing. |
| C | Filament date picker | Not the large calendar the owner asked for. |

**Live sync** (owner chose A):

| | Approach | Trade-off |
|---|---|---|
| **A (chosen)** | Livewire polling (`wire:poll.5s.visible`) | No infrastructure. Changes appear within about 5 seconds. Last write to a cell wins. |
| B | Laravel Reverb websockets | Instant, but needs a new container, an nginx websocket route and TLS. Planned for later. |

**What members and the public see:** the **latest published state**, not the live draft. Edits made after publishing are visible only to Portal Admins until **Publish changes**. *Builder's call, and it follows from two owner decisions: "update live once published" and "email only the people affected on Publish changes". Showing drafts publicly would leak changes before anyone was told.*

## Design

### Permissions

- **Manage rotas** (create, edit, dates, roles, building, publishing, sharing): `SectionDirectory::canManageRotas(User, PortalSection)`. It uses the same rule as `canManageMembers`: Portal Admin of the active section, **or** a holder of `ManageAllMembers:PortalSection`. It's membership-based and doesn't go through the Gate, because Shield's `super_admin` Gate::before would otherwise bypass it.
- **View published rotas and give availability:** any member of the section. Holders of ViewAll/ManageAllMembers can view rotas, but only members are listed and only members can give availability.
- **Shareable link:** anyone with the token, while the rota is published and the share isn't revoked.
- Non-members get a **404** for any rota URL, consistent with sections.

### Data

All tables cascade when their parent is deleted, and deleting a section deletes its rotas.

| Table | Columns |
|---|---|
| `portal_section_user` (existing) | **add** `tags` JSON (array of lowercase strings, default `[]`) |
| `rotas` | `id`, `portal_section_id`, `name`, `description` (nullable), `status` (`draft`\|`published`), `availability_open` (bool, default false), `availability_requested_at` (nullable), `published_at` (nullable), `changes_published_at` (nullable), timestamps |
| `rota_roles` | `id`, `rota_id`, `name`, `suggested_tags` JSON (default `[]`), `sort`, timestamps |
| `rota_dates` | `id`, `rota_id`, `date` (date), `label` (nullable string, for example "Morning service"), `notes` (nullable text), timestamps. Unique (`rota_id`, `date`). |
| `rota_availabilities` | `id`, `rota_date_id`, `user_id`, `status` (`available`\|`unavailable`), timestamps. Unique (`rota_date_id`, `user_id`). No row means **Not assigned**. |
| `rota_assignments` | `id`, `rota_date_id`, `user_id`, `rota_role_id` (nullable; null when the rota has no roles), timestamps. Unique (`rota_date_id`, `user_id`, `rota_role_id`). |
| `rota_published_assignments` | The same columns as `rota_assignments`: a **snapshot taken at the last publish**. Members and the share view read this. "Publish changes" compares it with the current assignments. |
| `public_shares` | `id`, `shareable_type`, `shareable_id` (morph), `token` (64 random chars, unique), `created_by` (nullable user), `revoked_at` (nullable), timestamps. Generic, so later features ("share availability") reuse it. |

Removing a member from a section deletes their future assignments and availability in that section's rotas. Past dates are kept.

### Services (`App\Portal\Rotas\…`)

Pages call services. They never write Eloquent directly, so ChurchSuite can take over ownership later.
- `RotaCalendar`:
  - `toggleDate(Rota, CarbonImmutable)`.
  - `addPattern(Rota, int $weekday, CarbonImmutable $from, CarbonImmutable $to)`: adds that weekday between the two dates inclusive, skips existing dates, and allows at most 60 dates per call.
  - `month(Rota, int $year, int $month): array`: the grid data.
  - Removing a date also removes its availability and assignments.
- `RotaAvailability`:
  - `set(RotaDate, User, ?status)`: null clears the answer.
  - `forMember(Rota, User)`.
  - `summary(Rota)`: per date, how many are available, unavailable or haven't answered.
  - Only members of the section can answer, and only while `availability_open`.
- `RotaBuilder`:
  - `assign(RotaDate, User, ?RotaRole)` and `unassign(…)`.
  - `candidates(Rota, RotaDate, ?RotaRole): Collection` returns the section's members ordered by:
    1. Tag match with the role's `suggested_tags`.
    2. Availability (Available, then Not assigned, then Unavailable).
    3. Name.
  - Each candidate carries its availability and its tags. Members marked Unavailable can still be picked, with a warning.
- `RotaPublisher`:
  - `publish(Rota)`: the first publish. Snapshots the assignments, sets `published_at`, and emails everyone assigned.
  - `pendingChanges(Rota): RotaChanges`: who was added to or removed from which dates, including role changes.
  - `publishChanges(Rota)`: snapshots, sets `changes_published_at`, and emails only the affected people.
  - Emails are queued and sent after commit, and only to users who have an email address.
- `RotaShares` (generic `PublicShares`):
  - `create(Model)` (one active share per item).
  - `revoke(PublicShare)`.
  - `regenerate(Model)`.
  - `resolve(string $token): ?Model` returns null when revoked.

### Portal screens

**Section page:** a **Rotas** header button, next to Members, for everyone who can see rotas. Under the page cards, a small "Rotas" strip lists published rotas. When `availability_open`, it shows a "Give your availability" prompt.

**`/sections/{slug}/rotas`**: the list.
- Members see published rotas, and any with availability open.
- Managers also see drafts, and have **New rota**, which takes a name, an optional description and optional roles.

**`/sections/{slug}/rotas/{rota}`**: one rota, with tabs.
1. **Calendar** (managers):
   - A large month grid with previous and next month buttons.
   - Clicking a day adds or removes it as a rota date.
   - The "Repeat…" helper takes a weekday, a from date and a to date.
   - Each date can be clicked to edit its label and notes.
   - A switch for **Collect availability**.
2. **Availability:**
   - **Members:** the same month grid. Rota dates show their answer, and clicking cycles Not assigned → Available → Unavailable → Not assigned. It's read-only when collection is closed.
   - **Managers:** a dates × members table of answers with counts.
   - The view refreshes every 5 seconds (`wire:poll.5s.visible`).
3. **Build** (managers):
   - The rows are dates (with label). The columns are roles, or a single "People" column when the rota has no roles.
   - Each cell shows the people assigned, each with a remove ×, and an add picker. The picker is searchable, ordered by the candidates rule, shows tag chips and an availability badge, and warns on Unavailable members.
   - Each change saves immediately. The grid refreshes every 5 seconds.
   - The roles editor sits above the grid: add, rename, reorder and remove roles, and set each role's suggested tags. Removing a role deletes its assignments, after a confirmation.
4. **Publish & share** (managers):
   - The status (Draft or Published, with dates).
   - **Publish** on the first publish. After that, **Publish changes**, enabled only when there are pending changes, with a preview: "Ana: added 14 Dec (Keys); Ben: removed 14 Dec".
   - **Shareable link:** create, copy, revoke and regenerate. Available only once published.
5. **The member view of a published rota:** a read-only dates × roles table from the published snapshot. The member's own entries are highlighted, and a "Your dates" list sits at the top.

**Members page and admin members tab:** a **Tags** field (TagsInput, lowercased) on each membership. Portal Admins edit it in the portal, and HZK Admins in Admin → Portal → Sections → Members. The members table shows the tags.

### Shareable view

- Lives at `/share/{token}` on the portal host, as a guest route.
- **Barebones read-only** page in the portal theme, marked `noindex`.
- Shows the rota name and description, then a dates × roles table of **full names** from the published snapshot, with date labels and notes.
- Shows no emails, member lists or links back into the portal.
- Returns a **404** if the token is unknown or revoked, the rota isn't published, or the section is inactive.

### Emails

These use fixed copy (`BrandedTemplateMailable` layout), are queued and are always sent:
- **Rota published** (to each assigned member): "You're on the {rota} rota for {section}". Lists their dates with roles, and links to the rota in the portal and to the shareable link if one exists.
- **Rota changes** (to each affected member): "Changes to the {rota} rota". Lists the dates they were **added** to (with role) and **removed** from, and the same links.

### Data ownership and ChurchSuite (later)

Our tables hold the data, as in the main doc's "Data ownership and external systems". The mapping for later is Rota → rota, RotaDate → rota date, Assignment → serving, and Unavailable → rota unavailability. Nothing ChurchSuite-specific is built now.

### Rules settled during the builder check (builder's calls unless marked)

- **Infrastructure:** the Docker queue worker already runs (`queue` service). Emails extend the existing `App\Mail\BrandedTemplateMailable`, are queued with `afterCommit()`, and tests use `Notification::fake()`/`Mail::fake()`.
- **Timezone and past dates:** new `config('portal.timezone')` = `env('PORTAL_TIMEZONE', config('app.timezone'))`. "Today", the grid's today marker and "past" are computed in it. **Past dates are read-only:** they can't be toggled, assigned, unassigned or answered, and they never count as pending changes.
- **Snapshot contents:** `rota_published_assignments` stores denormalised copies of the date (`date`, `label`, `notes`) and the role (`role_name`, `role_sort`), plus `user_id` and the source ids (nullable, `nullOnDelete`). Edits to labels, notes, role names and dates therefore stay unpublished until Publish changes. The member and share views read only the snapshot.
- **Diff rules:**
  - A person is **added** for (date, role) pairs present now but not in the snapshot, and **removed** for pairs in the snapshot but not now. A role change shows as removed from one role and added to the other.
  - A deleted date shows as removed for everyone in it.
  - Label or notes changes with the same people aren't sent as individual emails, but do enable Publish changes.
  - One email per affected person lists all of their changes.
- **Member leaves the section:** their future assignments and availability are deleted, **and their future snapshot rows too**, so they disappear from the member and share views. They aren't emailed. Past rows stay.
- **Publishing and sharing:**
  - Publish is allowed with no assignments (nobody is emailed).
  - `changes_published_at` is display only.
  - A share exists independently of status. The share view returns 404 while the rota isn't published.
  - Regenerate revokes the active share and creates a new one.
- **Roles:**
  - One person may hold several roles on a date. There are no capacities in the MVP.
  - Uniqueness of (date, user, role), including a null role, is enforced in `RotaBuilder` (PostgreSQL treats null as distinct), backed by the unique index for the non-null case.
  - When a rota gains roles, existing assignments with no role stay and show in a **"People (no role)"** column. That column only appears when such assignments exist.
- **Tags:** free text, lowercased, trimmed and deduplicated. A candidate **matches** a role when it shares any tag with the role's `suggested_tags`. More shared tags ranks higher.
- **Availability opens (owner):** when a manager switches **Collect availability** on for the first time, every member of the section with an email address gets one "Give your availability for {rota}" email, with a link to the calendar. Reopening later sends nothing. `rotas.availability_requested_at` records that it was sent.
- **Withdrawing a rota (owner):**
  - Managers can **Unpublish** a published rota (back to draft, hidden from members, share view 404) or **Delete** any rota, after a confirmation.
  - On unpublish or delete of a published rota, everyone in the snapshot on **future** dates gets one "The {rota} rota has been withdrawn" email.
  - Deleting a draft sends nothing.
  - Republishing after unpublish behaves like a first publish (everyone assigned is emailed).
- **Rotas strip and button:** shown only when the section has at least one rota visible to the viewer. Managers who aren't members (ManageAllMembers holders) can manage and see drafts, but don't appear in the picker and can't give availability.

## Tests (TDD)

- **Permissions:**
  - A Portal Admin can manage rotas.
  - A ManageAllMembers holder can manage rotas.
  - An ordinary member can view and give availability, but can't manage.
  - A non-member gets 404 on every rota URL.
  - Tampering with locked rota and section ids is refused.
- **Calendar:**
  - Toggling a date adds and removes it.
  - The pattern adds only the right weekday within range, skips existing dates and is capped at 60.
  - Removing a date clears its availability and assignments.
- **Availability:**
  - The cycle works.
  - Non-members are refused.
  - Answers are refused once collection is closed.
  - The summary counts are right.
- **Builder:**
  - Assign and unassign work, and a duplicate assignment is refused.
  - Candidates are ordered: tag match, then availability, then name.
  - Members marked Unavailable can still be assigned.
- **Publish:**
  - The first publish emails everyone assigned, once each, listing their dates.
  - The pending-changes diff (added, removed, role changed) is correct.
  - Publish changes emails only the affected people.
  - Members and the share view show the snapshot, not draft edits.
- **Share:**
  - Create, revoke and regenerate work.
  - The view returns 404 when the token is revoked, the rota is unpublished or the section is inactive.
  - The view shows no emails.
- **Tags:** set in the portal and in admin, lowercased and deduplicated.
- **Member removal:** removing a member from a section removes their future assignments and availability, and keeps past ones.
- **Polling:** the Build and Availability components render with `wire:poll`.

## Left to the builder

- Exact page and component class names within `App\Filament\Portal\…` and `App\Portal\Rotas\…`.
- The month grid's markup and CSS (in `portal.css`), and how the date editor opens (modal or inline).
- How the candidate picker is built, as long as the ordering and labelling rules hold.
- Whether the Rotas strip on the section page goes above or below the page cards. Default is below.

## Revisions after owner testing (2026-12-13)

- **Section page tabs:** **{site name}** (the website page cards) first, then **Rotas**. Each shows only when it has content. The default is the website tab.
- **Availability calendar:** only answerable rota dates are clickable. Other days are greyed out, and past or closed dates show a locked style. A hint line sits above the calendar.
- **Member picker:** opens as a **pop-up** over the page, instead of a dropdown inside the table, so it's never clipped. It's split into **"Suggested for {role} ({tags})"** and **"Everyone else"**, each **alphabetical** with no ranking. Availability is shown as a badge.
- **Role order:** drag the role **column headers** on the build table, which replaces the up/down buttons.
- **New roles** get their suggested tags pre-filled from the role name (editable).
- **Mini status calendar on Build** (owner): a small month calendar above the build table with a dot on each rota date:
  - **green:** every role has at least one person (a rota with no roles: at least one person), **or** the admin marked the date complete;
  - **yellow:** some assignments but not complete;
  - **grey:** nobody assigned.

  Clicking a dotted date scrolls to and highlights its row. This replaces the idea of a second full calendar build view.
- **Mark date complete** (owner): in the builder, a per-date toggle **Complete**, stored as `rota_dates.completed_at` (nullable). The date counts as green even if roles are empty. It's a draft-side editing aid and isn't part of the published snapshot.
- **Review & publish** replaces "Publish & share" (managers only). It shows **stats**:
  - assignments per member, with dates where someone holds two roles flagged;
  - unfilled role slots per date;
  - people assigned on dates they marked Unavailable;
  - members not used;
  - availability answers (answered / not yet).

  Then the publish controls, the preview of changes and the share link. **Delete moves to a "⋯" menu in the rota page header**, with a confirmation. Unpublish stays with Publish.
- **Announcement** (owner):
  - A rota has an optional `announcement` (plain text, max 1000, for venue or time changes and similar). The published version is snapshotted (`rotas.published_announcement`), and the member view and share page show the **published** announcement at the top.
  - Publish and Publish changes treat an announcement change as a pending change.
  - When a newly published announcement differs from the previous one, **everyone in the future snapshot** gets an **email** and a **Filament database notification** (the portal bell): "Update to the {rota} rota: {announcement}", linking to the rota. This needs the `notifications` table and `->databaseNotifications()` on the portal panel.
- **Copy roles from an existing rota** (owner): the New rota form has an optional "Copy roles from…" select listing the section's other rotas. It copies role names, suggested tags and order, but not dates, assignments or availability.
- **Rota summary line** (owner): wherever rotas are listed (the rotas list and the section's Rotas tab), each rota shows a summary derived from its dates, plus its description beneath when there is one:
  - all dates fall on one weekday, exactly 7 days apart: **"Every {weekday} · {first} – {last}"**;
  - one weekday with gaps: **"{Weekday}s · {first} – {last}"**;
  - mixed weekdays: **"{n} dates · {first} – {last}"**;
  - one date: the date itself;
  - no dates: **"No dates yet"**.
