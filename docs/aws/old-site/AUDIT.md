# Old site audit (Wagtail on EC2)

Fill this in while going through the old site, before cutover. Anything marked **Needed on new site** has to exist (or be deliberately dropped) before DNS moves.
Don't paste passwords, keys or `.env` values here: this file lives in the repo.

Legend: `[ ]` to check · `[x]` done · `[-]` deliberately dropped

---

## 1. Server facts

| Item | Value | Notes |
|---|---|---|
| Region | eu-west-2 (London) | from `redirects.csv` |
| Instance type | t2.micro | new box will match |
| Public IP / Elastic IP | 3.9.189.87 | is it an Elastic IP? `[ ]` yes `[ ]` no |
| App port | 8000 | is anything on 80/443? |
| OS / version | | `cat /etc/os-release` |
| How it runs | | Docker Compose / systemd / gunicorn ... |
| Database (engine, size) | | |
| Media folder location + size | | `du -sh` |
| Security group rules | | |
| SSH key / who has access | | |
| Other AWS resources tied to it (S3, RDS, snapshots, IAM) | | these need cleaning up at decommission |
| Monthly cost | | |

## 2. Domain and DNS

| Item | Value | Notes |
|---|---|---|
| Domain(s) | | apex + any others (.org.uk / .com?) |
| Registrar | | |
| DNS host | | Microsoft 365 / Azure DNS / other |
| Who has login access | | |
| Current A / CNAME records (`@`, `www`, others) | | |
| TTL on `@` / `www` | | lower to 300 a day before cutover |

Every hostname the old site answers on (each needs a decision):

| Hostname | Keep on new site? | Notes |
|---|---|---|
| `<domain>` | `[ ]` | |
| `www.<domain>` | `[ ]` | new site: 301 to apex |
| `admin.<domain>` | new | Filament admin |
| | `[ ]` | |

## 3. Email (must not break)

Records to leave **untouched** when changing A records. Copy them here as a backup.

| Type | Name | Value |
|---|---|---|
| MX | | |
| TXT (SPF) | | |
| TXT (DMARC) | | |
| CNAME (DKIM / autodiscover) | | |
| TXT (domain verification: Microsoft, Google, etc.) | | |

- [ ] Does the old site send any email (contact form, notifications)? If yes, via what? ______

## 4. TLS / HTTPS

| Item | Value |
|---|---|
| Does the old site serve HTTPS? | |
| Cert issuer and expiry | |
| Renewal method (certbot cron, Caddy, none) | |
| HSTS header sent? (`curl -sI https://<domain> \| grep -i strict`) | |
| `includeSubDomains` / `preload` in HSTS? | if yes, tell Claude: every subdomain must serve HTTPS |

## 5. URLs and redirects

Already captured in `redirects.csv` and imported by `OldSiteRedirectsSeeder`:

- [x] `/newgen` → ChurchSuite event
- [x] `/qr` → Canva connect page
- [x] `/qr/donation` → lovegiving.co.uk/jlwc
- [x] `/qr/eg` → Canva East Grinstead connect page
- [-] `/` → old EC2 host :8000 (not carried over)

Check:
- [ ] Any other short links printed on flyers, banners or QR codes? ______
- [ ] Is each destination still correct (ChurchSuite event may have ended)?
- [ ] Top pages from search / analytics (keep these URLs alive or redirect them):

| Old URL | New URL / redirect target | Done |
|---|---|---|
| | | `[ ]` |
| | | `[ ]` |
| | | `[ ]` |

## 6. Content inventory

The old content is being re-created by hand in Filament, so list what needs re-entering.

| Old page / section | Needed on new site | New page slug | Re-entered |
|---|---|---|---|
| Homepage: Who we are | `[ ]` | `/` | `[ ]` |
| Homepage: Statement of Faith blurb | `[ ]` | | `[ ]` |
| Statement of Faith (full page or PDF) | `[ ]` | | `[ ]` |
| Living Groups | `[ ]` | | `[ ]` |
| Congregations: Brighton (Brighthelm Centre, BN1 1YD) | `[ ]` | | `[ ]` |
| Congregations: Eastbourne (Pebsham Hall, TN40 2SW) | `[ ]` | | `[ ]` |
| Congregations: East Grinstead (Jubilee Community Centre, RH19 2HL) | `[ ]` | | `[ ]` |
| Service times (Sundays 15:00) | `[ ]` | | `[ ]` |
| Events | `[ ]` | | `[ ]` |
| Sermons / livestreams | `[ ]` | | `[ ]` |
| | `[ ]` | | `[ ]` |

Assets to download from the old site before it goes:
- [ ] Logo(s) (SVG/PNG)
- [ ] Favicon
- [ ] Banner / hero images
- [ ] Congregation photos
- [ ] PDFs (Statement of Faith, forms, newsletters)
- [ ] Anything else in the media folder worth keeping: ______

## 7. Links and integrations

| Item | URL / ID | On new site |
|---|---|---|
| Facebook | | `[ ]` |
| Instagram | | `[ ]` |
| YouTube | | `[ ]` |
| ChurchSuite (events, sign-ups) | jesuslivingwaterchurch.churchsuite.com | `[ ]` |
| Giving (lovegiving.co.uk/jlwc) | | `[ ]` |
| Canva connect pages | jlwcuk-connect.my.canva.site | `[ ]` |
| Livestream embed | | `[ ]` |
| Maps embeds (per congregation) | | `[ ]` |
| Contact form / email address shown | | `[ ]` |
| Analytics (GA / Plausible / none) | | `[ ]` |
| Google Search Console / Bing verification | | `[ ]` |
| Embedded widgets / third-party scripts | | `[ ]` |

## 8. SEO and sharing

- [ ] Page titles and meta descriptions worth reusing: ______
- [ ] `robots.txt` contents: ______
- [ ] Sitemap URL (and is it submitted in Search Console?): ______
- [ ] Social share image (Open Graph): ______
- [ ] Google Business Profile listings link to: ______

## 9. Legal and safeguarding

- [ ] Charity number shown? ______
- [ ] Privacy policy / cookie notice: ______
- [ ] Safeguarding policy / contact: ______
- [ ] Accessibility statement: ______
- [ ] Copyright / footer text: ______

## 10. People

| Who | Role on old site | Needs a Filament account | Created |
|---|---|---|---|
| | | `[ ]` | `[ ]` |
| | | `[ ]` | `[ ]` |

## 11. Decommission (after the new site has been stable for about a week)

- [ ] Final screenshots / `wget --mirror` of the old site kept somewhere (optional, as a reference)
- [ ] Old instance stopped
- [ ] DNS records pointing at 3.9.189.87 removed **before** releasing its Elastic IP
- [ ] Old instance terminated, Elastic IP released, old snapshots / S3 / IAM cleaned up
- [ ] Billing checked the following month

## Open questions for Claude

-
