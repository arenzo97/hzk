#!/usr/bin/env bash
# Local HTTPS certificate for the dev stack, for testing sign-in providers that only accept
# https:// redirect URIs (Microsoft Entra allows http:// only for localhost).
#
# Usage:  scripts/setup-local-https.sh             # $APP_DOMAIN, default hzk.test
#         scripts/setup-local-https.sh myapp.test  # any other local domain
#
# Needs mkcert (https://github.com/FiloSottile/mkcert): sudo pacman -S mkcert, brew install mkcert,
# or apt install mkcert. Safe to run again: it regenerates the certificate.
set -euo pipefail

DOMAIN=${1:-${APP_DOMAIN:-hzk.test}}
CERTS="$(cd "$(dirname "$0")/.." && pwd)/backend/docker/nginx/certs"

if ! command -v mkcert >/dev/null; then
  echo "mkcert not found. Install it first (see the header of this script)."
  exit 1
fi

echo "Running 'mkcert -install': this adds mkcert's local certificate authority to your"
echo "system and browser trust stores (it may ask for your password)."
mkcert -install

mkdir -p "$CERTS"
mkcert -cert-file "$CERTS/local.pem" -key-file "$CERTS/local-key.pem" "$DOMAIN" "*.$DOMAIN" "admin.$DOMAIN"

echo
echo "Certificate written to $CERTS."
echo "Add these lines to .env:"
echo
echo "  LOCAL_SCHEME=https"
echo "  LOCAL_NGINX_TEMPLATES=templates-https"
echo
echo "Then: docker compose up -d --force-recreate web backend"
