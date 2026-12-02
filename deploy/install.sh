#!/usr/bin/env bash
# Lumée — one-command install on a fresh Ubuntu 22.04 / 24.04 server (run as root).
#
#   curl -fsSL https://raw.githubusercontent.com/jakonwang/lumee/main/deploy/install.sh -o install.sh
#   sudo DOMAIN=yourbrand.com EMAIL=you@example.com bash install.sh
#
# Installs PHP 8.2 (php-fpm), MySQL, Node 20, Caddy (automatic HTTPS), Supervisor; clones the code to
# /var/www/lumee; writes a production .env with a random database password; migrates; builds the admin; sets up
# the queue workers, the scheduler (cron) and the firewall. Safe to run again: it keeps an existing .env and database.
#
# Before running, point these DNS records at the server's public IP (A records):
#   yourbrand.com, *.yourbrand.com (store subdomains, incl. admin. and stores.)
set -euo pipefail

DOMAIN="${DOMAIN:?Set DOMAIN, e.g. DOMAIN=yourbrand.com}"
EMAIL="${EMAIL:?Set EMAIL for certificate notices, e.g. EMAIL=you@example.com}"
REPO="${REPO:-https://github.com/jakonwang/lumee.git}"
BRANCH="${BRANCH:-main}"
APP_DIR="${APP_DIR:-/var/www/lumee}"
DB_NAME="${DB_NAME:-lumee_saas}"
DB_USER="${DB_USER:-lumee}"
PHP="8.2"
FPM_SOCK="/run/php/php${PHP}-fpm.sock"

say() { printf '\n\033[1;32m==> %s\033[0m\n' "$*"; }
[ "$(id -u)" -eq 0 ] || { echo "Run as root (sudo)."; exit 1; }
. /etc/os-release
[ "${ID:-}" = "ubuntu" ] || { echo "This script supports Ubuntu 22.04 / 24.04 only."; exit 1; }
export DEBIAN_FRONTEND=noninteractive

say "System packages"
apt-get update -y
apt-get install -y software-properties-common ca-certificates curl gnupg git unzip ufw supervisor cron mysql-server debian-keyring debian-archive-keyring apt-transport-https

say "PHP ${PHP}"
if ! command -v "php${PHP}" >/dev/null 2>&1; then
	add-apt-repository -y ppa:ondrej/php
	apt-get update -y
fi
apt-get install -y "php${PHP}-fpm" "php${PHP}-cli" "php${PHP}-mysql" "php${PHP}-mbstring" "php${PHP}-xml" "php${PHP}-curl" \
	"php${PHP}-zip" "php${PHP}-gd" "php${PHP}-intl" "php${PHP}-bcmath" "php${PHP}-exif" "php${PHP}-sqlite3"
sed -i 's/^upload_max_filesize.*/upload_max_filesize = 20M/; s/^post_max_size.*/post_max_size = 25M/; s/^memory_limit.*/memory_limit = 512M/' "/etc/php/${PHP}/fpm/php.ini"
systemctl enable --now "php${PHP}-fpm"

say "Node 20"
if ! command -v node >/dev/null 2>&1 || [ "$(node -v | cut -d. -f1 | tr -d v)" -lt 20 ]; then
	curl -fsSL https://deb.nodesource.com/setup_20.x | bash -
	apt-get install -y nodejs
fi

say "Caddy"
if ! command -v caddy >/dev/null 2>&1; then
	curl -1sLf https://dl.cloudsmith.io/public/caddy/stable/gpg.key | gpg --dearmor -o /usr/share/keyrings/caddy-stable-archive-keyring.gpg
	curl -1sLf https://dl.cloudsmith.io/public/caddy/stable/debian.deb.txt > /etc/apt/sources.list.d/caddy-stable.list
	apt-get update -y
	apt-get install -y caddy
fi

say "Code (${REPO} ${BRANCH} → ${APP_DIR})"
git config --global --add safe.directory "${APP_DIR}"   # the checkout belongs to www-data after the first run
if [ -d "${APP_DIR}/.git" ]; then
	git -C "${APP_DIR}" fetch --quiet origin "${BRANCH}"
	git -C "${APP_DIR}" checkout --quiet "${BRANCH}"
	git -C "${APP_DIR}" pull --quiet --ff-only origin "${BRANCH}"
else
	mkdir -p "$(dirname "${APP_DIR}")"
	git clone --quiet --branch "${BRANCH}" "${REPO}" "${APP_DIR}"
fi
cd "${APP_DIR}/backend"

