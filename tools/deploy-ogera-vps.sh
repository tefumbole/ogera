#!/usr/bin/env bash
#
# Deploy the Ogera ERP to its own directory on the VPS that serves ogeragency.com.
#
# The site lives only at /var/www/ogera. This script refuses any other remote path.
# .env, the database, and runtime uploads are left in place on later deploys.
#
# Usage:
#   tools/deploy-ogera-vps.sh                 bump version, then deploy
#   tools/deploy-ogera-vps.sh --no-bump       deploy the current version
#   tools/deploy-ogera-vps.sh --with-uploads  also copy local public uploads (first migration)
#   tools/deploy-ogera-vps.sh --dry-run       show what would transfer
#
set -euo pipefail

readonly DOMAIN="ogeragency.com"
readonly SSH_HOST="${OGERA_VPS_HOST:-187.124.2.238}"
readonly SSH_USER="${OGERA_VPS_USER:-root}"
readonly REMOTE_ROOT="/var/www/ogera/laravel-app"

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

BUMP=1
WITH_UPLOADS=0
RSYNC_EXTRA=()
for arg in "$@"; do
    case "$arg" in
        --no-bump) BUMP=0 ;;
        --with-uploads) WITH_UPLOADS=1 ;;
        --dry-run) RSYNC_EXTRA+=(--dry-run) ; BUMP=0 ;;
        *) echo "Unknown option: $arg" >&2 ; exit 1 ;;
    esac
done

if [[ "$REMOTE_ROOT" != "/var/www/ogera/laravel-app" ]]; then
    echo "Refusing to deploy: remote root was altered." >&2
    exit 1
fi

if [[ -x tools/guard-isolation.sh ]]; then
    echo "==> Isolation guard"
    bash tools/guard-isolation.sh
fi

if [[ ! -f laravel-app/index.php ]]; then
    echo "laravel-app/index.php missing - wrong directory?" >&2
    exit 1
fi

if [[ "$BUMP" == "1" ]]; then
    echo "==> Version"
    node tools/bump-version.js
fi
VERSION="$(tr -d '[:space:]' < laravel-app/VERSION)"
echo "    deploying OGERA_ERP_V${VERSION} to ${DOMAIN}"

# The VPS account accepts the ssh-agent key. Do not force a key file from another host.
SSH_OPTS=(-o IdentitiesOnly=no -o IdentityFile=/dev/null -o StrictHostKeyChecking=accept-new -o ConnectTimeout=20)
remote() { ssh "${SSH_OPTS[@]}" "${SSH_USER}@${SSH_HOST}" "$@"; }

echo "==> Prepare ${REMOTE_ROOT}"
remote "mkdir -p ${REMOTE_ROOT} /var/www/letsencrypt && test -f ${REMOTE_ROOT}/.env || { echo 'Server .env is missing. Create it before deploying.'; exit 1; }"

UPLOAD_EXCLUDES=()
if [[ "$WITH_UPLOADS" != "1" ]]; then
    UPLOAD_EXCLUDES=(
        --exclude='/public/uploads/'
        --exclude='/public/logo/'
        --exclude='/public/images/leaders/'
        --exclude='/public/images/task/'
        --exclude='/public/images/user/'
        --exclude='/public/images/product/'
        --exclude='/public/images/customer/'
        --exclude='/public/images/announcements/'
        --exclude='/public/images/bookings/'
        --exclude='/public/images/events/'
        --exclude='/public/images/gallery/'
        --exclude='/public/images/quotations/'
        --exclude='/public/images/sales/'
        --exclude='/public/images/site/'
        --exclude='/public/announcement/'
        --exclude='/public/letter/'
        --exclude='/public/booking_contracts/'
        --exclude='/public/booking_delivery_notes/'
        --exclude='/public/booking_receipts/'
        --exclude='/public/event_contracts/'
        --exclude='/public/event_payments/'
    )
fi

echo "==> Sync application"
rsync -az --delete --human-readable ${RSYNC_EXTRA[@]+"${RSYNC_EXTRA[@]}"} \
    -e "ssh -o IdentitiesOnly=no -o IdentityFile=/dev/null -o StrictHostKeyChecking=accept-new" \
    --exclude='/vendor/' \
    --exclude='/node_modules/' \
    --exclude='/.git/' \
    --exclude='/.env' \
    --exclude='/.env.*' \
    --exclude='/storage/logs/*' \
    --exclude='/storage/framework/cache/data/*' \
    --exclude='/storage/framework/sessions/*' \
    --exclude='/storage/framework/views/*' \
    --exclude='/storage/app/backups/' \
    --exclude='/bootstrap/cache/*.php' \
    --exclude='/.phpunit.result.cache' \
    ${UPLOAD_EXCLUDES[@]+"${UPLOAD_EXCLUDES[@]}"} \
    laravel-app/ "${SSH_USER}@${SSH_HOST}:${REMOTE_ROOT}/"

if [[ " ${RSYNC_EXTRA[*]-} " == *--dry-run* ]]; then
    echo "Dry run complete - nothing changed."
    exit 0
fi

echo "==> Install dependencies, migrate, cache"
remote "bash -s" <<EOF
set -euo pipefail
cd ${REMOTE_ROOT}
export COMPOSER_MEMORY_LIMIT=-1
composer install --no-dev --optimize-autoloader --no-interaction --no-progress -q
mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs storage/app/backups bootstrap/cache
chown -R www-data:www-data storage bootstrap/cache
find storage bootstrap/cache -type d -exec chmod 775 {} +
find storage bootstrap/cache -type f -exec chmod 664 {} +
chmod 640 .env
chgrp www-data .env
PHP=/usr/bin/php7.4
sudo -u www-data \$PHP artisan migrate --force
sudo -u www-data \$PHP artisan config:cache
sudo -u www-data \$PHP artisan route:cache || sudo -u www-data \$PHP artisan route:clear
sudo -u www-data \$PHP artisan view:cache
chown -R www-data:www-data storage bootstrap/cache
if [[ ! -e /etc/nginx/sites-enabled/ogera ]]; then
    cp ${REMOTE_ROOT}/deploy/nginx-ogera.conf /etc/nginx/sites-available/ogera
    ln -s /etc/nginx/sites-available/ogera /etc/nginx/sites-enabled/ogera
fi
nginx -t
systemctl reload nginx
systemctl reload php7.4-fpm
if [[ ! -f /etc/cron.d/ogera ]]; then
    cat > /etc/cron.d/ogera <<'CRON'
* * * * * www-data cd /var/www/ogera/laravel-app && /usr/bin/php7.4 artisan schedule:run >> /dev/null 2>&1
CRON
    chmod 644 /etc/cron.d/ogera
fi
EOF

echo "==> Verify on the VPS"
code="$(remote "curl -s -o /dev/null -w '%{http_code}' --max-time 25 -H 'Host: ${DOMAIN}' http://127.0.0.1/" || echo 000)"
echo "    Host ${DOMAIN} on the VPS -> HTTP ${code}"
if [[ "$code" != "200" && "$code" != "302" ]]; then
    echo "    WARNING: unexpected status. Check storage/logs/laravel.log on the host." >&2
    exit 1
fi

echo "Deployed OGERA_ERP_V${VERSION}"
