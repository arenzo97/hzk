# API

Read-only JSON, served by Laravel on the admin host under `/api` and called server-side by Astro at `http://web/api`.

| Endpoint | Returns |
|---|---|
| `GET /api/pages` | Published top-level pages |
| `GET /api/pages/{slug}` | One page with its attachments |
| `GET /api/pages/{id}/featured` | Featured links for a Feature page |
| `GET /api/pages/{slug}/entries` | Live posts in a collection, newest first |
| `GET /api/pages/{slug}/entries/{entry}` | One post |
| `GET /api/redirects/resolve?path=/join` | Where a short link should go |
| `GET /api/settings` | Site settings (name, colours, banner, highlights, footer) |
| `GET /up` | Health check |
