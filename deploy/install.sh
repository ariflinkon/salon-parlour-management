#!/bin/sh
# Installs or updates the live app. Run it from the app folder, which is called salon-app and sits beside public_html:
#   sh deploy/install.sh
# It touches only this folder and the link public_html/salon.
set -eu
PHP=${PHP:-/opt/alt/php83/usr/bin/php}
COMPOSER_BIN=${COMPOSER_BIN:-/usr/local/bin/composer}
APP=$(cd "$(dirname "$0")/.." && pwd)
WEB=$(dirname "$APP")/public_html/salon
cd "$APP"

[ -f .env ] || { echo 'No .env yet. Run deploy/configure.php first.'; exit 1; }
if [ -e "$WEB" ] && [ "$(readlink -f "$WEB")" != "$(readlink -f "$APP/public")" ]; then
    echo "$WEB belongs to something else. Stopping."; exit 1
fi

"$PHP" "$COMPOSER_BIN" install --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-progress
# Bills go on without the server meanwhile and are sent afterwards.
"$PHP" artisan down --retry=30 || true
trap '"$PHP" artisan up' EXIT
"$PHP" artisan config:clear -q
"$PHP" artisan migrate --force
for part in config:cache route:cache view:cache; do "$PHP" artisan "$part" -q; done
chmod 600 .env
[ -e "$WEB" ] || ln -s ../salon-app/public "$WEB"
echo "Installed $(git rev-parse --short HEAD)"
