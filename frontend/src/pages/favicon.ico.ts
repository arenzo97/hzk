// src/pages/favicon.ico.ts
//
// Browsers, feed readers and bookmark tools request /favicon.ico directly,
// ignoring the <link rel="icon"> in the page head. Send them to the favicon
// chosen under Site settings → Browser.

import type { APIRoute } from 'astro';
import { siteSettings } from '../lib/api';

export const GET: APIRoute = async ({ locals, redirect }) => {
  const { favicon } = await siteSettings(locals);

  if (!favicon?.url) {
    return new Response(null, { status: 404 });
  }

  const response = redirect(favicon.url, 302);
  // Short cache so a newly chosen favicon shows up quickly.
  response.headers.set('Cache-Control', 'public, max-age=300');
  return response;
};
