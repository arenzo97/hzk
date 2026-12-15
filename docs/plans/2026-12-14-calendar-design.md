# Calendar: design

> Builds on [portals release 1](2026-12-13-portals-design.md) and the [rota MVP](2026-12-13-rota-mvp-design.md). It is a **refactor of the rota**: rota dates stop owning their own dates and point at calendar entries instead. Tracked in issue #79 (sub-issue of #37 Portal), whose Gherkin scenarios are the acceptance criteria.

## Intent

Teams (portal sections) work together around the same events. Music and Media both serve the Sunday service, and Ushers need to know which days they're on. Today each rota keeps its own list of dates with a label and notes. Nothing joins them up, and there's nowhere to put information that isn't "who's serving".

The **Calendar** becomes the **hub** and the **source of truth** for what is happening, when and where. Teams hang their information on its entries:
- who's serving (from rotas);
- notes such as a setlist or setup, with links to songs.

Each team sees what concerns it. Teams choose what to share with which other teams.

## How it works today

Teams post each week's line-up and setlist as separate messages in a group chat. A real (anonymised) example is in issue #79 under "How it works today":
- The band lead posts the line-up: roles with one or more people, and small notes next to people.
- The worship lead posts the setlist: song, key and a YouTube link per song.

The Rota module and a Setlist text module replace these two messages.

## Goals

- One shared calendar of **entries**: events (date, optional start/end time, title, venue) and holidays.
- Each event is linked to the **teams involved**. A team only sees entries it is linked to, plus holidays.
- On a section page, the **Rotas tab is replaced by Calendar**. The Rotas header button stays. Portal Admins also get a **Calendar settings** tab.
- In Calendar settings, a Portal Admin manages the team's **modules**: a Rota module (on by default, private by default) and any number of **text** modules (e.g. Setlist, Setup, Notes).
- Each module is **private** to the team or **shared with chosen teams**. Sharing is one-directional: Music sharing Setlist with Media doesn't share anything of Media's with Music.
- Text modules are **rich text with links** so setlists can link to songs.
- Rotas pick the calendar entries they cover. A rota manager can also create a new team entry from inside the rota.
- A **Manage calendar** permission lets trusted people (e.g. a church office) manage shared entries and holidays in the portal. HZK Admins with the same permission can fix anything in **Admin → Portal → Calendar**. super_admin has it.
- Section members can be **people without an account**. They are added by Portal Admins and appear in rota pickers and on the calendar like anyone else.
- A Portal Admin can set a rota's availability to **Not set / Unavailable only**, where not answering means available.
- A rota can be made **public**: a secret, revocable link where non-account people pick themselves, give availability and then see the published rota.
- The data model is ready for more module types (setlists with songs, keys and order) and for APIs and integrations (ChurchSuite, `.ics`).

## Non-goals (this release)

- Structured setlists (song library, keys, order). Setlist is a text module for now.
- Custom-field or JSON modules.
- A public API, `.ics` feeds and ChurchSuite sync. The shape is designed for them (see "Module contract") but they aren't built.
- A managed venue list. The venue is free text.
- A personal "all my teams" calendar page that merges every section. The Calendar tab is per section for now.
- Reminders, swaps and "can't make it" (still out, as in the rota MVP).
- Verification on the public rota (email codes or personal links), and remembering who you picked.
- Websockets. Polling stays where the rota already uses it.

## Anti-goals

- A team seeing another team's module that wasn't shared with it.
- A team seeing entries it isn't linked to (except holidays).
- Members or other teams seeing **unpublished** rota changes on the calendar.
- Two sources of truth for a date: if an entry moves, every rota on it follows.
- Unsafe HTML from text modules (the portal is an authenticated origin).
- The public rota link exposing account holders, drafts, tags, emails or phone numbers, or letting anyone change assignments.

## Decisions (owner)

- The calendar is the source of truth and the hub. Rotas feed into it, and rota dates point at calendar entries.
- One shared calendar with permission-based views. Entries are linked to specific teams (option B). Holidays are for everyone.
- Modules are per team, managed in a Calendar settings tab (Portal Admins only). The types for now are Rota and Text. Teams can keep adding modules.
- Sharing is set per module: private, or shared with chosen teams.
- Rota is on by default and **not shared** by default.
- Rota managers pick entries from the calendar **or** create a new team entry from inside the rota (option b).
- Manage calendar is a portal permission. HZK Admins with the same permission can fix calendars in the admin panel, and super_admin has it by default.
- Storage: **approach A**. A slim rota link to each entry, and a typed table per module type, behind a common module contract. JSON storage (approach C) was rejected because setlists and integrations want real rows.
- Setlist and notes allow URLs and hyperlinks.
- **Not every member has an account.** People become their own records, and an account is optional (option A). This applies to rota building too.
- **Public rota** is a per-rota setting. Its link lets people without an account pick themselves from a picker (non-account people only), give availability and see the published rota. It is **trust-based** for the MVP: no verification and no remembered choice. Admins have the final say in the rota.

