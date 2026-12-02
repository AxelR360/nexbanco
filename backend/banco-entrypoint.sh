#!/bin/sh
set -eu
port="${PORT:-80}"
case "$port" in
    ''|*[!0-9]*) echo "PORT debe ser un número de puerto válido." >&2; exit 1 ;;
esac
if [ "$port" != "80" ]; then
    sed -i "s/^Listen 80$/Listen ${port}/" /etc/apache2/ports.conf
    sed -i "s#<VirtualHost [*]:80>#<VirtualHost *:${port}>#" /etc/apache2/sites-available/000-default.conf
fi
if [ -z "${BANCO_JWT_SECRET:-}" ]; then
    export BANCO_JWT_SECRET="$(php -r 'echo bin2hex(random_bytes(32));')"
fi
if [ "${DB_SSL_CA:-}" = "/etc/secrets/aiven-ca.pem" ]; then
    install -m 644 "$DB_SSL_CA" /usr/local/share/ca-certificates/nexbanco-aiven.crt
    export DB_SSL_CA=/usr/local/share/ca-certificates/nexbanco-aiven.crt
fi
if [ "${BANCO_RUN_MIGRATIONS:-1}" = "1" ]; then
    php /var/www/html/migrate.php
fi
exec docker-php-entrypoint "$@"
