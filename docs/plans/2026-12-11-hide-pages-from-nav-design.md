# HZK-59 Hide/show pages in navigation — design

## Intent

As a website admin, I want to keep a page live but leave it out of the main menu, so it can only be reached via a link (from another page, a highlight, an email...).

Today the header lists every live top-level page except the homepage; the only way to drop one is to unpublish it, which also 404s its URL.

## Goals

- Per-page "Show in menu" toggle for top-level pages.
- Hidden pages stay reachable at their URL.
- Existing pages keep their current behaviour (shown).

## Non-goals

- `noindex` / hiding from search engines — link-only pages may still be indexed. Possible future option.
- A menu builder (custom ordering, external links, nesting).
- Entries — they never appear in the menu.

## Approaches

1. **Boolean `nav_show` column on `pages` (chosen).** Smallest change, obvious to admins, no API change.
2. Separate menu builder — far larger than the story needs.
3. Convention-based hiding (slug prefix etc.) — fragile and undiscoverable.

## Design

- **Migration:** add `nav_show` boolean, default `true`, to `pages`.
- **Model (`Page`):** add to `$fillable`, cast to `boolean`.
- **Filament form (`PageResource`):** Yes/No `ToggleButtons` "Show in menu" in the **Page options** section (already hidden for the homepage). Helper text: "Hidden pages are still reachable by their link." Default `true`.
- **Filament table:** icon column for menu visibility.
- **API:** unchanged; `GET /pages` already returns all columns, `GET /pages/{slug}` still serves hidden pages.
- **Frontend:** add `nav_show` to the `Page` type in `frontend/src/lib/api.ts`; `Header.astro` also filters out `nav_show === false`.
- **Tests (Pest):** new pages default to shown; hidden page still served by slug; index exposes `nav_show`.

## Left to the builder

Exact icon choice and column placement in the admin table.
