# Lossless and Found in one container: php-fpm, nginx, ffmpeg and the hourly scan. MySQL runs in its own.
# Start both with compose.yaml. How to install: docs/wiki/Docker.md
FROM php:8.5-fpm-alpine AS build
ARG IMAGICK=3.8.1
ARG APCU=5.1.28
RUN apk add --no-cache imagemagick-dev icu-dev $PHPIZE_DEPS \
 && docker-php-ext-install -j4 pdo_mysql intl pcntl \
 && pecl install "imagick-$IMAGICK" "apcu-$APCU" \
 && docker-php-ext-enable imagick apcu
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /app
COPY . .
RUN composer install --no-dev --optimize-autoloader --no-interaction --ignore-platform-reqs

FROM php:8.5-fpm-alpine
RUN apk add --no-cache nginx su-exec ffmpeg icu-libs icu-data-full imagemagick imagemagick-jpeg imagemagick-webp \
 && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
 && rm -f /usr/local/etc/php-fpm.d/*
COPY --from=build /usr/local/lib/php/extensions/ /usr/local/lib/php/extensions/
COPY --from=build /usr/local/etc/php/conf.d/ /usr/local/etc/php/conf.d/
COPY --from=build /app /app
WORKDIR /app
RUN cp deploy/php-zz-laf.ini /usr/local/etc/php/conf.d/zz-laf.ini \
 && mkdir -p /etc/ImageMagick-7 && cp deploy/imagemagick-policy.xml /etc/ImageMagick-7/policy.xml \
 && cp deploy/docker/php-fpm.conf /usr/local/etc/php-fpm.d/laf.conf \
 && cp deploy/docker/nginx.conf /etc/nginx/nginx.conf \
 && sh deploy/docker/licences.sh > /licences.txt \
 && mkdir -p /music /libraries /data
ENV LAF_CONFIG=/app/deploy/docker/config.php
VOLUME /data
EXPOSE 80
STOPSIGNAL SIGTERM
HEALTHCHECK --start-period=2m --interval=30s --timeout=5s CMD wget -q -O /dev/null http://127.0.0.1/rest/ping.view
CMD ["sh", "/app/deploy/docker/start.sh"]
