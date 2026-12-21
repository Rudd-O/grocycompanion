# Unmodified Grocy 4.8.1 on a Debian base (official php:8.5-fpm image,
# trixie, SQLite 3.46.1).
#
# Rationale: the Alpine-based grocy images (linuxserver, bbx0) ship
# sqlite-libs 3.53.4, in which the CTE queries against recipes_pos_resolved
# take ~30 s per recipe; the same queries run in ~0.06 s on Debian's
# SQLite 3.46.1 (measured on the same database, same code path).
#
# The Grocy code is the official release archive grocy_4.8.1.zip — the
# archive is self-contained (its dependencies are vendored under packages/,
# there is no vendor/ step); the Makefile downloads it, sha256-checked,
# into dist/ before building (linuxserver publishes no 4.8.1 image, so the
# archive is the source). Nothing in the application is modified. The
# entrypoint (grocy-entrypoint.sh) runs the schema migrations at boot —
# what the linuxserver images' s6 init-migrations does — so a fresh
# container comes up ready and an upgraded one migrates in place.

ARG GROCY_ZIP=dist/grocy_4.8.1.zip

FROM php:8.5-fpm

ARG GROCY_ZIP

ENV DEBIAN_FRONTEND=noninteractive

RUN apt-get update -qq \
    && apt-get install -y -qq --no-install-recommends \
        nginx-light unzip \
        libicu-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev \
    && docker-php-ext-install -j"$(nproc)" intl gd \
    && rm -rf /var/lib/apt/lists/*

COPY ${GROCY_ZIP} /tmp/grocy.zip
RUN unzip -q /tmp/grocy.zip -d /opt/grocy \
    && rm /tmp/grocy.zip \
    && chown -R www-data:www-data /opt/grocy

COPY grocy-entrypoint.sh /grocy-entrypoint.sh
COPY grocy-init.php /opt/grocy/grocy-init.php
RUN chmod +x /grocy-entrypoint.sh

COPY nginx-site.conf /etc/nginx/sites-available/default
COPY grocy-fpm.ini /usr/local/etc/php/conf.d/grocy.ini

ENV GROCY_DATAPATH=/config/data

EXPOSE 80
CMD ["/grocy-entrypoint.sh"]
