# Portals: availability and rota (planning)

> **Status: planning only. Not being built yet.** This records how the rota is meant to work, so that portal release 1 ([2026-12-13-portals-design.md](2026-12-13-portals-design.md)) lays the right foundations. It gets a full design, with open questions answered, before it's built.

## Why

Today rotas are put together ad hoc in group chats. That causes three problems:
- People who missed a message don't know they're on, or that something changed.
- Last-minute changes cause clashes because there's no single up-to-date version.
- An admin has to be available to sort out every change.

**Goal:** one place everyone trusts for who's on when, which is easy for the person building the rota and easy to share.

## How it works

The rota belongs to a **section**. It's built by that section's **Portal Admins** from that section's **members**.

### 1. Availability (optional)

- The Portal Admin chooses the **dates** that need filling, for example the Sundays in January.
- Each member answers, for each date: **Not assigned** (the default, meaning not answered yet), **Available** or **Unavailable**.
- Members can change their answers. The Portal Admin sees everyone's answers in a grid.

### 2. Making the rota

- The Portal Admin assigns members to dates. Availability helps them choose: the picker shows each member's answer, and Unavailable members are clearly marked (still selectable, with a warning).
- **Every change saves as it's made.** There's no Save button.
- When it's ready, the Portal Admin can **share it publicly** with a link that needs no sign-in, or leave it members-only.

```
Sunday rota · Worship team                       [Share publicly]
            │ 7 Dec      │ 14 Dec       │ 21 Dec
Ana         │ ✓ assigned │ ✗ unavailable│ – not set
Ben         │ ✓ available│ ✓ assigned   │ ✓ available
```

## Decided so far

- A rota belongs to **one section**. It's built by that section's Portal Admins, and the people on it are that section's members.
- Availability is optional, and has three states: Not assigned (default), Available, Unavailable.
- **Autosave** while building.
- **Public sharing is per feature and per item** ("share public rota", "share public availability"). Sections themselves are never public. The rota stage designs the shared mechanism (a random, revocable link per shared item, a read-only page in the portal theme, `noindex`) for later features to reuse.
- **Roles are optional (owner, 2026-12-13).** A rota can define roles (for example "Keys", "Sound") or none at all, in which case a date just has people.
- **Member tags help with picking (owner, 2026-12-13).** Members can carry extra information, such as tags like "keys", "vocals" or "sound", which the Portal Admin uses to filter who fits a role when building the rota. *Proposed (to confirm):*
  - Tags live on the **section membership**, so a person's tags in Worship are separate from their tags in Youth.
  - **Portal Admins** set them, and HZK Admins can set them in admin.
  - A role can name the tags it suggests ("Keys" → `keys`). The picker shows matching members first, but anyone can still be picked.
- **"Can't make it" is out of the MVP (owner, 2026-12-13).** No swaps, drop-outs or requests in the first version. Portal Admins fix the rota themselves.
- **Notifications (owner):** email, if the member has an address, plus a shareable link to the rota. *(Whether this is automatic or sent by the admin is still to confirm.)*
- **Two admins editing at once (owner):** **polling first, Reverb later.** The rota grid refreshes every few seconds via Livewire polling, and the last change to a cell wins. Websockets (Laravel Reverb) can come later if near-instant sync matters.
- **Draft and published (from the owner's public-share answer):** a rota is a draft until published. The public link shows **all available information** of the published rota (dates, roles, names, notes) and updates live after later edits.
- **Public availability (owner):** "barebones read-only … for now". *(Exact meaning still to confirm.)*
- **Dates (owner):** the Portal Admin picks rota dates on a **large month calendar**, clicking a day to add or remove it, plus a repeating-pattern helper ("every Sunday, 4 Jan to 29 Mar"). The rota stores its own dates and doesn't use the website's Events.
- **Availability view (owner):** members give their availability on the **same large calendar**. Each rota date shows their answer (Not assigned, Available or Unavailable) and they click to change it.
- **Everyone on a rota has a portal account.** People without an account can only view public share links. They can't be assigned, give availability or sign in to see anything else. Release 1's invite-only account model therefore needs no change.
- **Data ownership** follows the main doc's "Data ownership and external systems": our tables always hold the data, and ChurchSuite can be connected later.

## Likely shape (not final)

| Concept | Holds |
|---|---|
| **Rota** | Section, name (for example "Sunday worship"), optional description, public-share state |
| **Rota date** | Rota, date (and possibly a time or label, for example "Morning service") |
| **Role** *(if roles are kept; see the open questions)* | Rota (or section), name (for example "Keys"), sort |
| **Availability** | Rota date, member, status (available or unavailable; no row means not assigned) |
| **Assignment** | Rota date, member, optional role |
| **Public share** | Shared item, random token, created by, revoked at |

## ChurchSuite

These are the three scenarios from the main doc, applied to the rota. The API state was checked 2026-12-13.

| Scenario | Availability | Rota |
|---|---|---|
| **No ChurchSuite** | Ours | Ours |
| **ChurchSuite from the start** | Saved here. **Unavailable** is pushed to ChurchSuite's rota unavailability (its API only knows unavailability) | ChurchSuite's API can only read rotas, dates and servings. Rotas are built in ChurchSuite and shown read-only here until it accepts writes |
| **Ours, then ChurchSuite** | Existing future Unavailable answers are pushed during the initial sync | Stays ours until ChurchSuite accepts writes. Then the initial sync pushes them and ChurchSuite becomes the owner |

How our concepts map to ChurchSuite: Rota → rota, Rota date → rota date, Assignment → serving.

## What release 1 must leave room for

- **Section membership with a Portal Admin role.** Release 1 builds this. The rota uses it unchanged.
- **Portal data goes through service classes**, so rota storage can switch owner later.
- **Nothing rota-specific in release 1's tables.** The rota tables, the public-share table and the external links table are all added later.

## Open questions (to answer before the full design)

3. **Notifications.** Who is told when they're assigned, when the rota changes, or when someone drops out? By email or in the portal? Reminders before the date? A: email if available + shareable link
4. **Several Portal Admins editing at once.** With autosave, does the last change win, or does each cell lock while someone is editing it? A: Is it possible to use websockets to sync changes?
5. **Public share contents.** Names only, or roles too? Should it update live as the rota changes, or be a snapshot? A: all info thats available, update live changes once published
6. **Public availability.** What would a public availability page show, and to whom? A: barebones readonly of selected public pages for now
7. **Dates.** Do Portal Admins pick dates one by one, use a repeating pattern ("every Sunday"), or both? Can use add event to calendar or repeating pattern
