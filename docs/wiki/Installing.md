# Installing

This page sets up Lossless and Found on one server running **Ubuntu 26.04**, whose own packages are recent enough for everything. On another system the steps are the same; check [Requirements](Requirements) for versions and expect different paths.

It takes about half an hour. At the end you have Lossless and Found on `http://music.example.com`, and then you add [HTTPS](#8-turn-on-https).

The example uses these. Change them to suit you:

| | |
|---|---|
| Address | `music.example.com` |
| Lossless and Found | `/var/www/laf` |
| Music | `/srv/music`, on the server's own disk |
| Database password | `REPLACE_ME` |

Prefer containers? See [Docker](Docker).

## 1. Install the packages

```sh
sudo apt update
sudo apt install -y nginx mysql-server ffmpeg composer git unzip \
  php8.5-fpm php8.5-cli php8.5-mysql php8.5-mbstring php8.5-intl \
  php8.5-xml php8.5-imagick php8.5-apcu
```

## 2. Get Lossless and Found

```sh
sudo git clone https://github.com/nlenevez/lossless-and-found.git /var/www/laf
cd /var/www/laf
sudo composer install --no-dev --optimize-autoloader
```

Composer warns about running as root. That is fine here: this makes the files belong to root, so the web server can read Lossless and Found but not change it.

Lossless and Found needs one folder it can write to:

```sh
sudo install -d -o www-data -g www-data -m 750 /var/www/laf/var
```

## 3. Set up MySQL

These two settings let people search for short words, such as "Go" or "The Who". Set them **before** the database is created.

```sh
sudo tee /etc/mysql/mysql.conf.d/laf.cnf <<'EOF'
[mysqld]
innodb_ft_min_token_size = 1
innodb_ft_enable_stopword = OFF
EOF
sudo systemctl restart mysql
```

Then create the database and a user for it, with a password of your own:

```sh
sudo mysql <<'EOF'
CREATE DATABASE laf CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
CREATE USER 'laf'@'localhost' IDENTIFIED BY 'REPLACE_ME';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, REFERENCES
  ON laf.* TO 'laf'@'localhost';
EOF
```

## 4. Mark your music folder

Lossless and Found only scans a folder that holds a small file with the right name in it. This is how it tells your music from an empty folder where a disk failed to mount. Any short name will do:

```sh
echo my-music | sudo tee /srv/music/.laf-library
```

The web server's user, `www-data`, must be able to read the music. This should list your artists:

```sh
sudo -u www-data ls /srv/music
```

If it says "Permission denied", `sudo chmod -R a+rX /srv/music` lets everyone on the server read it. Lossless and Found never needs to write there.

How the folders should be arranged is on [Music libraries](Music-libraries).

## 5. Configure Lossless and Found

Start from the example that comes with Lossless and Found:

```sh
cd /var/www/laf
sudo cp config/config.example.php config/config.php
sudo nano config/config.php
```

Change these lines and leave the rest for now:

| Setting | Set it to |
|---|---|
| `'pass'` | The database password from step 3 |
| `'base_url'` | `'http://music.example.com'` with your own address. Use `http` for now, even if you are going to have HTTPS: it is switched on in step 8 |
| `'timezone'` | Your own, such as `'Europe/London'` ([list](https://www.php.net/manual/en/timezones.php)) |
| `'music_folders'` | Nothing, if your music is in `/srv/music` and you used `my-music` in step 4 |

[Configuration](Configuration) explains every setting.

In `music_folders`, `'local' => true` says the music really is on the server's own disk. Take it out if `/srv/music` is a mounted disk or network share: Lossless and Found will then notice when it isn't mounted.

Next, make the key that protects app passwords and two-factor secrets, and let only the web server read both files:

```sh
sudo sh -c 'php bin/keygen.php > config/secret.key'
sudo chown root:www-data config/config.php config/secret.key
sudo chmod 640 config/config.php config/secret.key
```

Keep a copy of `secret.key` somewhere safe. See [Backups and upgrades](Backups-and-upgrades).

Now create the tables:

```sh
sudo -u www-data php bin/migrate.php
```

It lists each step and ends with something like `music folder added: Music => /srv/music (main)`.

## 6. Set up PHP and nginx

Example files for both come with Lossless and Found, in `deploy/example`.

```sh
cd /var/www/laf
sudo cp deploy/example/php-fpm.conf /etc/php/8.5/fpm/pool.d/laf.conf
sudo mv /etc/php/8.5/fpm/pool.d/www.conf /etc/php/8.5/fpm/pool.d/www.conf.off
sudo cp deploy/php-zz-laf.ini /etc/php/8.5/fpm/conf.d/99-laf.ini
sudo cp deploy/example/nginx.conf /etc/nginx/nginx.conf
sudo sed -i 's/music\.example\.com/music.example.com/' /etc/nginx/nginx.conf
```

That last line is where your own address goes: put it in the second half. If your music is somewhere other than `/srv/music`, also change it in both files: the `/_media/Music/` line in `nginx.conf` and `open_basedir` in `laf.conf`.

Lossless and Found only needs ImageMagick for cover art. This limits it to picture formats:

```sh
sudo cp deploy/imagemagick-policy.xml /etc/ImageMagick-7/policy.xml
```

Check both and restart them:

```sh
sudo php-fpm8.5 -t
sudo nginx -t
sudo systemctl restart php8.5-fpm nginx
curl http://localhost/healthz
```

The last line should print `{"ok":true}`.

## 7. Add yourself and scan

Create the first user, an admin. It asks for a password of at least 12 characters, then shows a QR code for your authenticator app, because [admins need two-factor](Two-factor-login).

```sh
sudo -u www-data php bin/user-add.php robin --admin
```

Write down the recovery codes it prints. If the QR code is awkward to scan in your terminal, press Ctrl+C after the user is created and log in through the browser instead: Lossless and Found asks you to set up two-factor there.

Now read the music in. The first scan reads every file; as a guide, count on a few minutes for every thousand songs.

```sh
sudo -u www-data php bin/scan.php
```

Then set up regular scans, so new music appears by itself:

```sh
sudo tee /etc/cron.d/laf <<'EOF'
20 * * * *  www-data  cd /var/www/laf && php bin/scan.php --quiet
40 4 * * 0  www-data  cd /var/www/laf && php bin/scan.php --verify --quiet
* * * * *   www-data  cd /var/www/laf && [ -f var/scan.request ] && rm -f var/scan.request && php bin/scan.php --quiet
EOF
```

That is every hour, a more thorough one every Sunday, and one within a minute of an app or an admin asking for it.

Open `http://music.example.com` and log in.

## 8. Turn on HTTPS

Until you do this, passwords cross the network unprotected. Do it before you let anyone in from outside your home, and before you connect any apps.

**If you already have a reverse proxy** that looks after certificates, point it at this server and follow [Reverse proxies](Reverse-proxies).

**If this server faces the internet itself,** get a certificate, for example with [Certbot](https://certbot.eff.org/), then edit the `server` part of `/etc/nginx/nginx.conf`. Replace `listen 80;` with:

```nginx
listen 443 ssl;
ssl_certificate     /etc/letsencrypt/live/music.example.com/fullchain.pem;
ssl_certificate_key /etc/letsencrypt/live/music.example.com/privkey.pem;
```

and add a second `server` that sends people from `http` to `https`:

```nginx
server {
    listen 80;
    server_name music.example.com;
    location / { return 301 https://$host$request_uri; }
}
```

Either way, change `base_url` in `config.php` to start with `https://`, then:

```sh
sudo nginx -t
sudo systemctl reload php8.5-fpm nginx
```

An `https` address in `base_url` makes the login cookie HTTPS-only and tells browsers never to go back to `http`. So set it only once HTTPS works. If you set it too early, logging in over `http` just brings the login page back.

If you plan to use Sonos speakers, read [Sonos S1](Sonos-S1) first: they need an RSA certificate.

## Next

- [Add people](Users-and-permissions)
- [Add more libraries](Music-libraries)
- [Set up backups](Backups-and-upgrades)
- Something not working? [Troubleshooting](Troubleshooting)
