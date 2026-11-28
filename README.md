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
- [Quick start (local)](#quick-start-local)
- [Everyday commands](#everyday-commands)
- [Project layout](#project-layout)
- [API](#api)
- [Deployment](#deployment)
- [Roadmap](#roadmap)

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
| **Users & roles** | Add editors and control what each role can do (Filament Shield) |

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
   editors  ──► admin.<domain>  ─┘                └─► backend   Laravel + Filament (php-fpm) ──► db  PostgreSQL
                                                             ▲
                                                             └── frontend fetches the API server-side at http://web/api
```

One nginx routes by hostname: the public domain goes to Astro, `admin.` goes to Laravel. Locally the domain is `hzk.test`; in production it's your own domain. The only difference between the two is `APP_DOMAIN` and TLS.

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
```

**5. Open it**

| URL | What |
|---|---|
| http://hzk.test | Public site (any `*.hzk.test` works too) |
| http://admin.hzk.test | Admin panel (log in with the user from step 4) |

Want a different local name? Put `APP_DOMAIN=myapp.test` in the root `.env` and run `scripts/setup-local-dns.sh myapp.test`.

---

## Everyday commands

| Task | Command |
|---|---|
| Run the backend tests | `docker compose exec backend php artisan test` |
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
│   ├── app/Filament/            admin panel: resources (Pages, Entries, Assets, Redirects, Users) and Site settings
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
- [ ] Single sign-on (Microsoft or Google) for editors
- [ ] Integrations with external tools (events, donations), so it can be an organisation's central platform
