# Domain, DNS and TLS (Microsoft 365 DNS)

Goal: `www.jlwc.org.uk` serves the Astro site, `jlwc.org.uk` redirects to it, and
`admin.jlwc.org.uk` serves Filament, and `portal.jlwc.org.uk` serves the members' portal.

DNS for `jlwc.org.uk` is hosted by **Microsoft 365** (nameservers `ns1–4.bdm.microsoftonline.com`)
and also carries the church's email records. It stays there: **no Route 53, no nameserver change,
no IAM role.** Records are edited in the Microsoft 365 admin centre: **Settings > Domains >
jlwc.org.uk > DNS records**.

## 1. Elastic IP

Allocate an Elastic IP in **eu-west-2** and associate it with the instance, so the address
survives stop/start. (If the instance isn't in the Associate list yet, wait until it shows
**Running**.)

> **Release order:** an Elastic IP that's released goes back to AWS and can be handed to anyone.
> If a DNS record still points at it, their server answers for `jlwc.org.uk`. So always
> **change or delete the DNS record first, then release the IP.** The same applies to the old
> site's IP 3.9.189.87 and to the `jlwc.org.uk` S3 bucket behind the current `www` record.

## 2. DNS records (Microsoft 365)

Change only these four at cutover ([upgrade.md § Cutover](upgrade.md#5-cutover-dns-certificate-tls)).
Leave the MX, SPF/TXT, autodiscover and verification records alone; email depends on them.

| Name | Type | Today | Change to |
|---|---|---|---|
| `@` | A | 3.9.189.87 (old site) | new Elastic IP |
| `www` | CNAME | `jlwc.org.uk.s3-website.eu-west-2.amazonaws.com` (returns 403) | `jlwc.org.uk` |
| `admin` | A | (doesn't exist) | new Elastic IP |
| `portal` | A | (doesn't exist) | new Elastic IP |

A day before cutover, set the TTL on `@` and `www` to the lowest Microsoft allows (e.g. 5 min
/ 300 s), so the switch and any rollback take effect quickly.

There are no wildcard records: Microsoft 365's DNS editor doesn't reliably support `*` records,
and only these four names are needed. Add another name as its own record if one is ever needed
(and add it to the certificate's `-d` list).

Check (works without `dig`, using the system resolver):

```bash
resolvectl query jlwc.org.uk
resolvectl query www.jlwc.org.uk
resolvectl query admin.jlwc.org.uk
resolvectl query portal.jlwc.org.uk
```

All four should end at the new Elastic IP.

## 3. TLS certificate (Let's Encrypt, HTTP-01)

Microsoft 365 DNS has no API that certbot can use, so the certificate is proven over HTTP
(HTTP-01): Let's Encrypt fetches a file from `http://<name>/.well-known/acme-challenge/` on this
server. That's why it can only be issued **after** DNS points here, and why it covers named hosts
(no wildcard).

* **First issue** (during cutover, nginx stopped briefly so certbot can use port 80):

  ```bash
  sudo mkdir -p /var/www/certbot
  dc stop web
  sudo docker run --rm -p 80:80 -v /etc/letsencrypt:/etc/letsencrypt certbot/certbot certonly --standalone -d jlwc.org.uk -d www.jlwc.org.uk -d admin.jlwc.org.uk -d portal.jlwc.org.uk --agree-tos -m <email> --non-interactive
  ```

  A certificate issued before the portal existed must be re-issued with the new name, using
  `--expand` (keep every existing `-d`). Add the `portal` DNS record first, then:

  ```bash
  dc stop web
  sudo docker run --rm -p 80:80 -v /etc/letsencrypt:/etc/letsencrypt certbot/certbot certonly --standalone --expand -d jlwc.org.uk -d www.jlwc.org.uk -d admin.jlwc.org.uk -d portal.jlwc.org.uk --non-interactive
  dc up -d web
  ```

  The cert lands in `/etc/letsencrypt/live/jlwc.org.uk/`, which is the path the TLS nginx
  template expects (it uses `${APP_DOMAIN}`).

* **Renewal** (webroot, nginx keeps running). Certificates last 90 days; this runs twice a day and
  only renews when under 30 days remain. In `/etc/cron.d/certbot-renew`:

  ```
  17 3,15 * * * root docker run --rm -v /etc/letsencrypt:/etc/letsencrypt -v /var/www/certbot:/var/www/certbot certbot/certbot renew --quiet --webroot -w /var/www/certbot && docker compose -f /opt/app/docker-compose.yml -f /opt/app/docker-compose.prod.yml exec -T web nginx -s reload
  ```

  Test it once by hand with `--dry-run` in place of `--quiet`.

* **Rate limits:** Let's Encrypt allows 5 duplicate certificates per week and 5 failed attempts per
  hostname per hour. If anything is uncertain, add `--dry-run` (or `--staging`) to the first-issue
  command to test without spending the real limit. Don't loop retries on failure; fix DNS first.

## 4. nginx with TLS

The TLS config is `backend/docker/nginx/templates-prod/default.conf.template`, mounted by
`docker-compose.prod.yml` in place of the HTTP-only `templates/`. It:

* redirects port 80 to HTTPS, except `/.well-known/acme-challenge/` (renewals) and the internal
  `web` host (the frontend's server-side API calls stay plain HTTP inside Docker);
* serves `admin.jlwc.org.uk` and `portal.jlwc.org.uk` (the host prefix is `PORTAL_HOST_PREFIX`, default `portal`) from Laravel (`fastcgi_params` passes `HTTPS=on`, so Laravel builds
  `https://` URLs);
* redirects the apex to `www.` and proxies `www.` to the Astro frontend;
* sends HSTS without `includeSubDomains` (the old site sent none, so nothing to match).

Until the certificate exists, start with `NGINX_TEMPLATES=templates` (HTTP only); see
[upgrade.md § First start](upgrade.md#4-first-start-http-only-before-the-certificate-exists).

## 5. App settings tied to the domain

`/opt/app/.env` (read by compose):

```env
APP_DOMAIN=jlwc.org.uk
```

`backend/.env`:

```env
APP_URL=https://admin.jlwc.org.uk
SESSION_SECURE_COOKIE=true
SESSION_DOMAIN=null
```

Keep `SESSION_DOMAIN` null: host-only cookies keep the admin and portal sessions separate. The
portal URL is derived from `APP_DOMAIN` by `docker-compose.prod.yml`, so no extra setting is
needed unless you change `PORTAL_HOST_PREFIX`. `SITE_URL` (`https://www.<domain>`) is derived the
same way and is used for the links to website pages shown in portal sections.

The frontend needs no domain setting in production: the built Astro server doesn't check the
Host header, and it talks to Laravel via `API_URL=http://web/api` inside Docker.

## Checks after go-live

```bash
for h in jlwc.org.uk www.jlwc.org.uk admin.jlwc.org.uk portal.jlwc.org.uk; do curl -sI "https://$h/" | head -1; done
curl -s -o /dev/null -w '%{http_code}\n' https://admin.jlwc.org.uk/up
curl -sI http://jlwc.org.uk/ | grep -i location
echo | openssl s_client -connect jlwc.org.uk:443 -servername jlwc.org.uk 2>/dev/null | openssl x509 -noout -enddate -ext subjectAltName
```

Expect `200` (or `301` for the apex), `200` for `/up`, a `location: https://` redirect, and a
certificate listing all four names.
