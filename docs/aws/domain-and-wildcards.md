# Domain, wildcard DNS and TLS

> **Chosen setup for this site:** DNS stays at Microsoft (it carries the email records), so there is
> no Route 53, no wildcard certificate and no IAM role. The certificate covers the apex, `www.` and
> `admin.` via HTTP-01; the exact cutover and renewal commands are in
> [upgrade.md § Cutover](upgrade.md#5-cutover-dns-certificate-tls), and the TLS nginx config is
> `backend/docker/nginx/templates-prod/default.conf.template`. The Route 53 / wildcard route below
> is kept for reference.

Goal: `example.org` and `www.example.org` serve the Astro site, `admin.example.org` serves
Filament, and any other subdomain also resolves (to the site) without adding records one by one.

## 1. Elastic IP

Allocate an Elastic IP and associate it with the instance, so the address survives stop/start.

> Release order matters: delete the DNS records **before** releasing the Elastic IP. A wildcard
> record pointing at an IP that someone else can later allocate is a subdomain-takeover risk.

## 2. DNS records (Route 53)

Create a public hosted zone for `example.org` (about $0.50/month). If the domain is registered
elsewhere, set the registrar's nameservers to the four `NS` values Route 53 gives you.
Route 53 is recommended over registrar DNS because certbot can then renew the wildcard
certificate automatically (step 3).

| Name | Type | Value | Why |
|---|---|---|---|
| `example.org` | A | Elastic IP | apex: a wildcard does **not** match the bare domain |
| `*.example.org` | A | Elastic IP | `www.`, `admin.` and every other subdomain |

That's all that's needed. Explicit records always win over the wildcard, so if `admin.` later
moves elsewhere (e.g. its own instance or a load balancer), add an `admin` record and it takes over.
MX/TXT records for email are unaffected by an A wildcard.

Check (from your machine):

```bash
dig +short example.org www.example.org admin.example.org anything.example.org
# all four should print the Elastic IP
```

## 3. TLS certificate (Let's Encrypt)

Let's Encrypt **only issues wildcard certificates via the DNS-01 challenge** (proving you
control DNS), not the usual HTTP-01 webroot check. With Route 53 that's automated by certbot's
`dns-route53` plugin using the instance's IAM role, so no keys live on the server.

### IAM role for the instance

Attach a role with this policy (replace the zone ID):

```json
{
  "Version": "2012-10-17",
  "Statement": [
    { "Effect": "Allow", "Action": ["route53:ListHostedZones", "route53:GetChange"], "Resource": "*" },
    { "Effect": "Allow", "Action": "route53:ChangeResourceRecordSets",
      "Resource": "arn:aws:route53:::hostedzone/ZONE_ID" }
  ]
}
```

### Issue the certificate

Containers can't reach the instance metadata service through Docker's bridge network with the
default IMDSv2 hop limit of 1, so run certbot with `--network host`:

```bash
sudo docker run --rm --network host \
  -v /etc/letsencrypt:/etc/letsencrypt \
  certbot/dns-route53 certonly --dns-route53 \
  -d example.org -d '*.example.org' \
  --agree-tos -m ops@example.org --non-interactive
```

The cert lands in `/etc/letsencrypt/live/example.org/` and covers the apex, `www.`, `admin.`
and any other subdomain.

### Renewal

Certificates last 90 days. Add a systemd timer or cron job (twice daily is the norm; it only
renews when under 30 days left), then reload nginx:

```bash
# /etc/cron.d/certbot-renew
17 3,15 * * * root docker run --rm --network host -v /etc/letsencrypt:/etc/letsencrypt certbot/dns-route53 renew --quiet && docker compose -f /opt/app/docker-compose.yml -f /opt/app/docker-compose.prod.yml exec -T web nginx -s reload
```

### No Route 53?

If DNS stays at a registrar without an API, skip the wildcard *certificate*: keep the wildcard
*DNS record*, and issue a normal cert for the names you actually serve
(`-d example.org -d www.example.org -d admin.example.org`) with HTTP-01 (`--webroot`).
Unlisted subdomains will still resolve, but browsers will show a certificate warning for them.

## 4. nginx with TLS

The local template only listens on port 80. Production needs a TLS version, e.g.
`backend/docker/nginx/templates-prod/default.conf.template`, mounted instead of `templates/`
by the prod compose override. Key points:

* Port 80 redirects to HTTPS, **except** the internal `web` host: the frontend's
  server-side API calls (`http://web/api`) stay on plain HTTP inside the Docker network.
* `admin.${APP_DOMAIN}` is an exact name, so it beats `*.${APP_DOMAIN}`.
* Optional: make one canonical public host (`www.` -> apex below) for SEO.

```nginx
map $http_upgrade $connection_upgrade { default upgrade; '' close; }

# Internal API calls from the frontend container: plain HTTP, Docker network only.
server {
    listen 80;
    server_name web;
    root /var/www/html/public;
    location / { try_files $uri $uri/ /index.php?$query_string; }
    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_pass backend:9000;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    }
}

# Everything else on :80 -> HTTPS.
server {
    listen 80 default_server;
    server_name _;
    return 301 https://$host$request_uri;
}

ssl_certificate     /etc/letsencrypt/live/${APP_DOMAIN}/fullchain.pem;
ssl_certificate_key /etc/letsencrypt/live/${APP_DOMAIN}/privkey.pem;
ssl_protocols       TLSv1.2 TLSv1.3;

# Admin: Laravel / Filament.
server {
    listen 443 ssl;
    http2 on;
    server_name admin.${APP_DOMAIN};
    root /var/www/html/public;
    index index.php;
    client_max_body_size 64m;
    add_header Strict-Transport-Security "max-age=31536000" always;

    location / { try_files $uri $uri/ /index.php?$query_string; }
    location ~ \.php$ {
        include fastcgi_params;            # passes HTTPS=on, so Laravel builds https:// URLs
        fastcgi_pass backend:9000;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    }
    location ~ /\.(?!well-known) { deny all; }
}

# Optional canonical host: www -> apex.
server {
    listen 443 ssl;
    http2 on;
    server_name www.${APP_DOMAIN};
    return 301 https://${APP_DOMAIN}$request_uri;
}

# Public site: apex + any other subdomain -> Astro.
server {
    listen 443 ssl;
    http2 on;
    server_name ${APP_DOMAIN} *.${APP_DOMAIN};
    add_header Strict-Transport-Security "max-age=31536000" always;

    resolver 127.0.0.11 valid=10s;
    set $frontend http://frontend:4321;

    location / {
        proxy_pass $frontend;
        proxy_http_version 1.1;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto https;
        proxy_set_header X-Forwarded-Host $host;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection $connection_upgrade;
    }
}
```

Start without `includeSubDomains` in HSTS until every subdomain you care about serves HTTPS.

## 5. App settings tied to the domain

On the server's `.env` / compose environment:

```env
APP_DOMAIN=example.org
APP_URL=https://admin.example.org     # Laravel: Filament links, storage URLs
SESSION_SECURE_COOKIE=true            # admin session cookie only over HTTPS
SESSION_DOMAIN=null                   # cookie stays on admin.example.org only
```

The frontend needs no domain setting in production: the built Astro server doesn't check the
Host header (`server.allowedHosts` only applies to the dev server), and it talks to Laravel
via `API_URL=http://web/api` inside Docker.

## Checks after go-live

```bash
for h in example.org www.example.org admin.example.org anything.example.org; do
  curl -sI "https://$h/" | head -1
done
curl -s https://admin.example.org/up      # Laravel health check -> 200
curl -sI http://example.org/ | grep -i location   # -> https://
```
