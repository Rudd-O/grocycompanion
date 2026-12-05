# Unmodified Grocy 4.7.1 on a Debian base (official php:8.5-fpm image,
# trixie, SQLite 3.46.1).
#
# Rationale: the Alpine-based grocy images (linuxserver, bbx0) ship
# sqlite-libs 3.53.4, in which the CTE queries against recipes_pos_resolved
# take ~30 s per recipe; the same queries run in ~0.06 s on Debian's
# SQLite 3.46.1 (measured on the same database, same code path). The Grocy
# code (including vendor/) is copied as-is from the official linuxserver
# image; nothing in the application is modified.

ARG GROCY_SRC=lscr.io/linuxserver/grocy:latest
FROM ${GROCY_SRC} AS src

FROM php:8.5-fpm

ENV DEBIAN_FRONTEND=noninteractive

RUN apt-get update -qq \
    && apt-get install -y -qq --no-install-recommends \
        nginx-light \
        libicu-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev \
    && docker-php-ext-install -j"$(nproc)" intl gd \
    && rm -rf /var/lib/apt/lists/*

COPY --from=src /app/www /opt/grocy
RUN chown -R www-data:www-data /opt/grocy

COPY nginx-site.conf /etc/nginx/sites-available/default
COPY grocy-fpm.ini /usr/local/etc/php/conf.d/grocy.ini

ENV GROCY_DATAPATH=/config/data

EXPOSE 80
CMD ["sh", "-c", "php-fpm -D && nginx -g 'daemon off;'"]
