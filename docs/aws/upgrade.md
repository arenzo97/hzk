# Server setup and upgrade runbook (EC2 + Docker Compose)

Conventions: the app lives in `/opt/app` on the server, and every compose command uses both files.
Define this once in your shell:

```bash
alias dc='docker compose -f /opt/app/docker-compose.yml -f /opt/app/docker-compose.prod.yml'
```

---

## First-time setup

### 1. Instance

* Region: **eu-west-2 (London)**, same as the old site.
* AMI: **Ubuntu 24.04 LTS, x86_64** (Docker's apt repo ships the compose plugin; unattended security updates are built in).
* Type: `t3.micro` (see [README § Instance size](README.md#instance-size-is-a-nano-enough)). The 2 GiB swap below is mandatory.
* Storage: 20 GiB gp3. Elastic IP attached. No IAM role needed for TLS (HTTP-01, see the domain doc).
* Security group: inbound 80, 443 from anywhere; 22 from your IP only (or none, using SSM Session Manager).
  **Never open 5432.**

### 2. Base packages, swap, Docker

```bash
sudo apt update && sudo apt -y upgrade
sudo apt -y install ca-certificates curl git unattended-upgrades
sudo dpkg-reconfigure -plow unattended-upgrades

sudo fallocate -l 2G /swapfile && sudo chmod 600 /swapfile
sudo mkswap /swapfile && sudo swapon /swapfile
echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab

sudo install -m 0755 -d /etc/apt/keyrings
sudo curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc
echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/ubuntu $(. /etc/os-release && echo $VERSION_CODENAME) stable" \
  | sudo tee /etc/apt/sources.list.d/docker.list
sudo apt update && sudo apt -y install docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
sudo usermod -aG docker ubuntu
docker compose version
```

Notes on the commands above:
- The `fallocate`/`mkswap`/`swapon` lines create a 2 GiB swap file: builds (composer / npm / astro) need it on small instances
- From `sudo install -m 0755 -d /etc/apt/keyrings` on: installs Docker Engine and the compose plugin from Docker's official apt repo
- `sudo dpkg-reconfigure -plow unattended-upgrades`: automatic OS security updates
- `sudo usermod -aG docker ubuntu`: log out/in afterwards
- `docker compose version`: needs >= 2.24 for the !reset / !override tags below

### 3. Code and secrets

The repo is public, so the server clones over HTTPS with no key. Production runs from `main`.

```bash
sudo mkdir -p /opt/app && sudo chown ubuntu: /opt/app
git clone <repo-url> /opt/app
cd /opt/app
git log --oneline -1
```

Generate one strong database password and keep it in your password manager:

```bash
openssl rand -base64 24 | tr -d '/+='
```

`/opt/app/.env` (read by Docker Compose itself; replace `<db-password>`):

```bash
cat > /opt/app/.env <<'ENV'
APP_DOMAIN=example.org
DB_PASSWORD=<db-password>
LOCAL_UID=1000
LOCAL_GID=1000
ENV
chmod 600 /opt/app/.env
```

`backend/.env` (Laravel). Start from the example and set the production values (`<app-name>` is the name shown in emails and page titles; keep the double quotes):

```bash
cp backend/.env.example backend/.env && chmod 600 backend/.env
sed -i -e 's/^APP_NAME=.*/APP_NAME="<app-name>"/' -e 's/^APP_ENV=.*/APP_ENV=production/' -e 's/^APP_DEBUG=.*/APP_DEBUG=false/' -e 's|^APP_URL=.*|APP_URL=https://admin.example.org|' -e 's/^LOG_LEVEL=.*/LOG_LEVEL=warning/' -e 's/^DB_CONNECTION=.*/DB_CONNECTION=pgsql/' backend/.env
printf 'SESSION_SECURE_COOKIE=true\nDB_HOST=db\nDB_PORT=5432\nDB_DATABASE=church\nDB_USERNAME=postgres\n' >> backend/.env
grep -E '^(APP_|DB_|SESSION_SECURE|LOG_LEVEL)' backend/.env
```

`DB_PASSWORD` doesn't go in `backend/.env`: compose passes it to Laravel and Postgres from
`/opt/app/.env`. `APP_KEY` stays empty until `php artisan key:generate` in the next step.

### 4. First start (HTTP only, before the certificate exists)

nginx with TLS won't start without certificate files, and the certificate can only be issued once
DNS points here. So the first start uses the HTTP-only template, while DNS still points at the old site:

```bash
export NGINX_TEMPLATES=templates
dc build --pull
dc up -d
dc exec backend composer install --no-dev --optimize-autoloader
dc exec backend php artisan key:generate --force
dc exec backend php artisan migrate --force
dc exec backend php artisan storage:link
dc exec backend php artisan optimize
dc exec backend php artisan filament:optimize
dc exec backend php artisan make:filament-user
dc exec backend php artisan shield:super-admin
```

Notes on the commands above:
- `dc exec backend php artisan key:generate --force`: first deploy only

Test before cutover: on your laptop, map the domain to the Elastic IP in `/etc/hosts`
(`<elastic-ip> <domain> www.<domain> admin.<domain> portal.<domain>`) and check
`http://<domain>/` and `http://admin.<domain>/up`. Admin login only works after
HTTPS is on (secure cookies). Remove the `/etc/hosts` lines afterwards.

### 5. Cutover: DNS, certificate, TLS

1. In Microsoft 365 DNS (admin centre > Settings > Domains > <domain>), set `@` A, `admin` A and `portal` A
   to the Elastic IP and `www` CNAME to `<domain>` (TTL lowered the day before; see the
   [domain doc](domain-and-wildcards.md#2-dns-records-microsoft-365)). Leave MX/TXT/CNAME email records alone. Wait until
   `resolvectl query <domain>`, `www.<domain>`, `admin.<domain>` and `portal.<domain>` all show the new IP.
2. Issue the certificate (port 80 must be free, so stop nginx briefly):

   ```bash
   sudo mkdir -p /var/www/certbot
   dc stop web
   sudo docker run --rm -p 80:80 -v /etc/letsencrypt:/etc/letsencrypt certbot/certbot certonly --standalone -d example.org -d www.example.org -d admin.example.org -d portal.example.org --agree-tos -m <email> --non-interactive
   ```
3. Switch to the TLS template and start nginx:

   ```bash
   unset NGINX_TEMPLATES
   dc up -d web
   ```
4. Renewal (webroot, nginx keeps running), in `/etc/cron.d/certbot-renew`:

   ```
   17 3,15 * * * root docker run --rm -v /etc/letsencrypt:/etc/letsencrypt -v /var/www/certbot:/var/www/certbot certbot/certbot renew --quiet --webroot -w /var/www/certbot && docker compose -f /opt/app/docker-compose.yml -f /opt/app/docker-compose.prod.yml exec -T web nginx -s reload
   ```

   `--webroot` on the command line replaces the `standalone` method the certificate was first
   issued with, and certbot saves it for later renewals. Test it once: add `--dry-run` to the
   `renew` part and run it by hand.

Rollback during cutover: point the A records back at the old site's IP.

Then run the [verification checks](#verify) and log in to Filament.

### 6. Backups

* **Database:** nightly `pg_dump` to S3 (add `s3:PutObject` on one bucket to the instance role):

  ```bash
  # /etc/cron.d/db-backup
  30 2 * * * ubuntu cd /opt/app && docker compose -f docker-compose.yml -f docker-compose.prod.yml exec -T db pg_dump -U postgres -Fc church | aws s3 cp - s3://<bucket>/db/church-$(date +\%F).dump
  ```

  Give the bucket a lifecycle rule (e.g. expire after 30 days).
* **Disk:** daily EBS snapshots via Data Lifecycle Manager (covers uploads in `backend/storage`).

---

## Upgrade runbook

Use this for every release, including this one (PHP 8.4.28 security fix, Astro 7, host-based routing).

### Before

1. Read the release notes / PR for new env vars and migrations (see [this release](#this-release-php-security--astro-7--domains) below).
2. Note what's running now, for rollback: `git -C /opt/app rev-parse --short HEAD`
3. Back up:

   ```bash
   dc exec -T db pg_dump -U postgres -Fc church > ~/pre-upgrade-$(date +%F-%H%M).dump
   ```

   For risky releases also take an EBS snapshot from the console.
4. Portal release only: list editors without a Shield role (admin now requires one) and give each a role in the admin Roles/Users screens before switching, or they lose access. The old code has no `portal:users-without-role` command, so query the database directly:

   ```bash
   dc exec -T db psql -U postgres church -c "select id, email from users where id not in (select model_id from model_has_roles)"
   ```

   After upgrading, re-run `dc exec backend php artisan portal:users-without-role` to confirm the list is empty.

5. Portal release only: add the `portal` A record, and re-issue the certificate with `--expand` and `-d portal.example.org` ([domain doc § 3](domain-and-wildcards.md#3-tls-certificate-lets-encrypt-http-01)), before deploying.
6. Check free disk (`df -h /`). If under ~3 GB, run `docker image prune -af` first.

### Upgrade

```bash
cd /opt/app
git fetch --tags && git checkout <new-release-tag>

dc build --pull
dc exec backend php artisan down --retry=30 || true
dc up -d --remove-orphans

dc exec backend composer install --no-dev --optimize-autoloader
dc exec backend php artisan migrate --force
dc exec backend php artisan shield:generate --all --panel=admin --option=permissions
dc exec backend php artisan optimize
dc exec backend php artisan filament:optimize
dc exec backend php artisan queue:restart
dc exec backend php artisan up

docker image prune -f
```

Notes on the commands above:
- `dc build --pull`: --pull picks up patched base images (php, node, nginx, postgres)
- `dc up -d --remove-orphans`: recreates only containers whose image/config changed
- `dc exec backend php artisan optimize`: config, routes, views, events cache
- `dc exec backend php artisan queue:restart`: the queue worker reloads code and config after its current job
- `docker image prune -f`: free disk from old layers

The `queue` container (it sends queued email) is started by `dc up -d` like the others; `queue:restart`
makes it pick up the new code and cached config. Downtime is roughly the container restart (seconds). Builds happen before `down`, so the site
stays up while images build.

### Verify

```bash
dc ps
dc exec backend php -v | head -1
dc exec backend composer audit --locked
for h in example.org www.example.org admin.example.org portal.example.org; do printf '%s ' $h; curl -so /dev/null -w '%{http_code}\n' https://$h/; done
curl -s -o /dev/null -w '%{http_code}\n' https://admin.example.org/up
dc logs --since 10m backend queue frontend web | grep -iE 'error|fatal' || echo "no errors"
dc exec backend php artisan queue:failed

```

Notes on the commands above:
- `dc ps`: all "running"/"healthy"
- `dc exec backend php -v | head -1`: >= 8.4.27 (8.4.28 at time of writing)
- `dc exec backend composer audit --locked`: "No security vulnerability advisories found"
- `curl -s -o /dev/null -w '%{http_code}\n' https://admin.example.org/up`: 200
- `dc exec backend php artisan queue:failed`: "No failed jobs found"

After `shield:generate`, grant `ViewAll:PortalSection`, `ManageAllMembers:PortalSection`, `Manage:CalendarEntry` (shows the portal Calendar page and Admin > Portal > Calendar) and the new Portal resource permissions to the right roles (admin > Roles). Add the third redirect URI `https://portal.example.org/auth/oauth/callback/microsoft` to the Entra app registration. Check `https://portal.example.org/` shows the portal login.

Then click through: home page, one content page, Filament login, edit and save a page.

### Rollback

```bash
cd /opt/app
git checkout <previous-commit-or-tag>
dc build && dc up -d --remove-orphans
dc exec backend composer install --no-dev --optimize-autoloader
dc exec backend php artisan optimize
```

If the failed release ran migrations that the old code can't work with, either
`php artisan migrate:rollback --step=<n>` (if the migrations have `down()`), or restore the
pre-upgrade dump:

```bash
dc exec -T db pg_restore -U postgres -d church --clean --if-exists < ~/pre-upgrade-<timestamp>.dump
```

---

## This release: PHP security + Astro 7 + domains

What changes on the server compared to the previous version:

| Area | Change | Action needed |
|---|---|---|
| PHP | Image pinned to `php:8.4.28-fpm` (fixes the Oct 2026 PHP RCE CVE-2026-109618/109619). Composer now requires PHP `^8.4.27` | `dc build --pull`; verify `php -v` |
| Composer deps | Laravel 12.74, Filament 4.17, Shield 4.3, symfony/guzzle/commonmark patched | `composer install --no-dev` (in runbook) |
| Node | `node:18` (EOL) -> `node:22.23.5`; Astro 5 -> 7, Tailwind 3 -> 4 | Rebuild the frontend image |
| nginx | Config moved to `backend/docker/nginx/templates/` and rendered with `APP_DOMAIN`; host-based routing; listens on 80 (was 8000) | Set `APP_DOMAIN` in `/opt/app/.env`; update security group if you relied on 8000 |
| Laravel | `/` on the admin host redirects to `/admin`; `APP_URL` is now the admin host | `APP_URL=https://admin.example.org` |
| Frontend | API base URL from `API_URL` env (default `http://web/api`) | None, unless the API lives elsewhere |
| Portal | Second Filament panel at `portal.<domain>`; admin now needs a Shield role; new permissions; portal tables and seeded FAQ topics | Pre-check, DNS, certificate `--expand`, `migrate`, `shield:generate`, grant permissions, Entra redirect URI (see [Before](#before) and [Upgrade](#upgrade)) |
| Portal rotas | Rotas in the portal: new tables for rotas, dates, roles, assignments, availability, published snapshots, `public_shares` (share links) and `notifications` (portal bell). New queued emails (published, changed, withdrawn, announcement, availability request) | `dc exec backend php artisan migrate --force`; optionally set `PORTAL_TIMEZONE` (an IANA name such as `Europe/London`) in `/opt/app/.env`, which falls back to the app timezone when unset; `dc exec backend php artisan queue:restart` so the worker loads the new emails |
| Portal calendar | The portal Calendar (shared entries, series, modules), people without an account, the public rota link, availability mode and assignment notes: new tables for people, calendar entries, series and modules, and columns on rotas and assignments. Rota dates now point at calendar entries. The portal and rota tables are created fresh: there is no data conversion. A database that already ran an earlier development version of the portal migrations must drop those tables and migrate again | `dc exec backend php artisan migrate --force`; grant `Manage:CalendarEntry` to the roles that run the calendar (see the permissions line below); make sure the Laravel scheduler runs, i.e. a cron entry for `dc exec -T backend php artisan schedule:run` every minute: it covers `calendar:extend-series`, which keeps recurring series 12 months ahead |
| DB | Three migrations: `create_permission_tables` (Shield) and `create_redirects_table` are additive. **`edit_users_table_split_names` drops `users.name` without copying it** into `first_name`/`last_name`, and its `down()` can't restore the data | If the server already has users: take the pre-upgrade dump (mandatory), and either fix the migration to copy names first or re-enter names after. On a fresh database it's harmless |

Keep the PHP base image patched after this: `dc build --pull` on every release, and bump the
pinned `php:8.4.x-fpm` tag in `backend/Dockerfile` when PHP announces security releases.

---

## Production files (in the repo)

* `docker-compose.prod.yml`: production override (env, restart policies, no DB/frontend ports,
  built frontend image, 80/443, low-memory tuning for t3.micro, `NGINX_TEMPLATES` switch).
* `frontend/Dockerfile`: `dev` target for local compose, `prod` target runs `node dist/server/entry.mjs` as `node`.
* `backend/docker/nginx/templates-prod/default.conf.template`: TLS, apex -> www, ACME webroot on :80.
* `backend/docker/php-fpm/zz-tuning.conf`: php-fpm `ondemand`, 4 workers.
