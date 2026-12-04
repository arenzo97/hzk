#!/usr/bin/env bash
#
# Deploy the latest main to the production server (see docs/aws/upgrade.md).
#
# Run on the server:
#   /opt/app/scripts/deploy.sh             deploy origin/main
#   /opt/app/scripts/deploy.sh --backup    take a database dump first
#   /opt/app/scripts/deploy.sh --shield-generate
#                                          also create any new Shield permissions
#                                          (alias: --shield:generate-all); use when a
#                                          release adds a resource or policy ability
#   Options can be combined, e.g. --backup --shield-generate
#
# Steps: pull, build images (site stays up), short maintenance window while
# containers restart, composer install, migrate, [Shield permissions],
# rebuild caches, smoke test.

set -euo pipefail

APP_DIR="${APP_DIR:-/opt/app}"
BRANCH="${BRANCH:-main}"
BACKUP=false
SHIELD_GENERATE=false

for arg in "$@"; do
  case "$arg" in
    --backup) BACKUP=true ;;
    --shield-generate|--shield:generate-all) SHIELD_GENERATE=true ;;
    -h|--help) sed -n '2,16p' "$0"; exit 0 ;;
    *) echo "Unknown option: $arg" >&2; exit 1 ;;
  esac
done

dc() {
  docker compose -f "$APP_DIR/docker-compose.yml" -f "$APP_DIR/docker-compose.prod.yml" "$@"
}

step() { printf '\n==> %s\n' "$*"; }

cd "$APP_DIR"

APP_DOMAIN="$(grep -E '^APP_DOMAIN=' .env | cut -d= -f2- | tr -d '"'"'"'')"
if [ -z "$APP_DOMAIN" ]; then
  echo "APP_DOMAIN is not set in $APP_DIR/.env" >&2
  exit 1
fi

if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
  echo "Local changes in $APP_DIR; commit or discard them first:" >&2
  git status --short --untracked-files=no >&2
  exit 1
fi

PREVIOUS="$(git rev-parse --short HEAD)"

if $BACKUP; then
  step "Backing up the database"
  DUMP="$HOME/pre-deploy-$(date +%F-%H%M).dump"
  dc exec -T db pg_dump -U postgres -Fc church > "$DUMP"
  echo "Saved $DUMP"
fi

step "Updating code ($BRANCH)"
git fetch origin "$BRANCH"
git checkout "$BRANCH"
git merge --ff-only "origin/$BRANCH"
CURRENT="$(git rev-parse --short HEAD)"
echo "$PREVIOUS -> $CURRENT"
git log --oneline "$PREVIOUS..$CURRENT" || true

step "Building images (site stays up)"
dc build --pull

step "Restarting containers"
dc exec -T backend php artisan down --retry=30 || true
dc up -d --remove-orphans
# Backend code is bind-mounted, so its container may not be recreated;
# restart it so PHP drops any cached old code.
dc restart backend
# nginx renders its config from the mounted templates only when the container
# starts, and editing a template doesn't make `up -d` recreate it, so restart it
# to pick up template changes (e.g. new locations).
dc restart web

step "Updating backend"
dc exec -T backend composer install --no-dev --optimize-autoloader --no-interaction
dc exec -T backend php artisan migrate --force
if $SHIELD_GENERATE; then
  # Permissions only: never regenerate the policy files, which have custom rules.
  dc exec -T backend php artisan shield:generate --all --panel=admin --option=permissions
fi
dc exec -T backend php artisan optimize
dc exec -T backend php artisan filament:optimize
dc exec -T backend php artisan up

step "Cleaning up old images"
docker image prune -f >/dev/null

step "Smoke test"
sleep 3
dc ps
FAILED=false
for url in "https://$APP_DOMAIN/" "https://www.$APP_DOMAIN/" "https://admin.$APP_DOMAIN/up"; do
  # -L: the bare domain redirects to www.
  code="$(curl -sL -o /dev/null -w '%{http_code}' --max-time 15 "$url" || true)"
  printf '%s %s\n' "$code" "$url"
  [ "$code" = "200" ] || FAILED=true
done

if $FAILED; then
  echo
  echo "Smoke test failed. Check: dc logs --since 10m backend frontend web" >&2
  echo "To roll back to $PREVIOUS, follow docs/aws/upgrade.md (Rollback) with: git checkout $PREVIOUS" >&2
  exit 1
fi

echo
echo "Deployed $CURRENT (was $PREVIOUS)."