## Approaches considered

| | Approach | Trade-off |
|---|---|---|
| **A (chosen)** | Rota keeps a slim `rota_dates` link (rota + calendar entry + completed). A typed table per module type. | Smallest rota refactor. Real rows for queries, constraints and integrations. One table per new module type. |
| B | Drop `rota_dates`. Availability, assignments and the snapshot point at entries directly. | One fewer table, but rewrites most rota services and tests, and "mark complete" needs a new home. No visible gain. |
| C | One generic `module_values` JSON table. | Flexible, but loosely typed, hard to query ("what did we play last month?") and drifts in shape over time, which hurts APIs. |

The uniform API shape that made C attractive comes from the **module contract** instead (below).

## Design

### Data

New tables:

```
calendar_series            id, title, venue, starts_at time?, ends_at time?, rule (json: weekly|monthly-nth),
                           starts_on, until?, owner_section_id?, created_by, timestamps
calendar_series_section    calendar_series_id, portal_section_id (both cascade), unique pair
calendar_entries           id, calendar_series_id? (nullOnDelete), is_detached (bool), type (event|holiday), date,
                           starts_at time?, ends_at time?, title, venue?, owner_section_id? (nullOnDelete),
                           created_by?, timestamps
calendar_entry_section     calendar_entry_id, portal_section_id (both cascade), unique pair
calendar_modules           id, portal_section_id (cascade), type (rota|text), name, sort, timestamps
calendar_module_shares     calendar_module_id, portal_section_id (both cascade), unique pair
calendar_texts             id, calendar_module_id, calendar_entry_id (both cascade), body (text, sanitised HTML),
                           updated_by?, timestamps, unique (module, entry)
```

- `owner_section_id` null means a **central** entry (made by a Manage calendar holder). A value means a **team entry** made by that section's Portal Admins.
- Holidays have no team links and no owner section.
- Times are optional. An entry with no time is all-day.
- A series keeps its own team links (`calendar_series_section`), and every entry it generates copies them. *(My call.)*
- `is_detached` is set when a single series entry is edited on its own ("this one"). "This and following" and the top-up leave detached entries alone. *(My call.)*
- There is no cancelled state: cancelling an entry means deleting it. *(My call.)*

Rota changes. The calendar ships as part of PR #70 (Portals), so the rota hasn't been released. **Edit the `create_rota_*` migrations in place, with no data conversion** (owner). Fold `add_completed_at_to_rota_dates` into the create migration. Dev databases are rebuilt.

- `rota_dates` becomes (`rota_id`, `calendar_entry_id` cascade, `completed_at`) and is unique on the pair. `date`, `label` and `notes` are gone. A rota can therefore cover **two entries on the same day** (morning and evening), which removes the MVP's one-per-day limit.
- `rota_published_assignments` gains `calendar_entry_id` (nullOnDelete). It keeps its denormalised `date` and `label` (label = entry title at publish time) so the snapshot and history survive an entry being deleted. `notes` is dropped.
- `RotaDate` gets `date`, `label` and `notes` helpers that read through to the entry, so most rota code changes only in queries that filter by date (these join `calendar_entries`).

### People (members with or without an account)

Owner: option A. Today memberships, tags, availability, assignments and the snapshot are keyed to `users`, which require an email and password. They are re-keyed to a new **person** record. The migrations are edited in place.

```
people                     id, first_name, last_name, email? (unique when present), phone?, created_by?, timestamps
users                      + person_id? (unique, nullOnDelete): the optional account link, kept on users so User::portalSections() stays a real relation
portal_section_user  ->    portal_section_person: portal_section_id, person_id, role, tags, invited_by, timestamps
rota_availabilities        person_id instead of user_id, + source (portal|public_link)
rota_assignments           person_id instead of user_id, + note? (80, plain text)
rota_published_assignments person_id instead of user_id, + note?, + calendar_entry_id
```

