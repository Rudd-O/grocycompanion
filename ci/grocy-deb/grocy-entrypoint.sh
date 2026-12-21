#!/bin/sh
# First-boot init for the grocy-deb image (the image's CMD).
#
# Mirrors what the linuxserver images' s6 init does for a fresh or upgraded
# container: ensure the data-path config exists, run Grocy's schema
# migrations (fresh container: the full schema plus the default admin user,
# migration 0027; upgraded container: the new version's migrations), hand
# the data path back to the web app user, then serve.
set -e

mkdir -p /config/data

if [ ! -f /config/data/config.php ]; then
	cp /opt/grocy/config-dist.php /config/data/config.php
fi

php /opt/grocy/grocy-init.php

chown -R www-data:www-data /config/data

php-fpm -D
exec nginx -g 'daemon off;'
