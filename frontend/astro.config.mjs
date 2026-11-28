import { defineConfig } from 'astro/config';
import node from '@astrojs/node';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
  output: 'server',
  adapter: node({
    mode: 'standalone',
  }),
  server: {
    host: true,
    port: 4321,
    // Served behind nginx as hzk.test / www.hzk.test locally (leading dot = domain + subdomains).
    allowedHosts: [`.${process.env.APP_DOMAIN || 'hzk.test'}`],
  },
  vite: {
    plugins: [tailwindcss()],
  },
});