- A user has at most one person, created on demand (when first added to a section). Admin-only users never need one. Signing in, invites, Shield roles and the bell stay on `users`. Everything about **who serves** is on `people`. *(My call.)*
- **Adding someone** on the section Members page offers:
  - **Invite** (as today): email required. Creates the user and person, or links an existing one by email.
  - **Add without an account**: name, plus optional email and phone. Creates a person only.
- A non-account person can be **invited later**. The invite creates a user and links it to the same person, so history is kept. A person whose email matches an existing user is linked rather than duplicated. *(My call.)*
- Portal Admin rights, the "pending user" rule and last-admin protection need an account. Only people with a linked user can be Portal Admins. *(My call.)*
- **Notifications (owner, revised 2026-12-14):** people **without an account get no notifications**: no emails and no bell. They aren't on the platform, so they see their rota through the public rota link. Account holders are notified as before: the bell plus the existing rota emails.
- `RotaCleanup::memberLeft` and member removal work on people.
- A person is only deleted when they're in no section and have no account. Past published rows keep their name. *(My call.)*

### Public rota (trust-based)

- It is a per-rota setting in the rota's "⋯" menu: **Make public / Turn off public link**. It reuses `public_shares`, with a separate kind from the read-only share link, so each can be revoked on its own. *(My call.)*
- The public page at `/r/{token}`, on the portal host, has no sign-in. It shows:
  1. **Who are you?** A picker listing only the section's **non-account** people, by name. Account holders are told to sign in.
  2. **Availability** for the chosen person on the same month calendar members use, for the rota's future dates, while the rota is collecting availability. Each answer saves straight away, marked `source = public_link`.
  3. **Rota view**: the published rota only (as on the share page), with the chosen person's own dates highlighted.
- There is **no verification and nothing is remembered** between visits: every visit starts at the picker (owner). Admins have the final say.
- The page shows names only: no emails, phones, tags or account holders. It's rate-limited, and a revoked or unknown token gives a 404.
- In the builder, admins see a small marker on availability that came from the public link.

### Availability mode (per rota)

The owner wants Portal Admins to be able to limit availability to "unavailable only".

