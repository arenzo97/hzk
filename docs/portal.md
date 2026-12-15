# Members' portal

The members' portal is a second Filament panel served at `portal.<domain>`. It shares the app, database and users with the admin panel but has its own login, branding and sessions.

| Setting | Where | What it does |
|---|---|---|
| `PORTAL_HOST_PREFIX` | root `.env` (default `portal`) | Host prefix of the portal. Compose builds the backend's `PORTAL_URL` as `<scheme>://<prefix>.<APP_DOMAIN>`, and the nginx templates add that host to the Laravel server block |
| `SESSION_DOMAIN` | `backend/.env` | Leave unset (null) so cookies are host-only and admin and portal sessions stay separate |

The admin panel answers only on the host of `APP_URL`, and the portal only on the portal host.

**Accounts are invite-only.** Portal Admins invite people from their section's Members screen; admins with the right permission can do the same from **Admin → Portal → Sections → Members**. Invite links last 7 days, and **Resend invite** issues a new one. The two portal emails (invite, and added to a section) are edited at **Admin → Portal → Email settings** and can't be switched off. **Admin → Portal** also has the **Feedback** inbox (resolve or reopen) and **FAQ topics** (Markdown); nine starter topics are added by a migration only when the table is empty.

**People.** Section members are *people*: some have an account, some do not. Portal Admins add people without an account (name, optional email and phone) from the section's Members screen, and they appear in rota pickers and on the calendar like anyone else. People without an account are never notified: no email and no bell. They give availability through the rota's public link instead.

**Rotas.** Section managers build rotas in the portal (calendar entries, roles, who is assigned), can ask members for their availability, and publish a snapshot that members see on the rota page. Publishing, publishing changes and unpublishing are silent by default; the "and notify" options in the publish menu email the account holders assigned to future dates (for changes, only the people added or removed). Managers can also email section account holders a request for their availability. A manager can send an announcement on a published rota: it goes straight away to account holders on the upcoming dates by email and as a portal notification (the bell), and the latest one sent shows on the rota page. Publishing never sends it. A published rota can also have a public share link (`/share/<token>` on the portal host) that shows names, dates and notes without a login and can be regenerated or revoked. Dates are judged against `PORTAL_TIMEZONE` (an IANA name such as `Europe/London`) when deciding what is past and what is upcoming.

- **Public rota.** A rota can have a second, separate link (`/r/<token>` on the portal host). People without an account pick their own name, give their availability and then see the published rota. It is trust-based, not verified, and shows no emails, phone numbers, tags or drafts. It can be regenerated or revoked.
- **Availability mode.** Each rota is either *Available / unavailable* (the default: members answer both ways) or *Unavailable only*, where not answering counts as available.
- **Notes.** A manager can add a short note (up to 80 characters) to an assignment in the cell pop-up, shown as `Name (note)` everywhere the name is shown. Changing a note on a published rota is a pending change for that person only, and only an account holder is emailed about it.

**Website pages in sections.** On a section's edit screen (**Website pages** tab) admins can link live, top-level website pages; members see them as links to the public site on the section page, in the order set there. Links are built from the `SITE_URL` setting, so set it to the public site's address.

**Look.** The logo, favicon and accent colour come from Site settings. Headings use Playfair Display from Bunny Fonts. The styles are plain CSS in `backend/public/css/portal.css`, with no build step.

**New permissions** (grant them to roles on the Roles screen; `super_admin` has everything):

| Permission | Lets a role |
|---|---|
| `ViewAll:PortalSection` | See every section in the portal, read-only |
| `ManageAllMembers:PortalSection` | Manage the members of every section from the portal (for support) |
| the usual permissions for `PortalSection`, `PortalFeedback` and `PortalFaqTopic` | Use those admin resources |
| `View:PortalEmailSettings` | Open Email settings |
| `Manage:CalendarEntry` | Manage shared calendar entries and holidays (see [Calendar](calendar.md)) |

**Before upgrading.** Admin access now requires a Shield role, and the Users form requires one. List the editors who have none, and give each a role first, or they lose access. The old code has no `portal:users-without-role` command, so query the database directly:

```bash
docker compose exec -T db psql -U postgres church -c "select id, email from users where id not in (select model_id from model_has_roles)"
```

After upgrading, re-run `docker compose exec backend php artisan portal:users-without-role` to confirm the list is empty.

**Then, after deploying and migrating,** create the new permissions:

```bash
docker compose exec backend php artisan migrate --force
docker compose exec backend php artisan shield:generate --all --panel=admin --option=permissions
```

The `permissions` option only creates permission rows. Don't use the default option, which would overwrite the app's hand-written policy files. Then grant the new permissions to roles. In production, add the DNS record and certificate name for the portal host first; see [Domain and TLS](aws/domain-and-wildcards.md).
