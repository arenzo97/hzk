# AWS deployment (MVP): one EC2 instance running Docker

This folder describes how Hezekiah runs on AWS for the MVP, and how to apply upgrades to it.

| Doc | What it covers |
|---|---|
| [upgrade.md](upgrade.md) | First-time server setup, the repeatable upgrade runbook, rollback |
| [domain-and-wildcards.md](domain-and-wildcards.md) | DNS (apex, `www.`, `admin.`, `*.`), TLS certificates incl. wildcard, nginx |

Throughout, `example.org` stands for the real domain. Replace it.

## Target architecture

```
                 Route 53:  example.org, *.example.org  ->  Elastic IP
                                        |
                         EC2 (Ubuntu 24.04, Docker Compose)
   +--------------------------------------------------------------------+
   |  web (nginx :80/:443, TLS)   <- stands in for an AWS load balancer  |
   |    example.org, www., *.   -> frontend (Astro SSR, node :4321)       |
   |    admin.example.org        -> backend  (Laravel/Filament, php-fpm)  |
   |    web (internal only)      -> backend  (frontend's SSR API calls)   |
   |  db (PostgreSQL, not exposed)                                       |
   +--------------------------------------------------------------------+
```

This is the same host-based routing you get locally with `hzk.test` / `www.hzk.test` /
`admin.hzk.test` (see the root README). The nginx config is one template
(`backend/docker/nginx/templates/default.conf.template`) rendered with `APP_DOMAIN`, so
local and AWS differ only by `APP_DOMAIN=hzk.test` vs `APP_DOMAIN=example.org` plus TLS.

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
| Docker + OS | 150–250 MB |

That's already at or over 0.5 GiB at rest, and **building images on the box
(`composer install`, `npm ci`, `astro build`) will run out of memory on a nano**.

Recommendation:

* **MVP: `t4g.small` (2 GiB)**, or `t4g.micro` (1 GiB) as the minimum, plus a 2 GiB swap file either way.
* A nano only works if images are built elsewhere (GitHub Actions -> GHCR/ECR) and the box
  only pulls and runs them, with php-fpm and Postgres tuned down. Treat it as a later
  optimisation, not the MVP.
* `t4g` (Graviton, arm64) is cheaper than `t3` for the same size. All base images used here
  (php, node, nginx, postgres) are multi-arch, so building on the box just works.
* Root volume: 20 GiB gp3 (the 8 GiB default fills up with Docker images quickly).

## MVP checklist

Infrastructure (one-off, see [upgrade.md § First-time setup](upgrade.md#first-time-setup)):

- [ ] EC2 `t4g.small`, Ubuntu 24.04 LTS, 20 GiB gp3, IAM role for Route 53 cert renewal
- [ ] Elastic IP attached
- [ ] Security group: 80 and 443 open; 22 only from your IP (or use SSM Session Manager and close 22)
- [ ] Route 53 hosted zone with apex + wildcard A records -> Elastic IP ([domain doc](domain-and-wildcards.md))
- [ ] Wildcard TLS cert for `example.org` + `*.example.org`, auto-renewing
- [ ] Daily `pg_dump` to S3 and/or EBS snapshots via Data Lifecycle Manager

Repo changes still needed before the first production deploy (not in the codebase yet):

- [ ] `docker-compose.prod.yml` override: production env, no DB port, no source mounts for the
      frontend, ports 80/443, restart policies ([snippet](upgrade.md#production-compose-override))
- [ ] Multi-stage `frontend/Dockerfile` with a `prod` target that runs the built server
      (`node dist/server/entry.mjs`) instead of `astro dev` ([snippet](upgrade.md#frontend-production-image))
- [ ] TLS version of the nginx template ([snippet](domain-and-wildcards.md#nginx-with-tls))
- [ ] Real secrets in `.env` on the server (`APP_KEY`, `DB_PASSWORD`, not the dev `secret`)
