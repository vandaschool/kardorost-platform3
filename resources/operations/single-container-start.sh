#!/bin/sh
# Runs the web server, PHP, both queue workers and the scheduler in one container,
# for hosts such as Gerdoo that start one image instead of compose.yaml.
set -eu
umask 0027
cd /var/www/html

if [ "$(id -u)" = 0 ]; then
    mkdir -p storage/app/private storage/app/learning-private storage/app/support-private \
        storage/app/receipts-private storage/app/refunds-private storage/framework/cache/data \
        storage/framework/sessions storage/framework/views storage/logs bootstrap/cache
    # A newly attached volume is empty and owned by root.
    find storage bootstrap/cache ! -user www-data -exec chown www-data:www-data {} +
    chown www-data /proc/self/fd/1 /proc/self/fd/2 2>/dev/null || true
    exec su-exec www-data "$0" "$@"
fi

for name in APP_KEY APP_URL; do
    eval "value=\${$name:-}"
    if [ -z "$value" ]; then
        echo "Required environment variable $name is not set." >&2
        exit 1
    fi
done

port="${PORT:-8080}"
case "$port" in ''|*[!0-9]*) echo 'PORT must be a number.' >&2; exit 1;; esac
sed "s/listen 8080;/listen $port;/" /etc/kardorost/site.conf > /tmp/kardorost-site.conf

exec kardorost-entrypoint supervisord -c /etc/kardorost/supervisord.conf
