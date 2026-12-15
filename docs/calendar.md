# Calendar

The Calendar is the hub of a section page in the [members' portal](portal.md). It lists the section's **entries** (events with a date, optional times, title and venue, plus holidays) and replaces the old Rotas tab; the Rotas button stays. A section sees only the entries linked to it, plus holidays.

- **Entries and series.** Section managers add entries for their section; an entry can be one-off or part of a recurring **series**. The Laravel scheduler (a cron entry running `php artisan schedule:run` every minute) runs `calendar:extend-series` daily, which keeps every series 12 months ahead.
- **Modules.** Portal Admins use the **Calendar settings** tab to manage the section's modules: a **Rota** module (on by default) showing the published rota for each entry, and any number of **text** modules (for example Setlist or Setup). Text is rich text with links; only `http`, `https` and `mailto` links are kept and they open in a new tab. Modules are private to the section unless shared with chosen sections; sharing is one-way.
- **Rotas.** A rota picks the entries it covers, and a rota manager can create a section entry from inside the rota. Only published rota data reaches the calendar, never drafts. If an entry moves, every rota on it follows.
- **Demo portal data.** `docker compose exec -T backend php artisan db:seed --class=PortalDemoSeeder` fills a development portal with sample sections, people, calendar entries and rotas. It uses fake `@example.test` emails, sends nothing, is safe to run again and refuses to run in production.
- **Permission.** `Manage:CalendarEntry` lets a role manage shared entries and holidays in the portal and from **Admin → Portal → Calendar**. Grant it on the Roles screen; `super_admin` has it.
