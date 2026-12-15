# Local HTTPS

Microsoft Entra only accepts `https://` redirect URIs (apart from `http://localhost`), so testing Microsoft sign-in locally needs HTTPS. It is off by default.

1. Install [mkcert](https://github.com/FiloSottile/mkcert), then run `scripts/setup-local-https.sh` (or `scripts/setup-local-https.sh myapp.test`). It trusts mkcert's local certificate authority and writes a certificate to `backend/docker/nginx/certs/` (git-ignored).
2. Add to the root `.env`:

   ```
   LOCAL_SCHEME=https
   LOCAL_NGINX_TEMPLATES=templates-https
   ```

3. `docker compose up -d --force-recreate web backend`. The admin panel is now at https://admin.hzk.test and the site at https://hzk.test; plain `http://` redirects there.
4. In Entra, use a **separate dev app registration** (not the production one) with the redirect URIs `https://admin.hzk.test/auth/oauth/callback/microsoft` and `https://admin.hzk.test/integrations/microsoft/link/callback`.

To go back to HTTP, remove the two lines from `.env` and run step 3 again.

See [Microsoft 365](integrations/microsoft-365.md) for the rest of the sign-in setup.