- A new `rotas.availability_mode` column: `available_unavailable` (default, today's behaviour) or `unavailable_only`. It's set when the rota is created and editable in its settings.
- **Unavailable only:** members (and the public rota) see two choices, **Not set** and **Unavailable**.
  - Not set means *assumed available*.
  - In the picker, people with Not set count as available (Suggested, with no warning), and Unavailable is flagged as today.
- **Stats** in unavailable-only mode report "unavailable" counts per date and per person, not "responded / not responded". *(My call.)*
- **Switching** from available/unavailable to unavailable-only keeps the stored rows but treats Available as Not set. Switching back shows them again. Nothing is deleted. *(My call.)*

### Assignment notes

The owner wants an optional short note next to a name on the rota, e.g. "James (support back up)" or "Henry (supervising keys)".

- `rota_assignments.note`: a nullable string of at most 80 characters, plain text. It is copied into `rota_published_assignments.note` on publish.
- Admins set it in the build grid: each assigned name has a small "Add note" or edit control in the cell pop-up. It saves straight away, like assignments.
- It shows in brackets after the name everywhere the rota is shown: the build grid, the published rota, the calendar's Rota module, the share page, the public rota and emails. It is always escaped.
- Adding or changing a note on a published rota counts as a change for **that person only**: it appears under Publish changes and they're emailed. *(My call.)*
- Several people in one role mean **all** of them serve (owner: "Joseph/Mary" means both). No either/or option.

### Module contract

```php
interface CalendarModuleType
{
    public function key(): string;                       // 'rota', 'text'
    public function forEntry(CalendarModule $module, CalendarEntry $entry): ?array; // API/data shape, null when empty
    public function render(CalendarModule $module, CalendarEntry $entry): ?View;
}
```

- A registry maps `calendar_modules.type` to the class. Adding a type later means one table, one class and one registry line.
- The calendar view and any future API build an entry as `{date, times, title, venue, type, teams, modules: [{type, name, team, data}]}`. Consumers see one shape whatever the storage.
- **Text:** `data = {html}` from `calendar_texts`.
- **Rota:** `data = {rotas: [{name, roles: [{name, people: [...]}]}]}` from the **published snapshot only**, for this team's rotas covering the entry.

### Who sees what

Reading goes through one service, `App\Portal\Calendar\CalendarDirectory`, following the portal's data-ownership rule.

- **Entries a section sees:** entries linked to that section, plus all holidays.
- **Modules on an entry, for a viewer looking from section S:**
  - S's own modules;
  - plus modules of **other teams linked to the same entry** that are shared with S.
  - A shared module never shows on an entry the viewer's section isn't linked to.
- The viewer must be able to see section S (`SectionDirectory::findForUser`), otherwise 404 as today. `ViewAll` holders see a section's calendar read-only, as that section would see it.
- **Rota module data** only ever comes from `rota_published_assignments`. Drafts never show.

### Who can change what

All checks are membership- and permission-based in services, **never Gate** (Shield's `Gate::before` would let super_admin bypass section rules). This is the same as the rest of the portal.

| Action | Who |
|---|---|
| Create, edit or delete **central** entries, series and holidays; link any entry to teams | `Manage:Calendar` holders (portal **Calendar** page, and Admin → Portal → Calendar) |
| Create, edit or delete **team entries** of section S (entries owned by S) | S's Portal Admins (`canManageRotas`), and `Manage:Calendar` holders |
| Manage S's modules and sharing (Calendar settings) | S's Portal Admins, and `ManageAllMembers` holders |
| Write S's text modules on any entry S is linked to | S's Portal Admins |
| Read | members of a linked section, as above |

- `Manage:Calendar` is a new custom Shield permission (named `Manage:CalendarEntry` in Shield's convention), like `ManageAllMembers:PortalSection`.
- Holding it grants portal access, as `ViewAll` does, so an office user needs no section.

### Portal UI

**Section page tabs:** website (as now), **Calendar**, **Calendar settings** (Portal Admins only). The "Rotas" tab is removed, and the Rotas header button stays.

**Calendar tab:**
- An **agenda** of upcoming entries by default: grouped by month, phone-friendly, with a "show past" toggle.
- A **month** view toggle reuses the rota month-grid styles.
- Each row shows the date, time, title, venue, team badges and small markers for which modules have content.
- Clicking an entry opens a **pop-up** (same pattern as website posts) with the entry details and one block per visible module, in module `sort` order. The team's own modules come first, then shared ones labelled with their team.
- Portal Admins edit their team's text modules inline in the pop-up, using a rich editor with bold, italic, lists and links.
- One **New entry** button. Someone who can add both kinds first picks **Add team entry** (Portal Admins: this team's own calendar) or **Add public entry** (Manage calendar holders: linked to the teams they choose). Someone who can add only one kind goes straight to that form.

```
Calendar   [Agenda | Month]                          [+ New entry]     
JANUARY
Sun 4   10:30–12:30  Sunday Service · Main hall   Music · Media · Ushers   ● Rota ● Setlist
Thu 8   19:30        Band rehearsal · Studio      Music                    ● Setup
Mon 26               Bank holiday                 (holiday)
```

**Calendar tab, revised after owner UX review (2026-12-14):** show things from the module itself, not who can see them.
- Each agenda entry is a **card with its modules' content inline**: the viewer's team's Rota (roles → people with notes), then the team's text modules in settings order, then modules shared from other teams.
- Modules are headed by **name only**. There are **no team badges and no module markers** on the agenda. *(My call: a shared module shows its name without its source team.)*
- The **viewer's own name is highlighted** in rota content.
- Long text is **clamped to a few lines with "Show more"**. An entry with no content shows one compact line. Holidays are one compact line.
- The **pop-up stays for editing** (Portal Admins) and full details. Reading doesn't need it.
- Content for the page of entries is **batch-loaded**: a constant number of queries per page, not per entry.

```
Sun 4 Jan · 10:30–12:30 · Sunday Service · Main hall
  Rota     Song Leader Jane · Back ups Louis, Stephen, John · Bass Joseph, Mary
           Acoustic G James (support back up) · Piano Peter, Matthew, Henry (supervising keys)
  Setlist  Revival – original key ▸ · O come to the altar – D ▸ · I speak Jesus – E ▸
Thu 8 Jan · 19:30 · Band rehearsal · Studio      (nothing added yet)
```

**Calendar settings tab:**
- A list of modules: drag to reorder, rename, delete (with a confirm that names the content lost), and **Add module** (Text).
- Each row has a full-width name field with a small **(Private)** or **(Shared)** pill next to it (Shared lists the teams in its tooltip). Clicking the pill opens a dropdown of the other active sections to tick; Esc or clicking away closes it.
- The Rota module is created automatically with the section. It can be renamed, reordered and shared, but not deleted, and there's only one per section. It covers **all** the section's rotas.

**Portal Calendar page (Manage calendar holders only):** a top-nav **Calendar** item listing all entries.
- Create and edit entries and series: date, times, title, venue, type and linked teams.
- **Edit this one / this and following** for series entries.

**Rota builder:**
- The Dates step's month calendar now shows the **section's entries**. Clicking one adds it to or removes it from the rota.
- **New entry** creates a team entry (owned by and linked to the section) and adds it.
- The repeat-pattern helper becomes **"Add all entries in a series"**, plus **"New repeating team entry"**, which creates a series and adds its entries.
- Adding a series is a one-off: entries the top-up creates later don't join the rota automatically. The manager adds them again when planning the next period. *(My call.)*
- Date label and notes editing are removed from the rota. The title lives on the entry, and notes go in text modules.
- Availability, the build grid, stats, publish, emails and the share page are unchanged, except that they read the date and title from the entry.

### Series (recurring entries)

- Rules are **weekly** (every N weeks on a weekday) and **monthly** (the nth or last weekday, e.g. first Sunday).
- Entries are **created as real rows** up to 12 months ahead. A daily scheduled command tops series up.
- Editing a series entry offers **this one** or **this and following**. "This and following" updates future entries that haven't been individually edited, and splits the series at that date.
- Deleting a series deletes its future entries; past entries stay.

### Changes to entries and rotas

- **Moving or retitling an entry** that a published rota covers counts as a rota change. The Publisher's diff reads the entry's date and title, so it appears under **Publish changes**, and the affected people are emailed as today.
- **Deleting an entry** removes its `rota_dates` rows (cascading their availability and assignments). The published snapshot keeps its rows until the next publish, which then reports them as removed to the people affected. This is the same as removing a date today.
- **Unlinking a team** from an entry: that team's rota dates on the entry are removed (as above) and its text-module content on that entry is deleted, after a confirm that says so.
- Past entries are read-only for everyone except `Manage:Calendar` holders (to fix history), matching the rota's "past dates can't change" rule.

### Admin panel

- **Admin → Portal → Calendar**: a Filament resource over entries and series (list, filters by team, type and date; create and edit with linked teams).
- It is gated by `Manage:Calendar` via a policy.
- No module or text editing in admin for now. That stays in the portal.

### Security

- Text-module HTML goes through `Str::sanitizeHtml` on save **and** on output.
- Only `http`, `https` and `mailto` links are allowed, opening with `target="_blank" rel="noopener noreferrer"`.
- Bare URLs are auto-linked on output.
- Livewire ids (entry, module, section) are re-resolved through `CalendarDirectory` on every action. A tampered id gets a 404.

## Tests (high level)

- The Gherkin scenarios in #79, one feature test each.
- Visibility: own modules only, shared modules only on linked entries, one-directional sharing, holidays for everyone, unlinked entries hidden, non-members 404, ViewAll read-only.
- Permissions: central versus team entries, Calendar settings for admins only, `Manage:Calendar` in portal and admin, super_admin has it.
- Rota refactor: the existing rota tests pass after being adapted to entries; moving an entry shows up in Publish changes; deleting an entry is reported on the next publish; two entries on one day in one rota.
- Series: weekly and monthly-nth generation, the 12-month horizon and top-up, this-one versus this-and-following, and deletion.
- Text: sanitising, allowed links, auto-linking, escaping.
- People: add without an account, invite later keeps history, email match links rather than duplicates, non-account people in pickers and on the calendar, non-account people are never notified, only account holders can be Portal Admins.
- Assignment notes: set and edit in the grid, shown escaped everywhere the rota is shown, and a note change emails only that person on Publish changes.
- Availability mode: unavailable-only shows two choices, Not set counts as available in the picker and stats, and switching mode keeps the data.
- Public rota: the picker lists non-account people only; availability saves with `source = public_link`; the published view only; a revoked token 404s; no account holders, emails or phones leak; rate limit.
- PostgreSQL: run the migrations and the calendar and rota folders on a throwaway database.

## Left to the builder

- The exact markup and styling of the agenda, month view, pop-up and settings list (use the `portal.css` patterns).
- Which rich-editor component to use (Filament `RichEditor` with a trimmed toolbar is the default).
- How the agenda pages or limits long ranges.
- Index choices beyond the unique keys above.

## Later

- A structured **Setlist** module type (songs, keys, order, links), with its own table under the module contract.
- A personal "my calendar" across all my teams, `.ics` feeds, and an API built on the module contract's data shape.
- A managed venue list, and holidays affecting rota suggestions.
- ChurchSuite sync of events and rotas.
