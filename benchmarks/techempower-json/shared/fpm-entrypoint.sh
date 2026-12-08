#!/bin/sh
set -e
mkdir -p /run /tmp/php-sessions
chmod 777 /tmp/php-sessions
php-fpm -D
exec nginx -g "daemon off;"
