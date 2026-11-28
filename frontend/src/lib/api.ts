// Server-side base URL for the Laravel API, read at runtime (API_URL env var).
// Defaults to the nginx service in docker-compose.
export const API_BASE_URL = (process.env.API_URL || 'http://web:80/api').replace(/\/$/, '');

export interface Page {
  id: number;
  title: string;
  slug: string;
  type?: string | null;
  homepage?: boolean;
  content?: string | null;
  excerpt?: string | null;
  subtitle?: string | null;
  image?: string | null;
  cta_text?: string | null;
  cta_link?: string | null;
  secondary_cta_text?: string | null;
  secondary_cta_link?: string | null;
}

export interface FeaturedLink {
  label: string;
  url: string;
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

export const getPages = async () => (await apiGet<Page[]>('/pages')) ?? [];
export const getPage = (slug: string) => apiGet<Page>(`/pages/${encodeURIComponent(slug)}`);
export const getFeaturedLinks = async (pageId: number) =>
  (await apiGet<FeaturedLink[]>(`/pages/${pageId}/featured`)) ?? [];

/** Plain-text excerpt from CMS HTML, for meta descriptions. */
export function excerpt(html: string, length = 150): string {
  const text = html.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
  return text.length > length ? `${text.slice(0, length).trimEnd()}…` : text;
}
