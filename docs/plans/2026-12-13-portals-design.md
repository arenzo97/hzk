# Portals: design

## Intent

Today only editors use the application, through the Filament admin panel at `admin.<domain>`. **Portals** open it up to everyone else in the organisation: members of groups and ministries sign in at `portal.<domain>` and see a space for each group they belong to.

Portals is a large feature that arrives in stages. This document covers:

1. **The overall shape** that every later stage builds on (the roadmap, the roles and the architecture).
2. **Release 1, the foundation**: the portal itself, sections and membership, the lockdown of the admin panel, and one fully built section, **Support** (Feedback and FAQ).

App links, the forum and the rota each get their own design document when their turn comes.

## Terms

| Term | Meaning |
|---|---|
| **HZK Admin** | Someone with a role in the admin panel (today's Filament Shield roles). Manages the website and, now, the portal's sections. |
| **Portal user** | Anyone who can sign in to `portal.<domain>`. |
| **Section** | A space in the portal for one group or ministry (for example "Worship team" or "Youth"). Created by HZK Admins. |
| **Member** | A portal user who belongs to a section and can see it. |
| **Portal Admin** | A member with the admin role *in one section*. Can invite and manage that section's members. This role is per section: someone can be a Portal Admin of Youth and an ordinary member of Worship. |

HZK Admin and Portal Admin are independent. One person can hold both, either or neither.

## Roadmap

| Stage | What | Status |
|---|---|---|
| 1 | **Foundation**: portal panel, sections, membership and invites, admin lockdown, Support section (Feedback and FAQ). Other sections show an "under construction" placeholder. | This document |
| 2 | **App links**: per-section links that sign members into the applications they're allowed to use. | Later, own design |
| 3 | **Forum**: threads, posts and comments. | Later, own design |
| 4 | **Availability and rota**: the main selling point. Members give availability, Portal Admins build the rota, and it can be shared publicly. | Later. Planned in [2026-12-13-portals-rota-design.md](2026-12-13-portals-rota-design.md) |

## Goals (release 1)

- Portal users sign in at `portal.<domain>` and see only the sections they belong to, plus Support.
- HZK Admins create sections and appoint Portal Admins from a new **Portal** group in the admin panel.
- Portal Admins invite and manage members of their own sections from inside the portal.
- **Portal-only users can never reach the admin panel.**
- Support works end to end: feedback sent from the portal shows up in admin, and FAQ topics written in admin show up in the portal.
- The portal feels like part of the organisation's website, not like the admin panel.

## Non-goals (release 1)

- App links, forum and rota (only the placeholder for sections).
- Self sign-up. Every portal account starts with an invite.
- Single sign-on between admin and portal. They keep separate sessions.
- A subdomain per section, or several portal hosts.
- Email alerts when feedback arrives.
- Using the portal through the public Astro site or its API.

## Anti-goals

- Anyone gaining admin access by being a portal user. This includes Microsoft 365 sign-in creating an admin-capable account, and Shield's `panel_user` role being handed out automatically.
- A member seeing, or learning that there exists, a section they don't belong to. **Sections are never public.** (Public pages come later from individual features; see "Public sharing".)
- A Portal Admin being able to touch a section they don't administer, or to make someone an HZK Admin.
- The portal looking like the admin panel with a different colour.

## Constraints (from the code today)

- **Every signed-in user can open the admin panel.** `User::canAccessPanel()` returns `true` (`backend/app/Models/User.php`). Shield only decides what they can do once inside.
- **Shield's `panel_user` role is enabled** (`config/filament-shield.php`). Check whether Shield assigns it to new users automatically. Portal-only users must not get it.
- **Microsoft 365 sign-in can create accounts** with a default role (`SignInAccounts::create`). On the portal it must only sign in existing (invited) users.
- **No wildcard DNS or certificate.** Every hostname needs its own DNS record and has to be added to the Let's Encrypt `-d` list (`docs/aws/domain-and-wildcards.md`). nginx sends `admin.` to Laravel and everything else under `*.<domain>` to Astro (`backend/docker/nginx/templates*/default.conf.template`). So the portal host is set at deployment, not from the admin panel.
- **Sessions are host-only** (`SESSION_DOMAIN=null`), so signing in on `admin.` doesn't sign you in on `portal.`. That's what we want.
- Stack: Laravel 12, Filament 4, Shield (spatie/laravel-permission), Pest, PostgreSQL, one EC2 host running Docker Compose. Tests run in Docker (`docker compose exec -T backend`).

## Approaches considered

| | Approach | Trade-off |
|---|---|---|
| **A (chosen)** | **Same Laravel app and database, with a second Filament panel** on `portal.<domain>` | Reuses users, roles, Microsoft 365 sign-in, branding, mail templates and the test setup. Its own login, navigation, theme and access rule. Needs work to feel different from admin. |
| B | Same app and database, with the portal UI in Astro on a new authenticated API | Matches the public site and suits a reading-heavy forum. But it needs login, sessions and an authenticated API built from scratch (today's API is public and read-only). Still possible later for the forum, on top of A. |
| C | A separate application with its own database | Fully isolated, but needs user sync or single sign-on between the apps, settings and branding pulled over an API, and a second deployment and test suite. Only worth it if the portal were sold without the website, which isn't the plan. |

**Chosen: A**, with portal code kept self-contained (`App\Portal\…`, `app/Filament/Portal/…`, `portal_*` tables) so the forum can move to approach B later if Filament doesn't suit it.

**Sections as Filament tenants?** Considered and not chosen as the main model. The user's model is "you see every section you belong to, side by side", not "pick one tenant and work inside it". Sections are ordinary records, and membership is checked by policies. The builder can still use Filament features that help (see "Left to the builder").

## Design

### Hosts and routing

- A new env setting, **`PORTAL_HOST_PREFIX`**, defaults to `portal`. The portal lives at `${PORTAL_HOST_PREFIX}.${APP_DOMAIN}`.
- New `PortalPanelProvider`: `->id('portal')`, `->domain(...)` set to the portal host, `->path('')`. The admin panel gets `->domain('admin.' . APP_DOMAIN)`, so each panel only answers on its own host.
- nginx (all three templates: dev, https, prod) adds the portal host to the Laravel `server_name`, next to `admin.${APP_DOMAIN}`. The comments explain that the exact name beats the `*.` wildcard.
- Deployment docs (`docs/aws/domain-and-wildcards.md`, `docs/aws/upgrade.md`): add the DNS record and the extra `-d` on the certificate. Local dev: add `portal.hzk.test` to the hosts file and the local certs.
- The Microsoft 365 integration page and README list the portal's redirect URI next to the admin ones, so it can be added to the Entra app registration.

### Who can enter which panel

`User::canAccessPanel(Panel $panel)` becomes:

- **`admin`**: the user has **at least one Shield role** (any role, including `super_admin`). Portal-only users have no roles, so they're refused.
- **`portal`**: the user belongs to at least one **active** section, or holds the **`ViewAll:PortalSection`** permission (see "Viewing every section"). There's no separate "active user" flag: to remove someone, remove their memberships or delete the account. Support needs no membership, but a user who belongs to nothing and lacks that permission has no reason to be there. This includes HZK Admins: having an admin role doesn't by itself open the portal. They're refused with a friendly message, not shown an empty portal.

**Existing users with no role (deploy safety, builder's call):** today the Users form doesn't require a role, so role-less editors may already exist. Before deploying release 1, list users with no Shield role in production and give the real editors a role. Otherwise they lose admin access. From now on the admin **Users** form requires at least one role. Portal-only accounts are only created through section invites.

Tests first, covering: a portal-only user is refused by admin, a role holder gets into admin, a member gets into the portal, a user with no sections is refused by the portal, and Microsoft sign-in on the portal never creates an account.

Shield's `panel_user`: make sure it isn't assigned automatically to invited portal users. If it is, either turn that off, or exclude `panel_user` from the "has a Shield role" rule above. The builder picks after checking how Shield behaves. The tests above decide.

### Data

`portal_sections`
- `id`, `name`, `slug` (unique, used in URLs), `description` (nullable), `icon` (nullable Heroicon, reusing the existing `Heroicon` rule and picker), `sort` (unsigned int), `is_active` (boolean, default true), timestamps.
- An inactive section is hidden from members but keeps its memberships.

`portal_section_user` (membership)
- `portal_section_id`, `user_id`, `role` (string: `member` | `admin`), `invited_by` (nullable user id), timestamps. Unique on (`portal_section_id`, `user_id`). Cascades when a section or user is deleted.
- Model `PortalSection` with `members()` (`belongsToMany` with pivot `role`), and `User::portalSections()`.

`portal_feedback`
- `id`, `user_id` (nullable on delete), `subject` (string, max 150), `message` (text, max 5000), `status` (string: `new` | `resolved`, default `new`), `resolved_at` (nullable), `resolved_by` (nullable user id), timestamps.

`portal_faq_topics`
- `id`, `title`, `body` (Markdown text), `sort`, `is_published` (boolean, default true), timestamps.

### Permissions

**Admin side: Shield permissions**, like every other resource. Three new resources (below) get the usual generated permissions (`ViewAny:PortalSection`, `Create:…` and so on), so HZK Admin roles decide who can manage the portal. Only `super_admin` gets them by default.

**Portal side: Laravel policies based on membership.**

`PortalSectionPolicy` (used in the portal panel):
- `view`: the user is a member (any role) and the section is active.
- `manageMembers`: the user's role in that section is `admin`.

HZK Admins get nothing extra in the portal from their admin role. They manage members from the admin panel. This keeps the two roles distinct.

#### Viewing every section (decided by the owner)

A new custom Shield permission, **`ViewAll:PortalSection`** (registered through Shield's custom permissions so it can be granted to any role), lets **only certain people** see every section in the portal:
- `PortalSectionPolicy::view` also passes for holders, for active and inactive sections. Inactive ones are labelled "Inactive".
- **Read-only**: it never grants `manageMembers`. A holder can manage a section's members only if they're its Portal Admin.
- Navigation and Home list all sections for holders. Sections the holder isn't a member of are marked (for example "Viewing").
- Not granted to any role by default except `super_admin`. A user without it who isn't a member still gets a 404.

#### Managing members of every section (decided by the owner, for support)

A second custom Shield permission, **`ManageAllMembers:PortalSection`**, lets its holders manage the members of **every** section from the portal: invite, change role, remove, and resend invites. It helps with support.
- `super_admin` has it automatically. Other roles get it only when granted.
- It includes visibility: holders can open every section, as with `ViewAll:PortalSection`, and it lets them into the portal.
- `ViewAll:PortalSection` on its own stays read-only.
- The last-admin protection applies to holders as it does to HZK Admins in admin. Holders act with `asHzkAdmin: true`, so they may remove or demote a section's last Portal Admin.

Later stages (app links, forum, rota) add their own abilities to this policy or their own policies, using the same rule: what you can do depends on your role in the section.

### Admin panel: a new "Portal" navigation group

1. **Sections** (`PortalSectionResource`)
   - List: name, member count, Portal Admins, active.
   - Form: name, slug, description, icon, active, sort (drag to reorder).
   - Relation manager **Members**: add an existing user or invite by email, set the role (member or admin), remove. HZK Admins appoint Portal Admins here.
2. **Feedback** (`PortalFeedbackResource`)
   - List: subject, sender, date, status. Filter by status, newest first, and a badge on the navigation item with the count of `new`.
   - View: the full message, and a **Mark resolved** / **Reopen** action that records who resolved it and when.
   - Read-only otherwise: HZK Admins can't edit what a member wrote. Delete is allowed (with permission) for spam.
3. **FAQ topics** (`PortalFaqTopicResource`)
   - Form: title, body (Markdown editor), published, sort (drag to reorder). The preview uses the same Markdown rendering as the portal.

### Portal panel

**Navigation and layout**
- Top navigation (`->topNavigation()`), not admin's sidebar.
- Items: **Home**, then one item per section the user belongs to (by `sort`, using the section's icon), then **Support** last.
- Each section's item shows a small "Admin" badge where the user is a Portal Admin.

**Home (dashboard)**
- "Welcome, {first name}" and a card for each of the user's sections (name, description, icon), plus a card for Support.

**Section page** (`/sections/{slug}`)
- Authorised with `PortalSectionPolicy::view`. A non-member gets a **404, not a 403**, so they can't tell the section exists.
- Body: the section's name and description, then a placeholder: **"This application is under construction."** Later stages replace the placeholder.
- A **Members** tab or page, visible when `manageMembers` passes:
  - A list of members with their role and date joined.
  - **Invite**: enter an email address (and a name if they're new). An existing user is added straight away and gets a "you've been added to {section}" email. A new user gets an account (no password, no Shield role) and an invite email with a link to set their password.
  - **Invite links last 7 days** (builder's call): a dedicated password broker (`invites`) with a 7-day expiry, separate from the normal reset broker. Members who have never signed in (`last_login_at` null and no password) show as **Invited**. Portal Admins (in the portal) and HZK Admins (in admin) get a **Resend invite** action, which issues a fresh link.
  - **Change role** (member ↔ admin) and **Remove**. A Portal Admin can't remove themselves or demote themselves if they're the last admin of the section. Only HZK Admins can do that, from admin.
  - A Portal Admin can never grant Shield roles. The invite only ever creates portal-only accounts.

**Support** (`/support`, available to every portal user)
- Two tabs:
  - **Feedback**: a form with subject and message. On send: save a `portal_feedback` row against the user, show a "Thanks, we've received your feedback" notification, and clear the form. Rate-limited (for example 5 per hour per user) to keep spam down.
  - **FAQ**: published topics in `sort` order, as expanding panels (title, then the rendered body). Markdown is rendered with HTML escaped, like the integration instructions (`SignInForm::markdown`), so FAQ bodies can't inject HTML.

### Signing in to the portal

- The same login options as admin: Microsoft 365 when it's set up and turned on, and password (the "Try another way" form).
- **Microsoft 365 on the portal only signs in existing users** matched by email. It never registers anyone, whatever the integration's "create accounts on first sign-in" setting (that setting stays for admin).
- **Password reset** is enabled on the portal (invited users set their password through it).
- **Profile** page: name, password and linked Microsoft account (reuse the admin profile page where possible).

### Emails

Two new editable mailables, with templates in `MailTemplate` like the welcome email:
- **Portal invite** (new account): placeholders `{{ first_name }}`, `{{ section_name }}`, `{{ invited_by }}`, `{{ portal_url }}` and a set-password link.
- **Added to a section** (existing account): `{{ first_name }}`, `{{ section_name }}`, `{{ portal_url }}`.

Editing these templates sits under **Portal** in the admin panel (as a settings tab or page, following how "User settings" edits the welcome email). They're queued like the welcome email.

**Always on** (builder's call): unlike the welcome email, the portal emails have no on/off switch. Admins can change the subject and body only. Without the invite email a new member could never set a password.

### Look and feel

The goal: it should feel like the organisation's website, not like admin.

- **Brand**: the site name, logo and favicon from Site settings (the plain favicon, without admin's gear badge).
- **Colours**: the primary colour comes from Site settings' accent colours (light and dark), with fallbacks to `SiteSetting::DEFAULT_ACCENT_COLOR(_DARK)`. Admin stays Amber.
- **Type**: the website's heading font (Playfair Display, as in the frontend) for headings.
- **Layout**: top navigation, wider content, and cards on the home page instead of admin's widgets. A custom Filament theme for the portal panel (its own Vite entry, `resources/css/filament/portal/theme.css`).
- The login page uses the same brand and colours, so the first thing a member sees is clearly the organisation, not "an admin panel".

*This is the builder's starting point, chosen without mockups.* Show the owner a screenshot of the home and Support pages before polishing.

### First FAQ topics (seeded)

These are written generically. HZK Admins can edit or replace them. They're seeded only when the table is empty (a seeder plus a migration or command that's safe to run in production), so the admins' edits are never overwritten.

1. **What is the portal?**
   ```md
   The portal is where members of our groups and ministries find what they need in one place.

   Each group you belong to has its own **section**. What's inside a section depends on the group: tools, links and, over time, schedules and discussions.
   ```
2. **Why can't I see a section?**
   ```md
   You only see the sections of groups you belong to.

   If you think you should be in a group, ask its **Portal Admin** (the group's leader or coordinator) to invite you, or send us a message from the **Feedback** tab.
   ```
3. **What does "This application is under construction" mean?**
   ```md
   We're building the portal in stages. A section that shows this message exists and you're a member of it, but its tools aren't ready yet.

   You don't need to do anything. It will fill in as new features arrive.
   ```
4. **How do I sign in?**
   ```md
   Go to the portal's address and sign in with the account you were invited with.

   - If your organisation uses **Microsoft 365**, use the Microsoft button.
   - Otherwise choose **Try another way** and sign in with your email and password.

   Forgotten your password? Use **Forgot password?** on the sign-in page and we'll email you a link.
   ```
5. **I was invited but never got an email**
   ```md
   Check your spam or junk folder for an email from us.

   If it isn't there, ask the person who invited you to check the email address they used, or send us a message from the **Feedback** tab.
   ```
6. **What is a Portal Admin?**
   ```md
   Each section has one or more **Portal Admins**, usually the group's leader or coordinator.

   Portal Admins can invite new members, remove members and make other members Portal Admins **for their own section only**. Sections where you're a Portal Admin are marked **Admin** in the menu.
   ```
7. **How do I invite someone to my section? (Portal Admins)**
   ```md
   1. Open your section and go to **Members**.
   2. Choose **Invite** and enter their email address (and name, if they're new).
   3. They'll get an email. New people get a link to set a password.

   If they already have an account, they'll see your section the next time they sign in.
   ```
8. **Who can see my details?**
   ```md
   Your name and email are visible to the Portal Admins of the sections you belong to, and to the website's administrators.

   We only use your details to run the portal. If you'd like your account removed, send us a message from the **Feedback** tab.
   ```
9. **How do I send feedback or report a problem?**
   ```md
   Use the **Feedback** tab on this page. Tell us what you were doing and what went wrong, or what you'd like to see.

   Every message goes to the administrators, who read them all.
   ```

### Data ownership and external systems (foundation only)

Portal data may later come from, or be synced to, an external church management system. ChurchSuite is the first one in mind. Release 1 builds **no** integration, but follows one rule so it can be added later without rework:

- **Portal code reads and writes portal data through service classes** (for example `App\Portal\Sections\SectionMembers`, `App\Portal\Support\FeedbackInbox`), not through Eloquent calls inside Filament pages, resources or Livewire components. Later, an "owner" switch changes one service, not every screen.

The plan for later (not built in release 1):

- **Our tables always hold the data.** An external system is an optional connection on top. Our copy is also the backup: turning the connection off never loses data, and the portal keeps working from our tables.
- **Each kind of data (people, groups, availability, rotas…) has exactly one owner at a time**: *ours* or *the external system*. Writes go to the owner. The other side is updated by sync. This stops the two systems fighting over the same change.
- **Links to external records** live in a separate mapping table added with the integration (for example `external_links`: model type and id, provider, external id, last synced, status). It's purely additive, so release 1's tables don't change.
- **The integration declares what it can do** per kind of data (read, write, or both), following the existing contracts in `app/Integrations/Contracts`. Ownership can only move to the external system for data it can write.

The three scenarios:

1. **No external system.** Everything is ours. Nothing else happens.
2. **External system from the start.** Data it can read and write, it owns: we keep a copy refreshed by scheduled sync. Data it can only read (for example ChurchSuite rotas today), we show read-only, built in the external system. Data it can't hold at all stays ours.
3. **Ours first, external system later.** Turning the connection on runs a one-off **initial sync**:
   - Match existing records (people by email).
   - Store the links.
   - Push our records where the external system accepts writes.
   - List what couldn't be matched or pushed for an HZK Admin to review.

   Ownership then moves per kind of data, but only where the external system can write. Everything else stays ours.

**ChurchSuite API today** (checked 2026-12-13 against its GitHub README and release notes; recheck when the integration is designed):
- API v1 is deprecated and switches off on 1 Aug 2027, so we use v2.
- Rotas, rota dates and servings: read-only (2.115.2).
- Rota unavailability: read, add and delete (2.104.0). There's no "available" status, only unavailability.
- Contacts: readable. Writing and small groups weren't confirmed.
- No webhooks found, so sync is scheduled polling.
- API access may need the full-suite plan (unconfirmed).

### Tests (Pest, TDD)

Write tests first. As a minimum:
- Panel access rules (see "Who can enter which panel").
- Microsoft sign-in on the portal never registers a user, and never assigns a role.
- `PortalSectionPolicy`: view and manageMembers for member, Portal Admin, non-member, inactive section and a `ViewAll:PortalSection` holder (sees all and can't manage members). A non-member without the permission gets a 404. An HZK Admin with neither membership nor the permission is refused by the portal.
- Invite: a new email creates a role-less user and sends the invite email. The link works for 7 days and resending issues a fresh one. An existing email adds them and sends the "added" email. A duplicate is rejected. A Portal Admin can't invite into another section, and can't remove or demote the last admin.
- Feedback: saved against the user and rate-limited. Admin list, filtering and resolve/reopen, with Shield permissions enforced.
- FAQ: only published topics show, in order. Markdown is rendered and HTML is escaped.
- The admin panel isn't reachable on the portal host, and the other way round.

## Notes for later stages (not designed here)

- **App links**: "signs them into applications that are allowed". Two very different things could be meant:
  - (a) links to apps that already accept the organisation's Microsoft 365 sign-in. Simple.
  - (b) Hezekiah *itself* acting as the sign-in provider for other apps (OAuth/OIDC, for example Laravel Passport). A large project.
  
  Decide in its own design.
- **Forum**: may suit a non-Filament UI (approach B: Astro with a signed-in API). Keep portal data access in services or models, not tied to Filament pages, so this stays possible.
- **Public sharing (decided by the owner)**: sections are never public. Instead, individual features will offer their own share action that creates a **public page for one thing**: for example "Share public rota" or "Share public availability". The link works without signing in, so members can send it out easily. The design is left to the first feature that needs it (likely the rota). Expect a shared mechanism there, such as a random, revocable token per shared item, a read-only page in the portal's theme, and `noindex`, so later features reuse it rather than each building their own.
- **Availability and rota**: planned in [2026-12-13-portals-rota-design.md](2026-12-13-portals-rota-design.md). Storage follows "Data ownership and external systems" above.

## Left to the builder

- Exact class, route and file names, within the `Portal` namespacing above.
- Whether the Members screen in the portal is a tab on the section page or a page of its own.
- Whether to use any of Filament's tenancy helpers internally, as long as members see all their sections side by side and policies stay the source of truth.
- The exact rate limit on feedback.
- How to package the portal theme (a Filament custom theme is expected).
- How the "Admin" marker appears in navigation.