say "Database"
systemctl enable --now mysql
if [ ! -f .env ]; then
	DB_PASS="$(openssl rand -hex 16)"
	mysql -e "CREATE DATABASE IF NOT EXISTS \`${DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
	mysql -e "CREATE USER IF NOT EXISTS '${DB_USER}'@'localhost' IDENTIFIED BY '${DB_PASS}'; ALTER USER '${DB_USER}'@'localhost' IDENTIFIED BY '${DB_PASS}';"
	mysql -e "GRANT ALL PRIVILEGES ON \`${DB_NAME}\`.* TO '${DB_USER}'@'localhost'; FLUSH PRIVILEGES;"

	say "Production .env"
	IP="$(curl -fsS4 https://api.ipify.org || hostname -I | awk '{print $1}')"
	cp .env.example .env
	set_env() { # key value: replace the line, or add it
		if grep -q "^$1=" .env; then sed -i "s|^$1=.*|$1=$2|" .env; else echo "$1=$2" >> .env; fi
	}
	set_env APP_ENV production
	set_env APP_DEBUG false
	set_env APP_URL "https://${DOMAIN}"
	set_env LOG_LEVEL warning
	set_env DB_DATABASE "${DB_NAME}"
	set_env DB_USERNAME "${DB_USER}"
	set_env DB_PASSWORD "${DB_PASS}"
	set_env LUMEE_STOREFRONT_DOMAIN "${DOMAIN}"
	set_env LUMEE_STOREFRONT_SCHEME https
	set_env LUMEE_STOREFRONT_PORT ""
	set_env LUMEE_ADMIN_URL "https://admin.${DOMAIN}"
	set_env LUMEE_CNAME_TARGET "stores.${DOMAIN}"
	set_env LUMEE_SERVER_IP "${IP}"
	set_env LUMEE_TLS_ASK_TOKEN "$(openssl rand -hex 20)"
	set_env MAIL_FROM_ADDRESS "\"no-reply@${DOMAIN}\""
	NEW_ENV=1
else
	echo "Keeping the existing .env and database."
	NEW_ENV=0
fi

say "PHP dependencies"
php "${APP_DIR}/tools/composer.phar" install --no-dev --optimize-autoloader --no-interaction --quiet
[ "${NEW_ENV}" = 1 ] && php artisan key:generate --force
php artisan migrate --force
php artisan storage:link >/dev/null 2>&1 || true
php artisan config:cache
php artisan route:cache
php artisan view:cache

say "Admin build"
cd "${APP_DIR}/admin"
npm ci --no-audit --no-fund --loglevel=error
npm run build --silent
cd "${APP_DIR}/backend"

say "Permissions"
chown -R www-data:www-data "${APP_DIR}"
chmod -R ug+rwX "${APP_DIR}/backend/storage" "${APP_DIR}/backend/bootstrap/cache"

say "Caddy (HTTPS)"
sed -e "s|lumee\.shop|${DOMAIN}|g" -e "s|ops@${DOMAIN}|${EMAIL}|" -e "s|/var/www/lumee|${APP_DIR}|g" \
	-e "s|unix//run/php/php8.2-fpm.sock|unix/${FPM_SOCK}|g" "${APP_DIR}/deploy/Caddyfile" > /etc/caddy/Caddyfile
caddy validate --config /etc/caddy/Caddyfile --adapter caddyfile >/dev/null
systemctl enable caddy
systemctl reload caddy || systemctl restart caddy

say "Queue workers and scheduler"
sed -e "s|/var/www/lumee|${APP_DIR}|g" "${APP_DIR}/deploy/supervisor-lumee.conf" > /etc/supervisor/conf.d/lumee.conf
sed -e "s|/var/www/lumee|${APP_DIR}|g" "${APP_DIR}/deploy/cron-lumee" > /etc/cron.d/lumee
chmod 644 /etc/cron.d/lumee
systemctl enable --now supervisor cron
supervisorctl reread >/dev/null
supervisorctl update >/dev/null
php artisan queue:restart >/dev/null

say "Firewall"
ufw allow OpenSSH >/dev/null
ufw allow 80/tcp >/dev/null
ufw allow 443/tcp >/dev/null
ufw --force enable >/dev/null

say "Done. Launch check:"
sleep 70   # let the scheduler and a worker write their first heartbeat
sudo -u www-data php artisan lumee:launch-check || true

cat <<EOF

Next:
  1. Open https://admin.${DOMAIN} and register your store (the first account).
  2. Fill in ${APP_DIR}/backend/.env: STRIPE_* or PAYPAL_* (live keys) and MAIL_* (Resend / Postmark / SES),
     then run: sudo bash ${APP_DIR}/deploy/update.sh
  3. Run the launch check any time: sudo -u www-data php ${APP_DIR}/backend/artisan lumee:launch-check
EOF
