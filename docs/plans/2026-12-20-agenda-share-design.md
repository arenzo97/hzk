# Share the calendar agenda for chosen dates: design (#88)

## Intent

A Portal Admin or member of a team picks some dates and shares that slice of the team's agenda: entries, the published rota and the shared notes and setlists. The link is a **public, read-only page** that needs no sign-in. A **"Copy as text"** version is ready to paste into Messenger.

Both should lead people into the portal. The page has a clear "Open in the portal" button, and the copied text ends with the link, so a pasted message points at the live page.

## Goals
- Share any date range (up to 3 months) or a single day, from the team's calendar.
- The public page shows exactly what the team sees in its agenda for those dates, and it stays current (published data at each load).
- "Copy as text" produces a plain message that matches the page and ends with the link.
- Links can be revoked. Admins can see and revoke all of their team's links.

## Non-goals
- Subscriptions, `.ics` feeds or a website calendar (that's #81).
- Editing anything from the public page.
- Rolling windows ("always the next 4 weeks"). A link covers fixed dates.

## Anti-goals (a failure even if it works)
- The page leaks anything the team can't see: another team's private module, a draft rota change, emails or availability answers.
- A dead link shows anything other than a plain 404 (revoked, team inactive, creator gone, or expired).
- Account-less people get notified. Sharing sends nothing to anyone.

## Approaches
- **A. Reuse `public_shares`** with a new kind `agenda`, attached to the `PortalSection`, plus nullable `starts_on` and `ends_on` columns. `PublicShares` gets a variant that allows several live links per team. Tokens, revoking, rate limiting and the 404 rule all come from code that's already tested. Trade-off: two columns that only agenda links use. **Chosen by the user.**
- B. A separate `calendar_agenda_shares` table. Its columns are tidier, but it duplicates the token and revoke logic, and it'd be a third kind of public link to secure.

## Decided
- **Public route:** unauthenticated, read-only and rate-limited, like `/r/{token}`, with `noindex`.
- **Content:** the same visibility as the team's agenda (`CalendarDirectory`), resolved **as the team**, not as a person:
  - the team's entries and holidays;
  - the team's own modules and those shared with it;
  - published rota data only;
  - names only, with no "you" highlight.
- **Copy as text:** built from the same data as the page, ends with the link, and is offered in the share pop-up and on the public page.
- **Lead into the portal:** the public page has an "Open in the portal" button, which goes to the team's calendar after sign-in.

## My calls (correct any)
- **Who can share:** members of the team (any portal role), its Portal Admins and **super_admins** (any team; decided by the user). Holders of the `ViewAll` and `Manage:CalendarEntry` permissions alone can't share; they aren't the team.
- **Who can revoke:** the creator can revoke their own links; a Portal Admin of the team, or a super_admin, can revoke any of the team's links.
- **When a link dies:**
  - it's revoked;
  - the team is inactive;
  - the creator can no longer share for that team (they left it, lost super_admin, or their account was deleted);
  - it's **30 days after its last date** (expired), so old links don't pile up.
- **Where to share from:**
  - the calendar's "⋯" menu → **Share agenda**: a pop-up with *This week* / *Next 4 weeks* / *Custom* (default: Next 4 weeks), capped at 3 months;
  - a **Share this day** action in an entry's pop-up.
  - After "Create link", the pop-up shows **Copy link**, **Copy as text** and **Open**.
- **Managing links:** the "⋯" menu has **Shared agenda links**. Members see their own; Portal Admins and super_admins see all of the team's, with dates, creator and Revoke.
- **Address:** `/agenda/{token}`.
- **Text format:** month headings, then per entry:
  - `Sun 04/01/27 · Sunday service · 10:30 · Main hall`: UK day-first shorthand with the weekday (`D dd/mm/yy`, decided by the user), times in 24-hour format;
  - rota lines `Bass: Alex Smith (note)`;
  - text modules as plain text with their URLs;
  - the link at the end.

## Left to the builder
- How the agenda's card partial gets a read-only mode (or a slim copy for the public page).
- The text formatter's exact whitespace, and how rich text turns into plain text with links.
- Rate-limit numbers (match `/r/{token}`).
