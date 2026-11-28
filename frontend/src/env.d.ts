declare namespace App {
  interface Locals {
    /** Site settings for this request, fetched once and shared by every component (see siteSettings()). */
    settings?: Promise<import('./lib/api').SiteSettings>;
  }
}
