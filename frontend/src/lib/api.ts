// Server-side base URL for the Laravel API, read at runtime (API_URL env var).
// Defaults to the nginx service in docker-compose.
export const API_BASE_URL = (process.env.API_URL || 'http://web:80/api').replace(/\/$/, '');

export interface Asset {
  id: number;
  title: string;
  url: string;
  kind: 'image' | 'document' | 'audio' | 'video' | 'file';
  mime_type: string | null;
  size: number | null;
  original_name: string | null;
  alt_text: string | null;
  description: string | null;
}

/** Embed code (video, map, form...) pasted in the CMS; rendered unescaped. */
export interface Embed {
  id: number;
  title: string;
  code: string;
}

export interface FacebookPageRef {
  id: number;
  label: string;
  link: string | null;
}

export interface FacebookPost {
  id: string;
  message: string | null;
  created_at: string;
  url: string;
  image: string | null;
}

export interface FacebookFeed {
  /** heading: the page's own section heading, or "Latest from <label>". */
  page: { label: string; link: string | null; heading?: string };
  posts: FacebookPost[];
}

export interface Page {
  id: number;
  title: string;
  slug: string;
  type?: string | null;
  homepage?: boolean;
  nav_show?: boolean;
  content?: string | null;
  excerpt?: string | null;
  image?: string | null;
  /** This page's own banner; overrides the site banner from Site settings. */
  banner?: Asset | null;
  cta_text?: string | null;
  cta_link?: string | null;
  secondary_cta_text?: string | null;
  secondary_cta_link?: string | null;
  assets?: Asset[];
  /** At most one embed per page, shown below the content. */
  embed?: Embed | null;
  /** Facebook Page whose latest posts are shown below the content. */
  facebook_page?: FacebookPageRef | null;
}

/** A key fact about the organisation, shown as a card on the homepage. */
export interface Highlight {
  title: string;
  description: string | null;
}

/** Organisation-wide settings managed under Settings → Site settings. */
export interface SiteSettings {
  /** Organisation name: homepage link text (top left), page titles, footer. */
  site_name: string | null;
  logo: Asset | null;
  subtitle: string | null;
  highlights: Highlight[];
  /** Copyright line for the footer, shown after "© <year>". */
  footer_text: string | null;
  /** Hex colours, e.g. #4b1d3f. null = use the stylesheet default. */
  accent_color: string | null;
  accent_color_dark: string | null;
  banner: Asset | null;
  /** Show the banner behind every page title, not just on the homepage. */
  banner_on_all_pages: boolean;
  favicon: Asset | null;
}

export interface FeaturedLink {
  label: string | null;
  url: string | null;
  /** Heroicons outline name, e.g. heroicon-o-calendar; null for no icon. */
  icon?: string | null;
  /** The icon's SVG markup, rendered by the API; null for no icon. */
  icon_svg?: string | null;
  /** Up to 3 characters shown when there's no icon; null means the label's first letter. */
  badge?: string | null;
}

/**
 * A stable hue (0-359) for a letter tile, from its characters (case-insensitive),
 * so tiles like "EV" and "EN" get clearly different colours. FNV-1a hash with a final mix.
 */
export function letterTileHue(text: string): number {
  let hash = 0x811c9dc5;
  for (const char of text.toLowerCase()) {
    hash ^= char.codePointAt(0)!;
    hash = Math.imul(hash, 0x01000193);
  }
  // Final mix (MurmurHash3 fmix32): plain FNV leaves short strings like "EV"/"EN" with near-identical hues.
  hash ^= hash >>> 16;
  hash = Math.imul(hash, 0x85ebca6b);
  hash ^= hash >>> 13;
  hash = Math.imul(hash, 0xc2b2ae35);
  hash ^= hash >>> 16;
  return (hash >>> 0) % 360;
}

/**
 * True when a link leaves this site and should open in a new tab: anything other
 * than a "/path", an absolute URL on the current host, or a mailto:/tel: link
 * (those hand off to the visitor's mail or phone app). Unparseable values count
 * as external.
 */
export function isExternalLink(url: string, current: URL): boolean {
  if (url.startsWith('/') && !url.startsWith('//')) return false;
  if (/^(mailto|tel):/i.test(url)) return false;
  try {
    return new URL(url).host !== current.host;
  } catch {
    return true;
  }
}

/** A post inside a collection page, e.g. /articles/my-post. */
export interface Entry {
  id: number;
  title: string;
  slug: string;
  path: string;
  excerpt: string | null;
  image: string | null;
  published_at: string | null;
  author?: string | null;
  content?: string | null;
}

/** Laravel paginated resource response. */
export interface Paginated<T> {
  data: T[];
  meta: { current_page: number; last_page: number; total: number };
}

/**
 * GET a JSON resource from the API. Returns null (and logs) on network errors or
 * non-2xx responses so pages can render a fallback instead of crashing.
 */
export async function apiGet<T>(path: string): Promise<T | null> {
  const url = `${API_BASE_URL}${path}`;
  try {
    const response = await fetch(url);
    if (response.ok) return (await response.json()) as T;
    if (response.status !== 404) {
      console.error(`API ${url} failed: ${response.status} ${response.statusText}`);
    }
  } catch (error) {
    console.error(`API ${url} unreachable:`, error);
  }
  return null;
}

const emptySettings: SiteSettings = { site_name: null, logo: null, subtitle: null, highlights: [], footer_text: null, accent_color: null, accent_color_dark: null, banner: null, banner_on_all_pages: false, favicon: null };

export const getSettings = async () => (await apiGet<SiteSettings>('/settings')) ?? emptySettings;

/** Site settings, fetched at most once per request: pass `Astro.locals`. */
export const siteSettings = (locals: App.Locals) => (locals.settings ??= getSettings());
export const getPages = async () => (await apiGet<Page[]>('/pages')) ?? [];
export const getPage = (slug: string) => apiGet<Page>(`/pages/${encodeURIComponent(slug)}`);
export const getFeaturedLinks = async (pageId: number) =>
  (await apiGet<FeaturedLink[]>(`/pages/${pageId}/featured`)) ?? [];
export const getEntries = (collectionSlug: string, page = 1) =>
  apiGet<Paginated<Entry>>(`/pages/${encodeURIComponent(collectionSlug)}/entries?page=${page}`);
export const getEntry = async (collectionSlug: string, entrySlug: string) =>
  (await apiGet<{ data: Entry }>(
    `/pages/${encodeURIComponent(collectionSlug)}/entries/${encodeURIComponent(entrySlug)}`,
  ))?.data ?? null;

export const getFacebookPosts = (slug: string) =>
  apiGet<FacebookFeed>(`/pages/${encodeURIComponent(slug)}/facebook-posts`);

/** e.g. "28 November 2026" */
export function formatDate(iso: string | null | undefined): string | null {
  if (!iso) return null;
  return new Date(iso).toLocaleDateString('en-GB', { day: 'numeric', month: 'long', year: 'numeric' });
}

/** Human-readable file size, e.g. 2.4 MB. */
export function fileSize(bytes: number | null | undefined): string {
  if (!bytes) return '';
  const units = ['B', 'KB', 'MB', 'GB'];
  const i = Math.min(Math.floor(Math.log(bytes) / Math.log(1024)), units.length - 1);
  return `${(bytes / 1024 ** i).toFixed(i === 0 ? 0 : 1)} ${units[i]}`;
}

/** Plain-text excerpt from CMS HTML, for meta descriptions. */
export function excerpt(html: string, length = 150): string {
  const text = html.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
  return text.length > length ? `${text.slice(0, length).trimEnd()}…` : text;
}
