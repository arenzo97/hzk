// src/middleware.ts
//
// Checks every incoming request against the CMS redirects table before any
// page renders. Redirects take priority over pages; the CMS prevents a
// redirect and a page from sharing a path.

import { defineMiddleware } from 'astro:middleware';

const API_BASE_URL = 'http://web:80/api';
const LOOKUP_TIMEOUT_MS = 1500;

// Requests that can never be a redirect: static assets and Astro internals.
const SKIP_PATTERN = /^\/(_astro|_image|favicon)|\.[a-z0-9]+$/i;

export const onRequest = defineMiddleware(async (context, next) => {
  const { pathname } = context.url;

  if (pathname === '/' || SKIP_PATTERN.test(pathname)) {
    return next();
  }

  try {
    const response = await fetch(
      `${API_BASE_URL}/redirects/resolve?path=${encodeURIComponent(pathname)}`,
      {
        headers: { Accept: 'application/json' },
        signal: AbortSignal.timeout(LOOKUP_TIMEOUT_MS),
      },
    );

    if (response.ok) {
      const { destination_url, status_code } = await response.json();
      const status = status_code === 301 ? 301 : 302;

      return new Response(null, {
        status,
        headers: {
          Location: destination_url,
          // Keep temporary redirects from being cached so edits apply at once.
          'Cache-Control': status === 301 ? 'public, max-age=3600' : 'no-store',
        },
      });
    }
  } catch (error) {
    // If the lookup fails, render the page normally instead of failing the request.
    console.error(`Redirect lookup failed for ${pathname}:`, error);
  }

  return next();
});
