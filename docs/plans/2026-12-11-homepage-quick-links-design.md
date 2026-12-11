# Homepage quick links — design

## Intent

Give the homepage a set of **quick links**: the places visitors go back to regularly (watch live, give, events, sermons and so on). They should look stylish and modern, not like the pill buttons on feature pages. Promotions (image cards for one-off campaigns) are **not** part of this, but the design must leave room to add them later.

## Goals

- Admins manage homepage quick links the same way they manage featured links on feature pages.
- Quick links render as a frosted-glass "dock" of icon tiles overlapping the bottom of the homepage banner.
- Dragging links in the admin actually saves their order. This fixes an existing bug that also affects feature pages.

## Non-goals

- Promotions or image cards (a later follow-up; see "Room for promotions").
- Changing how feature pages look (they keep their pill buttons and only get the ordering fix).
- Descriptions on quick links.

## Anti-goals

- The dock must not compete with the hero CTAs or the Highlights cards, or make the page feel cluttered.
- It must not break on phones or hide links where people won't find them.

## Approaches considered

| | Approach | Trade-off |
|---|---|---|
| **A (chosen)** | Reuse the `featured_links` table on the homepage page record and add `sort` and `icon` columns | Least new code and one concept for admins. Fixes the ordering bug for feature pages too. Promotions later mean extending the same table. |
| B | A repeater in Site settings (like Highlights) | Simple, but a second "links" concept. The JSON storage makes images and promotions awkward later. |
| C | A new QuickLink model and admin resource | Most flexible, but it duplicates featured links. Too much for the need. |

The visual style chosen from mockups is **A: glass dock overlapping the banner**. The alternatives were a tile grid below the banner and two-column rows with descriptions.

## Design

### Data (backend)

- Migration on `featured_links`:
  - `sort` unsigned int, default 0. The relationship and API order by `sort`, then `id`.
  - `icon` nullable string: a Heroicons name such as `heroicon-o-calendar`. Null (the default) means no icon.
- `FeaturedLink` fillable gains `icon` (and `sort`, via the repeater's `orderColumn('sort')`).
- `Page::featuredLinks()` orders by `sort`.
- `GET /api/pages/{id}/featured` returns `label`, `url`, `icon` and `icon_svg`, ordered. `icon_svg` is the icon's SVG markup, rendered on the backend with blade-icons' `svg()` helper, so the frontend needs no icon library and always matches the admin. It is `null` when there is no icon. Names that aren't real Heroicons fail validation and are never stored.

### Admin (Filament, `PageResource`)

- The featured-links repeater is visible when the page type is **Feature** *or* the page is the **homepage**. On the homepage it is labelled "Quick links".
- `->orderColumn('sort')` so reordering persists.
- Each link row is **edited in place**: Label and URL (both required) and Icon. There's no slide-over or pencil button. The admin-only `name` column is filled from the label on save.
- New **Icon** field in each row: a searchable select of **all Heroicons outline icons** (324, already bundled with Filament through `blade-ui-kit/blade-heroicons`). Each option shows the icon next to its readable name (`allowHtml`). It's optional and **empty by default**. Outline only, so the dock stays visually consistent.
- The URL field accepts site paths such as `/events` as well as full `http(s)` addresses. The current `->url()` rule rejects paths, and that `https://` prefix is removed. Anything else (`javascript:`, bare words) is rejected.
- On the homepage, the number of links is capped at **8** (`maxItems`). Feature pages have no cap (unchanged).

### Icons

- Source: the full **Heroicons outline** set that already ships with Filament. No new backend or frontend dependency.
- **Default is no icon.** A tile without an icon shows letters instead: the link's optional **Letters** value (`badge`, up to 3 characters, e.g. "EV"), or else the label's first letter. Letter tiles get a colour worked out from their letters (a stable hash to a hue, with fixed lightness and chroma so white text stays readable), so links starting with the same letter are easy to tell apart. Icon tiles keep the brand gradient.
- **Custom icons: not built now.** Later, the edit form could take an uploaded SVG or PNG from the existing asset library (for example a nullable `icon_asset_id` that overrides `icon`). The API would return that asset's URL instead, and the dock would render it in the same square. Nothing in this design blocks that.

### Frontend (Astro)

- New `components/Sections/QuickLinks.astro`. `pages/index.astro` fetches the homepage's featured links and renders the dock directly after the banner, before `Highlights`. **With no quick links, the dock is not rendered at all.** There's no empty panel, no overlap margin and no leftover gap, so the homepage looks exactly as it does today. The dock doesn't depend on Highlights: each section shows or hides based only on its own content.
- **Desktop:** a single row inside a frosted panel (`bg-surface/70`, `backdrop-blur`, soft shadow and hairline ring), pulled up with a negative top margin so it overlaps the banner's wave. Each tile is an icon (or the label's first letter when no icon is set) in a brand-gradient rounded square (`primary-light` → `primary`) with the label underneath. Hovering lifts the tile slightly, using transform only.
- **Phones:** the dock wraps into a grid of 3 columns on small phones and 4 on wider ones. All links stay visible, with no horizontal scrolling.
- **Link behaviour:** a URL that starts with `/`, or whose host matches the site's own, opens in the same tab. Anything else gets `target="_blank" rel="noopener noreferrer"`, a small ↗ marker and the screen-reader text "(opens in a new tab)".
- Works in light and dark themes (uses the existing colour tokens) and over both the gradient hero and a banner photo.
- Accessibility: it's a `<nav aria-label="Quick links">` containing a `<ul>`. Icons are `aria-hidden`, tap targets are at least 44px, and focus rings are visible.

### Room for promotions (future, not built now)

Promotions would add optional `image` and `description` columns to `featured_links` (or a `kind` column) and a separate image-card section below the dock. Nothing in this design blocks that.

## Testing

- Backend (Pest, in Docker): the migration adds the columns; the API returns links ordered by `sort` and includes `icon`; the repeater is visible for the homepage and for feature pages, and hidden for other types; icon validation rejects names that aren't Heroicons; `icon_svg` is rendered for a set icon and is null when none is set; the homepage cap is 8.
- Frontend: a build check, plus a manual check of the dock at phone and desktop widths, in both themes, with and without a banner photo.

## Left to the builder

- Exact Tailwind values (blur strength, shadow, overlap distance) to match the mockup.
- How readable names are derived from icon file names (e.g. `academic-cap` → "Academic cap").
- Whether the frontend icon map lives in a `.ts` module or in the component.
