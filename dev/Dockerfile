# Local development image only.
# PHP=8.3 (or any supported version) builds that one instead; dev/test-php.sh uses it.
ARG PHP=8.6
FROM php:$PHP-fpm-alpine

# The 8.6 image has no mbstring (older ones do), so it is built when missing.
# imagick 3.8.1 (the newest release) doesn't compile on PHP 8.6; this commit does.
ARG IMAGICK=6e058f221ce6e51173608b99da6e47e45b621934

RUN apk add --no-cache ffmpeg imagemagick imagemagick-dev icu-dev libzip-dev oniguruma-dev $PHPIZE_DEPS \
 && docker-php-ext-install -j4 pdo_mysql intl pcntl $(php -m | grep -qx mbstring || echo mbstring) \
 && mkdir /tmp/imagick \
 && curl -fsSL https://github.com/Imagick/imagick/archive/$IMAGICK.tar.gz | tar xz --strip-components=1 -C /tmp/imagick \
 && (cd /tmp/imagick && phpize && ./configure && make -j4 && make install) \
 && rm -rf /tmp/imagick \
 && docker-php-ext-enable imagick \
 && apk del $PHPIZE_DEPS imagemagick-dev oniguruma-dev \
 && apk add --no-cache icu-libs oniguruma imagemagick-libs font-dejavu

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Match production hardening where it affects behaviour. Set on the FPM pool
# (php_admin_value), not php.ini, so CLI tools like composer and bin/ aren't
# confined. Production does the same in its laf pool.
RUN { \
      echo '[www]'; \
      echo 'php_admin_value[open_basedir] = /app:/library:/tmp'; \
      echo 'php_admin_value[disable_functions] = exec,shell_exec,system,passthru,popen'; \
      echo 'php_admin_flag[expose_php] = off'; \
      echo 'php_admin_flag[display_errors] = off'; \
      echo 'php_admin_flag[log_errors] = on'; \
      echo 'php_admin_value[date.timezone] = UTC'; \
    } > /usr/local/etc/php-fpm.d/zz-laf.conf

WORKDIR /app
