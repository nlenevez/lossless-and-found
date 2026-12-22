# syntax=docker/dockerfile:1
# Lossless and Found in one container: php-fpm, nginx, ffmpeg and the hourly scan. MySQL runs in its own.
# Start both with compose.yaml. How to install: docs/wiki/Docker.md
# What we publish is the target "release", with the target "sources" next to it: docs/wiki/Docker.md
ARG ALPINE=3.25

# FFmpeg and ImageMagick with only what is used here: deploy/docker/media.sh says why.
FROM alpine:$ALPINE AS tools
RUN apk add --no-cache build-base abuild git nasm coreutils
COPY deploy/docker/aports.sh deploy/docker/media.sh /laf/

FROM tools AS ffmpeg
RUN apk add --no-cache lame-dev opus-dev zlib-dev && sh /laf/media.sh ffmpeg

FROM tools AS imagemagick
RUN apk add --no-cache autoconf automake libtool lcms2-dev libjpeg-turbo-dev libpng-dev libwebp-dev php85-dev zlib-dev && sh /laf/media.sh imagemagick

FROM composer:2 AS app
WORKDIR /app
COPY . .
RUN composer install --no-dev --optimize-autoloader --no-interaction --ignore-platform-reqs

FROM alpine:$ALPINE AS runtime
RUN apk add --no-cache nginx su-exec tzdata lame-libs opus lcms2 libjpeg-turbo libpng libwebp libwebpdemux libwebpmux icu-data-full \
      php85 php85-fpm php85-ctype php85-dom php85-intl php85-mbstring php85-pcntl php85-pdo_mysql php85-pecl-apcu php85-posix php85-simplexml php85-sodium \
 && adduser -u 82 -D -S -G www-data www-data \
 && ln -sf php85 /usr/bin/php && ln -sf php-fpm85 /usr/sbin/php-fpm \
 && rm -f /etc/php85/php-fpm.d/*
COPY --from=ffmpeg /out /
COPY --from=imagemagick /out /
COPY --from=app /app /app
WORKDIR /app
RUN cp deploy/php-zz-laf.ini /etc/php85/conf.d/zz-laf.ini \
 && cp deploy/imagemagick-policy.xml /etc/ImageMagick-7/policy.xml \
 && cp deploy/docker/php-fpm.conf /etc/php85/php-fpm.d/laf.conf \
 && cp deploy/docker/nginx.conf /etc/nginx/nginx.conf \
 && sh deploy/docker/licences.sh > /licences.txt \
 && mkdir -p /music /libraries /data
ENV LAF_CONFIG=/app/deploy/docker/config.php
VOLUME /data
EXPOSE 80
STOPSIGNAL SIGTERM
HEALTHCHECK --start-period=2m --interval=30s --timeout=5s CMD wget -q -O /dev/null http://127.0.0.1/rest/ping.view
CMD ["sh", "/app/deploy/docker/start.sh"]

# From here on only for the image we publish (compose.yaml stops above): the source and the licence
# texts of everything in it.
FROM tools AS collect
RUN apk add --no-cache jq spdx-licenses-json unzip xz zstd lzip bzip2
COPY --from=runtime /lib/apk/db/installed /laf/installed
COPY --from=runtime /usr/share/laf-built /laf/built
COPY deploy/docker/sources.sh /laf/
RUN sh /laf/sources.sh
COPY Dockerfile deploy/docker /out/sources/lossless-and-found/

FROM scratch AS sources
COPY --from=collect /out/sources /

FROM runtime AS release
ARG SOURCES="the 'sources' target of the same Dockerfile"
COPY --from=collect /out/licences /licences
RUN sh deploy/docker/licences.sh "$SOURCES" > /licences.txt
