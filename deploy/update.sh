#!/usr/bin/env bash
# Lumée — publish new code (or apply .env changes) on a server set up with deploy/install.sh. Run as root:
#
#   sudo bash /var/www/lumee/deploy/update.sh
#
# Pulls the branch, installs dependencies, migrates, rebuilds the admin, refreshes caches and restarts the
# queue workers so they run the new code. The store stays online (no maintenance mode for usual updates).
set -euo pipefail

APP_DIR="${APP_DIR:-/var/www/lumee}"
BRANCH="${BRANCH:-main}"
say() { printf '\n\033[1;32m==> %s\033[0m\n' "$*"; }
[ "$(id -u)" -eq 0 ] || { echo "Run as root (sudo)."; exit 1; }

say "Code"
git config --global --add safe.directory "${APP_DIR}" >/dev/null 2>&1 || true
git -C "${APP_DIR}" fetch --quiet origin "${BRANCH}"
BEFORE="$(git -C "${APP_DIR}" rev-parse HEAD)"
git -C "${APP_DIR}" checkout --quiet "${BRANCH}"
git -C "${APP_DIR}" pull --quiet --ff-only origin "${BRANCH}"
AFTER="$(git -C "${APP_DIR}" rev-parse HEAD)"
git -C "${APP_DIR}" log --oneline "${BEFORE}..${AFTER}" | head -20 || true

say "Backend"
cd "${APP_DIR}/backend"
php "${APP_DIR}/tools/composer.phar" install --no-dev --optimize-autoloader --no-interaction --quiet
php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan view:cache

if [ ! -f "${APP_DIR}/admin/dist/index.html" ] || ! git -C "${APP_DIR}" diff --quiet "${BEFORE}" "${AFTER}" -- admin; then
	say "Admin build"
	cd "${APP_DIR}/admin"
	npm ci --no-audit --no-fund --loglevel=error
	npm run build --silent
else
	say "Admin unchanged, build skipped"
fi

say "Restart"
chown -R www-data:www-data "${APP_DIR}"
systemctl reload "php8.2-fpm"
cd "${APP_DIR}/backend"
php artisan queue:restart >/dev/null
supervisorctl update >/dev/null || true

say "Launch check"
sudo -u www-data php artisan lumee:launch-check || true
