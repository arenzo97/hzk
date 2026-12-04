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
| Public IP / Elastic IP | 3.9.189.87 | is it an Elastic IP? `[ ]` yes `[x]` no |
| App port | 8000 | is anything on 80/443? |
| OS / version | [ec2-user@ip-172-31-13-3 ~]$ cat /etc;os-release;NAME="Amazon Linux";VERSION="2023";ID="amzn";ID_LIKE="fedora";VERSION_ID="2023";PLATFORM_ID="platform:al2023";PRETTY_NAME="Amazon Linux 2023";ANSI_COLOR="0;33";CPE_NAME="cpe:2;3:o:amazon:amazon_linux:2023";HOME_URL="https://aws.amazon.com/linux/";BUG_REPORT_URL="https://github.com;amazonlinux/amazon-linux-2023";SUPPORT_END="2028-03-15" | `cat /etc/os-release` |
| How it runs | | Docker Compose / systemd / gunicorn ... |
| Database (engine, size) | | |
| Media folder location + size | | `du -sh` |
| Security group rules | | |
| SSH key / who has access | | |
| Other AWS resources tied to it (S3, RDS, snapshots, IAM) | S3 bucket `jlwc.org.uk` (static website, behind the `www` CNAME); check for snapshots, AMIs, security groups, key pairs | these need cleaning up at decommission |
| Monthly cost | | |

## 2. Domain and DNS

| Item | Value | Notes |
|---|---|---|
| Domain(s) | jlwc.org.uk| apex + any others (.org.uk / .com?) |
| Registrar | | (Nominet .uk; check who renews it) |
| DNS host | **Microsoft 365** (ns1–4.bdm.microsoftonline.com) | edit in M365 admin centre > Settings > Domains |
| Who has login access | | |
| Current A / CNAME records (`@`, `www`, others) | `@` A 3.9.189.87 · `www` CNAME `jlwc.org.uk.s3-website.eu-west-2.amazonaws.com` (returns 403, broken) · no `admin` | at cutover: `@` A and `admin` A -> new Elastic IP; `www` CNAME -> `jlwc.org.uk` (or A -> new IP) |
| TTL on `@` / `www` | | lower to 300 a day before cutover |

Every hostname the old site answers on (each needs a decision):

| Hostname | Keep on new site? | Notes |
|---|---|---|
| `<domain>` | `[x]` | new site: 301 to `www.` |
| `www.<domain>` | `[x]` | new site: canonical host (apex 301s here) |
| `admin.<domain>` | new | Filament admin |
| | `[ ]` | |

## 3. Email (must not break)

Records to leave **untouched** when changing A records. Copy them here as a backup.

| Type | Name | Value |
|---|---|---|
| MX | `@` | `0 jlwc-org-uk.mail.protection.outlook.com` |
| TXT (SPF) | `@` | `v=spf1 include:spf.protection.outlook.com -all` |
| TXT (DMARC) | `_dmarc` | none (optional later improvement, unrelated to the move) |
| CNAME (autodiscover) | `autodiscover` | `autodiscover.outlook.com` |
| TXT (verification) | `@` | `google-site-verification=…` (Search Console) and `mscid=…` (Microsoft 365) |

All checked via public DNS on 2026-11-28. None of these change during the move.

- [ ] Does the old site send any email (contact form, notifications)? If yes, via what? no

## 4. TLS / HTTPS

| Item | Value |
|---|---|
| Does the old site serve HTTPS? | yes, but the cert **expired 2026-11-28 09:39 GMT**, so visitors currently get a browser warning |
| Cert issuer and expiry | Let's Encrypt, apex only (no `www.`), expired 2026-11-28 |
| Renewal method (certbot cron, Caddy, none) | certbot, renewal failing; not worth fixing, the new site replaces it |
| HSTS header sent? (`curl -sI https://<domain> \| grep -i strict`) | no |
| `includeSubDomains` / `preload` in HSTS? | n/a (no HSTS), so nothing constrains the new setup |

## 5. URLs and redirects

Captured in `redirects.csv`; re-enter by hand in Filament > Redirects after go-live:

- [ ] `/newgen` → ChurchSuite event
- [ ] `/qr` → Canva connect page
- [ ] `/qr/donation` → lovegiving.co.uk/jlwc
- [ ] `/qr/eg` → Canva East Grinstead connect page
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
- [ ] Anything else in the media folder worth keeping: I'll download these separately or create new ones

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

- [ ] Charity number shown? 1131597
- [ ] Privacy policy / cookie notice: we're not tracking yet
- [ ] Safeguarding policy / contact: ^
- [ ] Accessibility statement: ^
- [ ] Copyright / footer text: JLWC

## 10. People

| Who | Role on old site | Needs a Filament account | Created |
|---|---|---|---|
| | | `[ ]` | `[ ]` |
| | | `[ ]` | `[ ]` |

## 11. Teardown (in this order)

The old IP 3.9.189.87 is **not** an Elastic IP: once the instance stops, AWS gives that IP to
someone else, and anything still pointing at it would serve their content. The same goes for the
S3 bucket behind `www`. So **move DNS first, delete second.**

- [ ] Download anything you want from the old site (logos, photos, PDFs) while it still runs
- [ ] New site live and checked on `https://jlwc.org.uk`, `https://www.jlwc.org.uk` and `https://admin.jlwc.org.uk`
- [ ] In M365 DNS: `@` A -> new Elastic IP, `admin` A -> new Elastic IP, `www` CNAME changed from the S3 endpoint to `jlwc.org.uk`
- [ ] `resolvectl query jlwc.org.uk` and `resolvectl query www.jlwc.org.uk` show the new IP (wait out the TTL)
- [ ] Then: terminate the old instance (no Elastic IP to release)
- [ ] Then: empty and delete the S3 bucket `jlwc.org.uk` (only once `www` no longer points at it)
- [ ] Clean up leftovers in eu-west-2: EBS volumes and snapshots, AMIs, the old security group, the key pair, any IAM user/role made for it
- [ ] Billing checked the following month

## Open questions for Claude

I will manually re-enter redirects-
