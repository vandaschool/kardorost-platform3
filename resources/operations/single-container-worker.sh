#!/bin/sh
# Background processes need the current schema, and migrations are run by hand.
set -eu
cd /var/www/html
until php artisan migrate:status --pending=1 --no-interaction >/dev/null 2>&1; do
    echo "Waiting for the database and 'php artisan migrate --force' before: $*" >&2
    sleep 15
done
exec "$@"
