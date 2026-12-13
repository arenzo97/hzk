# Portal: website pages in sections (design)

## Intent

Sections are mostly empty in release 1 ("This application is under construction."). HZK Admins want to fill them with useful information that already exists on the public website, for the section's members. The pages are public anyway. This is a quick way in, not access control.

## Goals

- HZK Admins pick published website pages for a section and set their order.
- Members see those pages listed on the section page, each opening on the public site.
- Links never go stale: a renamed slug follows, an unpublished page disappears, and a deleted page is removed.

## Non-goals and anti-goals

- No free-text or outside URLs. Those belong to **app links**, a later stage.
- No member-only pages. Linking doesn't hide anything, and the pages stay public.
- Collection posts can't be linked, only pages.
- Portal Admins don't manage the links. Only HZK Admins do (in admin).

## Approaches

| | Approach | Trade-off |
|---|---|---|
| **A (chosen)** | Pick existing website pages for each section (pivot table) | Can't break. Website pages only. |
| B | Free links (label and URL) | Flexible, but breaks silently when slugs change. Overlaps with app links. |
| C | Both in one list | Most flexible, but blurs into app links before they're designed. |

## Design

- **Data:** pivot table `portal_section_page`:
  - `portal_section_id` and `page_id`, both cascading on delete.
  - `sort` (unsigned int).
  - Timestamps.
  - Unique on (`portal_section_id`, `page_id`).
  - Relations: `PortalSection::pages()` ordered by `sort`, and `Page::portalSections()`.
- **Website address:** new `config('portal.site_url')` from env `SITE_URL`. Compose sets it from `APP_DOMAIN`: `${LOCAL_SCHEME:-http}://${APP_DOMAIN}` locally, `https://www.${APP_DOMAIN}` in production (matching `ASSETS_PUBLIC_URL`). A page's URL is `<site_url>/<slug>`, or `<site_url>/` for the homepage.
- **Admin** (Admin → Portal → Sections → edit): a **Website pages** relation manager.
  - Attach published pages through a searchable select.
  - Detach.
  - Drag to reorder.
  - Gated by `Update:PortalSection`, like Members.
- **Portal section page:**
  - When the section has at least one linked page that is still published, show a **Website pages** list, ordered by `sort`. Each item shows the page title and opens `<site_url>/<slug>` in a new tab (`rel="noopener"`) with an external-link marker.
  - Unpublished pages are hidden but stay attached.
  - With no visible pages, the "This application is under construction." placeholder stays.
- Reading goes through a small service, `App\Portal\Sections\SectionPages::visibleFor(PortalSection)`, following the portal's data-ownership rule.

## Tests

- Attach, detach and reorder in admin. A role without `Update:PortalSection` can't do any of them.
- Only published pages can be attached.
- The section page lists visible pages in order, with the correct URLs (including the homepage `/`) and a new-tab target.
- An unpublished page is hidden. A deleted page is removed.
- The placeholder shows only when there are no visible pages.
- A non-member still gets a 404.

## Left to the builder

- The exact markup and styling of the list (use the `portal.css` card or list styles).
- The relation-manager column layout.
