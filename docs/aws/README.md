# AWS deployment (MVP): one EC2 instance running Docker

This folder describes how Hezekiah runs on AWS for the MVP, and how to apply upgrades to it.

| Doc | What it covers |
|---|---|
| [upgrade.md](upgrade.md) | First-time server setup, the repeatable upgrade runbook, rollback |
| [domain-and-wildcards.md](domain-and-wildcards.md) | Microsoft 365 DNS records (apex, `www.`, `admin.`), Let's Encrypt TLS (HTTP-01), nginx |

The domain is `<domain>` (DNS at Microsoft 365).

Commands use `example.org` as the domain: replace it with your own (written `<domain>` in prose). `<repo-url>`, `<app-name>`, `<email>` and `<elastic-ip>` are placeholders too.

## Target architecture

```
     DNS (Microsoft):  <domain>, www., admin.  ->  Elastic IP
                                        |
                         EC2 t3.micro (Ubuntu 24.04, Docker Compose)
   +--------------------------------------------------------------------+
   |  web (nginx :80/:443, TLS)   <- stands in for an AWS load balancer  |
   |    <domain>, www., *.   -> frontend (Astro SSR, node :4321)       |
   |    admin.<domain>        -> backend  (Laravel/Filament, php-fpm)  |
   |    web (internal only)      -> backend  (frontend's SSR API calls)   |
   |  queue (Laravel queue worker: sends queued email)  -> db           |
   |  db (PostgreSQL, not exposed)                                       |
   +--------------------------------------------------------------------+
```

This is the same host-based routing you get locally with `hzk.test` / `www.hzk.test` /
`admin.hzk.test` (see the root README). The nginx config is one template
(`backend/docker/nginx/templates/default.conf.template`) rendered with `APP_DOMAIN`, so
local and AWS differ only by `APP_DOMAIN=hzk.test` vs `APP_DOMAIN=<domain>` plus TLS.

Why nginx on the box instead of an Application Load Balancer + ACM: an ALB is a fixed monthly
cost that's larger than the instance itself at this size. When traffic or uptime needs grow,
the move is ALB (host-based rules mirror the nginx server blocks 1:1) + ACM certificate +
RDS, and nginx's TLS part goes away.

## Instance size: is a nano enough?

A `t3.nano` / `t4g.nano` has **0.5 GiB RAM**. The running stack is roughly:

| Service | Typical RSS |
|---|---|
| PostgreSQL (small DB) | 60–120 MB |
| php-fpm (2–4 workers, Filament) | 100–250 MB |
| Astro SSR (node) | 80–150 MB |
| nginx | ~10 MB |
| Queue worker (one PHP process, capped at 128 MB) | 40–70 MB |
| Docker + OS | 150–250 MB |

That's already at or over 0.5 GiB at rest, and **building images on the box
(`composer install`, `npm ci`, `astro build`) will run out of memory on a nano**.

Chosen: **`t3.micro` (1 GiB, x86_64) in eu-west-2**. It works with:

* **A 2 GiB swap file (mandatory).** Building images on the box (`composer install`, `npm ci`,
  `astro build`) needs it; without swap the build is killed. Builds are slow-ish, but the site
  stays up while they run (see the upgrade runbook).
* **The low-memory tuning in `docker-compose.prod.yml`:** php-fpm `ondemand` with 4 workers
  (`backend/docker/php-fpm/zz-tuning.conf`), Postgres `shared_buffers=64MB`/`max_connections=20`,
  node capped at 256 MB heap, and the queue worker capped at 128 MB (`mem_limit`).
* **Watching CPU credits.** t3 is burstable; sustained builds spend credits. In unlimited mode
  (the t3 default) running out costs a little extra rather than throttling; check `CPUCreditBalance`
  if the bill creeps up.
* Use the **x86_64** Ubuntu AMI. t3 isn't Graviton; all base images here are multi-arch anyway.
* Root volume: 20 GiB gp3 (the 8 GiB default fills up with Docker images quickly).

Later options: `t3.small`/`t4g.small` (2 GiB) if memory gets tight, or build images in CI
(GitHub Actions -> GHCR/ECR) so the box only pulls and runs them.

## MVP checklist

Infrastructure (one-off, see [upgrade.md § First-time setup](upgrade.md#first-time-setup)):

- [ ] EC2 `t3.micro` (eu-west-2), Ubuntu 24.04 LTS x86_64, 20 GiB gp3, 2 GiB swap
- [ ] Elastic IP attached
- [ ] Security group: 80 and 443 open; 22 only from your IP (or use SSM Session Manager and close 22)
- [ ] DNS (Microsoft): A records for apex, `www`, `admin` and `portal` -> Elastic IP; MX/TXT left alone ([domain doc](domain-and-wildcards.md))
- [ ] Let's Encrypt cert (HTTP-01) for apex + `www.` + `admin.` + `portal.`, auto-renewing via webroot
- [ ] Old site's short links re-entered in Filament > Redirects (list in [old-site/redirects.csv](old-site/redirects.csv), skip the `/` row)
- [ ] Daily `pg_dump` to S3 and/or EBS snapshots via Data Lifecycle Manager
- [ ] Old site audit done: [old-site/AUDIT.md](old-site/AUDIT.md)

Repo changes for the first production deploy:

- [x] `docker-compose.prod.yml` override: production env, no DB/frontend ports, built frontend
      image, ports 80/443, restart policies, low-memory tuning
- [x] Multi-stage `frontend/Dockerfile`: `dev` (local) and `prod` (`node dist/server/entry.mjs`, non-root)
- [x] TLS nginx template: `backend/docker/nginx/templates-prod/default.conf.template`
- [x] PHP `gd` + `opcache` in `backend/Dockerfile`; composer dependencies patched (`composer audit` clean)
- [ ] Real secrets in `.env` on the server (`APP_KEY`, `DB_PASSWORD`, not the dev `secret`)
