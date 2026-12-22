# Example configs

| File | Goes to (Debian/Ubuntu) |
|---|---|
| `nginx.conf` | `/etc/nginx/nginx.conf` |
| `php-fpm.conf` | `/etc/php/<version>/fpm/pool.d/laf.conf`; remove `www.conf` |
| `../imagemagick-policy.xml` | `/etc/ImageMagick-7/policy.xml` (or `-6`): cover art formats only |
| `../php-zz-laf.ini` | `/etc/php/<version>/fpm/conf.d/99-laf.ini` |

They assume Lossless and Found in `/var/www/laf` and music in `/srv/music`.
