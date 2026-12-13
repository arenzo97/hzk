# Portal: website pages in sections (design)

## Intent

Sections are mostly empty in release 1 ("This application is under construction."). HZK Admins want to fill them with useful information that already exists on the public website, for the section's members. The pages are public anyway. This is a quick way in, not access control.

## Goals

- HZK Admins pick published website pages for a section and set their order.
- Members see those pages' **contents shown in the portal**: one card per page, stacked on the section page in the admin's order. (Revised 2026-12-13: the first version only listed links, and the owner expected the contents displayed.)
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

Display approaches (revision):

| | Approach | Trade-off |
|---|---|---|
| **A (chosen)** | Draw each page as a card in the portal: title, banner image, rich content, attachments, and featured links on Feature pages | Feels native and works on phones. Parts the website builds specially (collection post lists, Facebook posts, embeds) get a "View on website" link for now. |
| B | Embed the real website page in a frame | Identical look, but brings the site's header, nav and footer, has awkward frame heights, and is clunky on phones. |
| C | Rich text only | Smallest build, but attachments and links are lost. |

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
- **Portal section page (revised):** one card per visible page (live and top-level), in pivot `sort` order. **Layout (owner):** cards stack in one column on mobile and form a grid on desktop (2 columns from the `md` breakpoint, 3 from `xl`), following the sort order left to right. Each card shows:
  - The **title** as the card heading.
  - The **banner image**, if the page has one.
  - The **rich content**: the page's stored HTML, exactly as the website renders it. It comes from trusted editors, the same as the public site, and is styled with `fi-prose`.
  - **Attachments** (the page's assets) as download links.
  - **Featured links** on Feature pages: label, URL and icon, like the website.
  - **Everything is rendered in the portal, with no links out to the website** (owner, revision 2). Each card renders the same parts as the website, in the same order:
    1. Banner.
    2. Content.
    3. Embed: the stored embed code, trusted admin HTML, as the website renders it.
    4. Facebook posts: from the cached `FacebookPosts` service, the same feed as the website.
    5. Attachments.
    6. Featured links on Feature pages.
    7. On Collection pages, the latest posts (live, newest first, 12 like the website's first page) as a list of title, date, excerpt and image.
  - **Posts open in a large pop-up** over the section page (owner: "like a mini browser"). It has a title bar, a close button and scrollable content showing the post's banner, title, date, author, content and attachments. The post must belong to a visible linked Collection page of this section, otherwise the request is refused.
  - There is no "View on website" link and no "See the full page" line.
  - Hidden pages stay attached. With no visible pages, the "This application is under construction." placeholder stays.
- Reading goes through `App\Portal\Sections\SectionPages`, following the portal's data-ownership rule. `visibleFor()` returns the visible `Page` models, with their banner, assets and featured links eager-loaded, for the cards.

## Tests

- Attach, detach and reorder in admin. A role without `Update:PortalSection` can't do any of them.
- Only published pages can be attached.
- The section page shows one card per visible page in order: title, content HTML, attachments, and featured links on a Feature page. A Collection page lists its latest posts and opens each in a pop-up, with no links to the website. Embeds are reduced to https iframes and page and post content is sanitised.
- An unpublished page is hidden. A deleted page is removed.
- The placeholder shows only when there are no visible pages.
- A non-member still gets a 404.

## Left to the builder

- The exact markup and styling of the cards (use the `portal.css` card styles).
- The relation-manager column layout.
