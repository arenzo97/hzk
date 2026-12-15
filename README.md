# Project Hezekiah

**A self-hosted website platform for organisations.**

Editors manage everything in a **Filament** admin panel; visitors get a fast **Astro** site rendered on the server, so every change shows up on the next page load with no rebuild.

![PHP 8.4](https://img.shields.io/badge/PHP-8.4-777BB4?logo=php&logoColor=white)
![Laravel 12](https://img.shields.io/badge/Laravel-12-FF2D20?logo=laravel&logoColor=white)
![Filament 4](https://img.shields.io/badge/Filament-4-FDAE4B)
![Astro 7](https://img.shields.io/badge/Astro-7-BC52EE?logo=astro&logoColor=white)
![Tailwind 4](https://img.shields.io/badge/Tailwind-4-06B6D4?logo=tailwindcss&logoColor=white)
![PostgreSQL](https://img.shields.io/badge/PostgreSQL-13-4169E1?logo=postgresql&logoColor=white)
![Docker](https://img.shields.io/badge/Docker_Compose-2496ED?logo=docker&logoColor=white)

---

## Contents

- [What it does](#what-it-does)
- [How it fits together](#how-it-fits-together)
- [Sign in with Microsoft 365](#sign-in-with-microsoft-365)
- [Sending email with Microsoft 365](#sending-email-with-microsoft-365)
- [Facebook posts](#facebook-posts)
- [Quick start (local)](#quick-start-local)
- [Everyday commands](#everyday-commands)
- [Project layout](#project-layout)
- [API](#api)
- [Portal](#portal)
- [Calendar](#calendar)
- [Deployment](#deployment)
- [Roadmap](#roadmap)
- [Contributing](#contributing)
- [Licence](#licence)

---

## What it does

**For editors (admin panel at `admin.<domain>`)**

| Feature | What you can do |
|---|---|
| **Pages** | Create pages of four types (**Basic**, **Feature**, **Media**, **Collection**), pick the homepage, and override the banner per page |
| **Collections** | Publish posts (news, events, articles) under a collection page; drafts stay hidden until published |
| **Featured links** | Add a grid of button links to Feature pages |
| **Files & media** | Upload images, documents, audio and MP4 video (up to 25 MB) and attach them to pages |
| **Redirects** | Short links such as `/join` that point anywhere, with hit counts |
| **Site settings** | Site name, logo, favicon, accent colours (light and dark), homepage subtitle, banner, highlight cards and footer text |
| **Users & roles** | Add editors and control what each role can do (Filament Shield). New users get a welcome email |
| **User settings** | Edit the welcome email (subject, body with placeholders such as `{{ first_name }}`, who else gets a copy) on the **Users → User settings** tab; needs the *ManageSettings* permission under Users |
| **Portal** | Manage the members' portal: sections and their members, member feedback, FAQ topics and the portal emails ([details](#portal)) |
| **Integrations** | Super admins connect external services; today that is Microsoft 365 for sign-in ([setup](#sign-in-with-microsoft-365)) and admin email ([setup](#sending-email-with-microsoft-365)), and Facebook for showing a Page's latest posts ([setup](#facebook-posts)) |

**For members (portal at `portal.<domain>`)**

- Invite-only accounts: a member signs in with an email and password, or with Microsoft 365 if their account exists
- Pages for each section the member belongs to, with a home page that lists them
- Section admins invite and manage the members of their own section
- A support form, and an FAQ written in Markdown
- Branded with the logo, favicon and accent colour from Site settings

**For visitors (the public site at `<domain>`)**

- Server-side rendered pages that are always up to date
- A layout chosen to suit each page type, plus collection listings and post pages
- Light and dark themes driven by the accent colours in Site settings
- Redirects resolved before any page renders

---

## How it fits together

```
   visitors ──► <domain>, www.  ─┐                ┌─► frontend  Astro SSR (node)
                                 ├─►  web (nginx) ─┤        │
   editors  ──► admin.<domain>  ─┤                └─► backend   Laravel + Filament (php-fpm) ──► db  PostgreSQL
   members  ──► portal.<domain> ─┘                         ▲
                                                             └── frontend fetches the API server-side at http://web/api

                                                    queue   Laravel queue worker (same image as backend) ──► db
```

One nginx routes by hostname: the public domain goes to Astro, while `admin.` and `portal.` go to Laravel (two separate Filament panels). Locally the domain is `hzk.test`; in production it's your own domain. The only difference between the two is `APP_DOMAIN` and TLS.

The `queue` container runs `php artisan queue:work` and sends queued jobs, such as the welcome email for new users. It shares the backend's image, code and settings. After changing code or `backend/.env`, run `docker compose exec backend php artisan queue:restart` so it picks the changes up, and use `docker compose logs queue` to see what it sent.

---

## Sign in with Microsoft 365

Editors can sign in with their Microsoft 365 work account instead of a password. Only super admins can configure it. While it is on, the login page shows just the Microsoft 365 button; **Try another way** (`/login/password`) opens the password form, which keeps working for everyone.

1. In Microsoft Entra, register an app. Single-tenant is recommended.
2. Under **Authentication**, add a **Web** platform with all three redirect URIs:

   | Used for | Redirect URI |
   |---|---|
   | Signing in | `https://admin.<domain>/auth/oauth/callback/microsoft` |
   | Linking from a user's profile | `https://admin.<domain>/integrations/microsoft/link/callback` |
   | Signing in to the portal | `https://portal.<domain>/auth/oauth/callback/microsoft` |

3. Under **API permissions**, add the delegated permissions `openid`, `profile`, `email` and `User.Read`.
4. Under **Certificates & secrets**, create a client secret and note its expiry date.
5. In the admin panel, go to **Settings → Integrations → Microsoft 365 → Set up**. The setup wizard shows the redirect URIs to copy, then asks for the client ID, client secret, secret expiry date, tenant ID(s), email domains and the default role for new users. Leave **Turn on now** on to let people sign in straight away.

Once it is set up, the Microsoft 365 card opens its page. Each section (connection, who can sign in, new users) has an **Edit** button for changing just that part; a blank secret keeps the stored one. The page also has **Turn on sign-in** / **Turn off sign-in**, **Run setup again**, the redirect URIs and the number of linked users.

Things to know:

- Personal Microsoft accounts are always refused. Only the tenants you list can sign in.
- Email domains are required when "create accounts on first sign-in" is on and the default role can edit content.
- The client secret is stored encrypted with `APP_KEY`. When you rotate `APP_KEY`, set `APP_PREVIOUS_KEYS` to the old key so the stored secret stays readable; otherwise Microsoft sign-in switches itself off (password login keeps working) until you enter the secret again (Edit on the Connection section of its integration page).
- Enter the secret's expiry date and renew the secret before it lapses. A **Secret expires soon** badge shows within 30 days.
- Users can link or unlink their Microsoft account from their own profile.
- Microsoft sign-in on the portal only signs in accounts that already exist. It never creates accounts or assigns roles.

---

## Sending email with Microsoft 365

The app's emails (password resets, account notices) can go out through Microsoft Graph from a mailbox in your Microsoft 365 organisation. It uses the same app registration as sign-in, has its own on/off switch, and is meant for a handful of admin emails, not bulk mail.

1. Set up [Sign in with Microsoft 365](#sign-in-with-microsoft-365) first (the connection is shared). Sign-in itself can stay off.
2. On the app registration, add the **application** permission Microsoft Graph **Mail.Send** and grant admin consent.
3. Create the sender, ideally a shared mailbox such as `noreply@<domain>` (no licence needed).
4. **Restrict the app to that mailbox.** Without this, the app can send as anyone in your organisation. The **How to set up email** panel on the integration page has the Exchange Online PowerShell commands.
5. On **Settings → Integrations → Microsoft 365**, edit the **Email** section (sender address, optional sender name, tenant ID), then **Send test email** and **Turn on email**. Turning it on sends a test email first and only switches on if it arrives.

How it behaves:

- `MAIL_MAILER=integrations` (the default) routes each email through Microsoft 365 while email is on, and through `MAIL_FALLBACK_MAILER` (default `log`) otherwise. Set `MAIL_MAILER` to another mailer, such as `smtp`, to bypass the integration.
- Emails are always sent as the configured sender; `MAIL_FROM_ADDRESS` only applies to the fallback.
- Network errors, timeouts, rate limiting and Microsoft server errors are retried up to 3 times (after 0.5s, 1s and 2s). Permission and secret errors fail straight away. Emails are sent while the page waits, so no queue worker is needed.
- The **Email** section shows the last successful send, or the last failure with Microsoft's error while it is the most recent outcome.
- An expired client secret stops sign-in and email together.
- **Upgrading an existing install:** run `php artisan migrate`, and change `MAIL_MAILER=log` (the old `.env.example` value) to `MAIL_MAILER=integrations` in `backend/.env`. Mail settings belong there, not in the repo-root `.env`, which only Docker Compose reads and does not pass to Laravel. Until you do, the Email section shows a warning and app emails keep going to the log.

---

## Facebook posts

A page can show the latest posts from one of your organisation's Facebook Pages, below its content. Only super admins can connect Facebook.

1. In Meta for Developers, create a **Business** app owned by your organisation's business portfolio.
2. Add **Facebook Login for Business** and create a configuration with token type **System-user access token**, expiry **Never**, assets **Pages**, and the permissions `pages_show_list` and `pages_read_engagement`.
3. Add the redirect URI `https://admin.<domain>/integrations/facebook/connect/callback` to **Valid OAuth Redirect URIs**.
4. In the admin panel, go to **Settings → Integrations → Facebook**. Enter the App ID, App secret and configuration ID, then click **Connect**.
5. The app can stay in **Development** mode. The person who clicks Connect needs a role on the app and admin access to the business portfolio.

To show posts, edit a page and pick a Facebook Page under **Facebook posts**. The feed appears below the page content (and on the homepage, if you pick one there). Pick **No Facebook posts** to remove it. **Section heading** sets the title above the posts for that page; leave it blank for "Latest from" and the Facebook Page's label.

How it behaves:

- Posts are cached for 10 minutes. If Facebook is down or slow, the last good posts keep showing and the page never waits long for Facebook.
- Post text is shown as plain text, cut at about 280 characters.
- Turning the integration off hides every feed; disconnecting keeps the page choices, so reconnecting restores them.
- Meta retires old Graph API versions after about two years. To move to a newer one, change `graph_version` in `backend/config/facebook.php`, or set `FACEBOOK_GRAPH_VERSION` in `backend/.env`.

---

## Quick start (local)

**You need:** Docker with Compose v2 and git. On Linux, systemd-resolved 258+ is optional and gives you wildcard local DNS.

**1. Clone**

```bash
git clone https://github.com/arenzo97/hzk.git
cd hzk
```

**2. Configure**

```bash
printf 'LOCAL_UID=%s\nLOCAL_GID=%s\n' "$(id -u)" "$(id -g)" > .env
cp backend/.env.example backend/.env
sed -i 's/^DB_CONNECTION=.*/DB_CONNECTION=pgsql/' backend/.env
```

`docker-compose.yml` supplies the database host and credentials, so `backend/.env` only needs `DB_CONNECTION=pgsql`. The frontend needs no `.env` at all.

**3. Point `hzk.test` at your machine** (one-off)

```bash
scripts/setup-local-dns.sh
```

This needs sudo and systemd-resolved 258+; undo it with `--uninstall`. Otherwise, add this line to `/etc/hosts`:

```
127.0.0.1 hzk.test www.hzk.test admin.hzk.test
```

**4. Start and initialise**

```bash
docker compose up -d --build
docker compose exec backend composer install
docker compose exec backend php artisan key:generate
docker compose exec backend php artisan migrate
docker compose exec backend php artisan storage:link
docker compose exec backend php artisan make:filament-user
docker compose exec backend php artisan shield:super-admin
```

**5. Open it**

| URL | What |
|---|---|
| http://hzk.test | Public site (any `*.hzk.test` works too) |
| http://admin.hzk.test | Admin panel (log in with the user from step 4) |
| http://hzk.test/documents/ | Uploaded files (documents, images, audio, video), served by nginx from `backend/storage/app/public/assets/` |

To reach the portal locally, also add `portal.hzk.test` to `/etc/hosts` (and, for local HTTPS, regenerate the certificate with that name). Want a different local name? Put `APP_DOMAIN=myapp.test` in the root `.env` and run `scripts/setup-local-dns.sh myapp.test`.

### Local HTTPS (for testing Microsoft sign-in)

Microsoft Entra only accepts `https://` redirect URIs (apart from `http://localhost`), so testing Microsoft sign-in locally needs HTTPS. It is off by default.

1. Install [mkcert](https://github.com/FiloSottile/mkcert), then run `scripts/setup-local-https.sh` (or `scripts/setup-local-https.sh myapp.test`). It trusts mkcert's local certificate authority and writes a certificate to `backend/docker/nginx/certs/` (git-ignored).
2. Add to the root `.env`:

   ```
   LOCAL_SCHEME=https
   LOCAL_NGINX_TEMPLATES=templates-https
   ```

3. `docker compose up -d --force-recreate web backend`. The admin panel is now at https://admin.hzk.test and the site at https://hzk.test; plain `http://` redirects there.
4. In Entra, use a **separate dev app registration** (not the production one) with the redirect URIs `https://admin.hzk.test/auth/oauth/callback/microsoft` and `https://admin.hzk.test/integrations/microsoft/link/callback`.

To go back to HTTP, remove the two lines from `.env` and run step 3 again.

---

## Everyday commands

| Task | Command |
|---|---|
| Run the backend tests ([Pest](https://pestphp.com)) | `docker compose exec backend php artisan test` |
| Run the backend tests in parallel | `docker compose exec backend vendor/bin/pest --parallel` |
| Check PHP dependencies for advisories | `docker compose exec backend composer audit` |
| Production build of the frontend | `docker compose exec frontend npm run build` |
| Tail logs | `docker compose logs -f backend frontend web` |
| Open a database shell | `docker compose exec db psql -U postgres church` |
| Stop everything | `docker compose down` |

---

## Project layout

```
.
├── backend/                     Laravel + Filament
│   ├── app/Filament/            admin panel (Pages, Entries, Assets, Redirects, Users, Site settings) and portal panel
│   ├── app/Http/Controllers/Api public JSON API used by the frontend
│   ├── app/Models/              Page, Asset, Redirect, FeaturedLink, SiteSetting, User
│   ├── docker/nginx/            nginx templates: templates/ (local, HTTP) and templates-prod/ (TLS)
│   └── tests/Feature/           feature tests
├── frontend/                    Astro (SSR, @astrojs/node)
│   ├── src/pages/               [slug].astro, [slug]/[entry].astro, index.astro
│   ├── src/layouts/             Base, BasicPage, FeaturePage, Homepage
│   ├── src/components/          Layout, Sections (EntryList, EventList, SermonList, Highlights, Attachments), UI
│   ├── src/lib/                 api.ts (API client), theme.ts (accent colours)
│   └── src/middleware.ts        resolves CMS redirects before rendering
├── docs/aws/                    production deployment, upgrade runbook, DNS and TLS
├── scripts/setup-local-dns.sh   wildcard *.hzk.test for local development
├── docker-compose.yml           local stack
└── docker-compose.prod.yml      production override
```

---

## API

Read-only JSON, served by Laravel on the admin host under `/api` and called server-side by Astro at `http://web/api`.

| Endpoint | Returns |
|---|---|
| `GET /api/pages` | Published top-level pages |
| `GET /api/pages/{slug}` | One page with its attachments |
| `GET /api/pages/{id}/featured` | Featured links for a Feature page |
| `GET /api/pages/{slug}/entries` | Live posts in a collection, newest first |
| `GET /api/pages/{slug}/entries/{entry}` | One post |
| `GET /api/redirects/resolve?path=/join` | Where a short link should go |
| `GET /api/settings` | Site settings (name, colours, banner, highlights, footer) |
| `GET /up` | Health check |

---

## Portal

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
| `Manage:CalendarEntry` | Manage shared calendar entries and holidays (see [Calendar](#calendar)) |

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

The `permissions` option only creates permission rows. Don't use the default option, which would overwrite the app's hand-written policy files. Then grant the new permissions to roles. In production, add the DNS record and certificate name for the portal host first; see [docs/aws/domain-and-wildcards.md](docs/aws/domain-and-wildcards.md).

---

## Calendar

The Calendar is the hub of a section page. It lists the section's **entries** (events with a date, optional times, title and venue, plus holidays) and replaces the old Rotas tab; the Rotas button stays. A section sees only the entries linked to it, plus holidays.

- **Entries and series.** Section managers add entries for their section; an entry can be one-off or part of a recurring **series**. The Laravel scheduler (a cron entry running `php artisan schedule:run` every minute) runs `calendar:extend-series` daily, which keeps every series 12 months ahead.
- **Modules.** Portal Admins use the **Calendar settings** tab to manage the section's modules: a **Rota** module (on by default) showing the published rota for each entry, and any number of **text** modules (for example Setlist or Setup). Text is rich text with links; only `http`, `https` and `mailto` links are kept and they open in a new tab. Modules are private to the section unless shared with chosen sections; sharing is one-way.
- **Rotas.** A rota picks the entries it covers, and a rota manager can create a section entry from inside the rota. Only published rota data reaches the calendar, never drafts. If an entry moves, every rota on it follows.
- **Demo portal data.** `docker compose exec -T backend php artisan db:seed --class=PortalDemoSeeder` fills a development portal with sample sections, people, calendar entries and rotas. It uses fake `@example.test` emails, sends nothing, is safe to run again and refuses to run in production.
- **Permission.** `Manage:CalendarEntry` lets a role manage shared entries and holidays in the portal and from **Admin → Portal → Calendar**. Grant it on the Roles screen; `super_admin` has it.

## Deployment

Production is a single AWS EC2 instance running the same Docker Compose stack, with nginx terminating TLS (Let's Encrypt). Any DNS provider works.

| Doc | Covers |
|---|---|
| [docs/aws/README.md](docs/aws/README.md) | Architecture, instance sizing, go-live checklist |
| [docs/aws/upgrade.md](docs/aws/upgrade.md) | First-time server setup, cutover, the upgrade runbook and rollback |
| [docs/aws/domain-and-wildcards.md](docs/aws/domain-and-wildcards.md) | DNS records, certificates and the nginx TLS config |

```bash
docker compose -f docker-compose.yml -f docker-compose.prod.yml up -d
```

---

## Roadmap

- [ ] More page types and layouts
- [ ] Friendlier error pages (custom 404 and API-down states in Astro)
- [ ] CI: run tests on pull requests, and build images so the server only pulls them
- [x] Single sign-on for editors with Microsoft 365
- [x] Admin email through Microsoft 365
- [x] Members' portal with sections, invites, feedback and FAQ
- [ ] App links in the portal
- [ ] Forum for members
- [ ] Rota
- [ ] Single sign-on with Google
- [ ] Integrations with external tools (events, donations), so it can be an organisation's central platform

---

## Contributing

Contributions are welcome. See [CONTRIBUTING.md](CONTRIBUTING.md) to get set up and open a pull request.

## Licence

Project Hezekiah is open source under the [MIT License](LICENSE).
