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
* Type: `t2.micro`, matching the old site (see [README § Instance size](README.md#instance-size-is-a-nano-enough)). The 2 GiB swap below is mandatory.
* Storage: 20 GiB gp3. Elastic IP attached. No IAM role needed for TLS (HTTP-01, see the domain doc).
* Security group: inbound 80, 443 from anywhere; 22 from your IP only (or none, using SSM Session Manager).
  **Never open 5432.**

### 2. Base packages, swap, Docker

```bash
sudo apt update && sudo apt -y upgrade
sudo apt -y install ca-certificates curl git unattended-upgrades
sudo dpkg-reconfigure -plow unattended-upgrades        # automatic OS security updates

# 2 GiB swap: builds (composer / npm / astro) need it on small instances
sudo fallocate -l 2G /swapfile && sudo chmod 600 /swapfile
sudo mkswap /swapfile && sudo swapon /swapfile
echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab

# Docker Engine + compose plugin (official repo)
sudo install -m 0755 -d /etc/apt/keyrings
sudo curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc
echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/ubuntu $(. /etc/os-release && echo $VERSION_CODENAME) stable" \
  | sudo tee /etc/apt/sources.list.d/docker.list
sudo apt update && sudo apt -y install docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
sudo usermod -aG docker ubuntu     # log out/in afterwards
docker compose version             # needs >= 2.24 for the !reset / !override tags below
```

### 3. Code and secrets

```bash
sudo mkdir -p /opt/app && sudo chown ubuntu: /opt/app
git clone https://github.com/<org>/<repo>.git /opt/app
cd /opt/app && git checkout <release-tag>

cp backend/.env.example backend/.env && chmod 600 backend/.env
```

Edit `backend/.env`: `APP_ENV=production`, `APP_DEBUG=false`, `DB_CONNECTION=pgsql`, a strong
`DB_PASSWORD`, `SESSION_SECURE_COOKIE=true`. Then create `/opt/app/.env` (read by compose itself):

```env
APP_DOMAIN=example.org
DB_PASSWORD=<same strong password>
LOCAL_UID=1000
LOCAL_GID=1000
```

### 4. First start (HTTP only, before the certificate exists)

nginx with TLS won't start without certificate files, and the certificate can only be issued once
DNS points here. So the first start uses the HTTP-only template, while DNS still points at the old site:

```bash
export NGINX_TEMPLATES=templates
dc build --pull
dc up -d
dc exec backend composer install --no-dev --optimize-autoloader
dc exec backend php artisan key:generate --force       # first deploy only
dc exec backend php artisan migrate --force
dc exec backend php artisan storage:link
dc exec backend php artisan optimize
dc exec backend php artisan filament:optimize
dc exec backend php artisan make:filament-user          # first admin
dc exec backend php artisan db:seed --class=OldSiteRedirectsSeeder --force
```

Test before cutover: on your laptop, map the domain to the Elastic IP in `/etc/hosts`
(`<elastic-ip> example.org www.example.org admin.example.org`) and check
`http://example.org/` and `http://admin.example.org/up`. Admin login only works after
HTTPS is on (secure cookies). Remove the `/etc/hosts` lines afterwards.

### 5. Cutover: DNS, certificate, TLS

1. In Microsoft DNS, point the `@`, `www` and `admin` A records at the Elastic IP (TTL lowered to
   300 the day before). Leave MX/TXT/CNAME email records alone. Wait until
   `dig +short example.org www.example.org admin.example.org` all show the new IP.
2. Issue the certificate (port 80 must be free, so stop nginx briefly):

   ```bash
   sudo mkdir -p /var/www/certbot
   dc stop web
   sudo docker run --rm -p 80:80 -v /etc/letsencrypt:/etc/letsencrypt certbot/certbot certonly --standalone -d example.org -d www.example.org -d admin.example.org --agree-tos -m <email> --non-interactive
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
4. Check free disk (`df -h /`). If under ~3 GB, run `docker image prune -af` first.

### Upgrade

```bash
cd /opt/app
git fetch --tags && git checkout <new-release-tag>

dc build --pull                          # --pull picks up patched base images (php, node, nginx, postgres)
dc exec backend php artisan down --retry=30 || true
dc up -d --remove-orphans                # recreates only containers whose image/config changed

dc exec backend composer install --no-dev --optimize-autoloader
dc exec backend php artisan migrate --force
dc exec backend php artisan optimize          # config, routes, views, events cache
dc exec backend php artisan filament:optimize
dc exec backend php artisan up

docker image prune -f                    # free disk from old layers
```

Downtime is roughly the container restart (seconds). Builds happen before `down`, so the site
stays up while images build.

### Verify

```bash
dc ps                                                      # all "running"/"healthy"
dc exec backend php -v | head -1                           # >= 8.4.27 (8.4.28 at time of writing)
dc exec backend composer audit --locked                    # "No security vulnerability advisories found"
for h in example.org www.example.org admin.example.org; do printf '%s ' $h; curl -so /dev/null -w '%{http_code}\n' https://$h/; done
curl -s -o /dev/null -w '%{http_code}\n' https://admin.example.org/up    # 200
dc logs --since 10m backend frontend web | grep -iE 'error|fatal' || echo "no errors"
```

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
| DB | Three migrations: `create_permission_tables` (Shield) and `create_redirects_table` are additive. **`edit_users_table_split_names` drops `users.name` without copying it** into `first_name`/`last_name`, and its `down()` can't restore the data | If the server already has users: take the pre-upgrade dump (mandatory), and either fix the migration to copy names first or re-enter names after. On a fresh database it's harmless |

Keep the PHP base image patched after this: `dc build --pull` on every release, and bump the
pinned `php:8.4.x-fpm` tag in `backend/Dockerfile` when PHP announces security releases.

---

## Production files (in the repo)

* `docker-compose.prod.yml`: production override (env, restart policies, no DB/frontend ports,
  built frontend image, 80/443, low-memory tuning for t2.micro, `NGINX_TEMPLATES` switch).
* `frontend/Dockerfile`: `dev` target for local compose, `prod` target runs `node dist/server/entry.mjs` as `node`.
* `backend/docker/nginx/templates-prod/default.conf.template`: TLS, www -> apex, ACME webroot on :80.
* `backend/docker/php-fpm/zz-tuning.conf`: php-fpm `ondemand`, 4 workers.
* `backend/database/seeders/OldSiteRedirectsSeeder.php`: short links from the old Wagtail site.
