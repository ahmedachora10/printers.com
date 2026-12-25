#!/usr/bin/env bash
#
# Runs the deployment with the right PHP interpreter — without relying on an alias.
#
# An alias in ~/.bashrc is read by neither cron nor a non-interactive script, so scheduled tasks
# land on the default `php` on the path, which on cPanel may be older than the version the site
# runs on. This script finds the interpreter itself.
#
# Usage:
#   bin/deploy.sh                     # full deployment
#   bin/deploy.sh --dry-run           # show the steps without executing
#   bin/deploy.sh --skip-backup --force
#
# In cron (with an absolute path, since cron does not start from the project folder):
#   0 3 * * * /home/USER/public_html/bin/deploy.sh --force >> /home/USER/deploy.log 2>&1
#
# To pin a specific interpreter without searching:
#   DEPLOY_PHP=/opt/cpanel/ea-php83/root/usr/bin/php bin/deploy.sh
#
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

# The same search order as App\Support\PhpBinary: what is set explicitly first, then the known
# ea-php83 locations, then what is on the path.
CANDIDATES=(
    "${DEPLOY_PHP:-}"
    "/opt/cpanel/ea-php83/root/usr/bin/php"
    "/opt/cpanel/ea-php84/root/usr/bin/php"
    "/opt/alt/php83/usr/bin/php"
    "/usr/local/bin/ea-php83"
    "/usr/local/bin/php83"
)

PHP_BIN=""

for candidate in "${CANDIDATES[@]}"; do
    if [ -n "$candidate" ] && [ -x "$candidate" ]; then
        PHP_BIN="$candidate"
        break
    fi
done

if [ -z "$PHP_BIN" ]; then
    for name in php83 ea-php83 php; do
        if command -v "$name" > /dev/null 2>&1; then
            PHP_BIN="$(command -v "$name")"
            break
        fi
    done
fi

if [ -z "$PHP_BIN" ]; then
    echo "لم يُعثر على مُفسِّر PHP. ثبّته بـ DEPLOY_PHP=/path/to/php" >&2
    exit 1
fi

# The project's packages do not boot on a version older than 8.3, so stopping here is kinder than
# failing in the middle of a migration.
VERSION_ID="$("$PHP_BIN" -r 'echo PHP_VERSION_ID;' 2> /dev/null || echo 0)"

if [ "$VERSION_ID" -lt 80300 ]; then
    echo "المُفسِّر $PHP_BIN نسخته $("$PHP_BIN" -r 'echo PHP_VERSION;' 2> /dev/null) والتطبيق يتطلب 8.3 فأعلى." >&2
    echo "ثبّت الصحيح بـ DEPLOY_PHP=/opt/cpanel/ea-php83/root/usr/bin/php" >&2
    exit 1
fi

echo "PHP: $PHP_BIN ($("$PHP_BIN" -r 'echo PHP_VERSION;'))"

exec "$PHP_BIN" "$ROOT/artisan" app:deploy "$@"
