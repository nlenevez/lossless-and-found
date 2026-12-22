# Docker

This runs Lossless and Found in two containers: one with the app, nginx, PHP and ffmpeg, and one with MySQL. The app's image is ready to download, for ordinary computers (amd64) and for 64-bit ARM, such as a Raspberry Pi 4 or 5.

You need [Docker](https://docs.docker.com/engine/install/) with Compose, and music [arranged as Artist/Album/songs](Music-libraries#how-to-arrange-the-main-library).

## Install

```sh
mkdir lossless-and-found && cd lossless-and-found
curl -fLO https://raw.githubusercontent.com/nlenevez/lossless-and-found/main/compose.yaml
curl -fL -o .env https://raw.githubusercontent.com/nlenevez/lossless-and-found/main/.env.example
```

Edit `.env`:

| Setting | What to put |
|---|---|
| `LAF_MUSIC` | The folder with your music. It is mounted read-only |
| `LAF_DB_PASSWORD` | A password for the database: the output of `openssl rand -hex 24`. Don't change it later |
| `LAF_URL` | The address you will type into the browser |
| `LAF_LISTEN` | `127.0.0.1:8080` for this computer only, or `8080` for your whole network |
| `LAF_TIMEZONE` | Yours, such as `Australia/Sydney` |
| `LAF_VERSION` | `latest`, or `0.14` or `0.14.0` to stay on one version |

Start it and ask for the setup link:

```sh
docker compose up -d --wait
docker compose exec app php bin/setup-code.php
```

Open the link it prints. The setup page checks your server, then you choose a username and password and set up [two-factor login](Two-factor-login), which admins must use. The code in the link stops anyone else from claiming your server first.

![The setup page: checks of the server, then a form for your account](images/setup.png)

The first scan starts by itself; a big library takes a while, and the home page shows how far it has got. Add other people in **Settings > Users**.

Your music files must be readable by everyone (`chmod -R a+rX`), or at least by user 82, which the app runs as.

## Use it away from home

Logins need HTTPS on the internet. Put a proxy with a certificate in front, as in [Reverse proxies](Reverse-proxies), and keep `LAF_LISTEN` on `127.0.0.1`. Then in `.env`:

```sh
LAF_URL=https://music.example.com
LAF_TRUSTED_PROXIES=172.16.0.0/12
```

`LAF_TRUSTED_PROXIES` is the proxy's address as the container sees it. For a proxy on the same computer that is Docker's own network, which this command shows:

```sh
docker network inspect lossless-and-found_default --format '{{(index .IPAM.Config 0).Subnet}}'
```

Run `docker compose up -d` after any change to `.env`.

## More libraries

Folders inside your music folder can be libraries of their own: add them in [**Settings > Libraries**](Music-libraries#add-a-library).

For music somewhere else, in `compose.yaml`, copy the commented line under `volumes`, with your folder and a name:

```yaml
      - { type: bind, source: /srv/singles, target: /libraries/Singles, read_only: true, bind: { create_host_path: false } }
```

Run `docker compose up -d`, then choose who may use it in **Settings > Users**. To stop using it, hide it in **Settings > Libraries** before you take the line out. The name can have letters, digits, spaces, `-` and `_`.

## Update

[Back up](#back-up-and-restore) first.

```sh
docker compose pull
docker compose up -d
```

Database changes are made as it starts. Do this now and then even without a new version: the image is built again every week with the latest security fixes to PHP, nginx and the rest. The [changelog](https://github.com/nlenevez/lossless-and-found/blob/main/CHANGELOG.md) says if a new version needs anything else.

**Installed before 0.14.0?** The image was built on your computer then. Run `git pull` once, then the two commands above. Your settings, database and music stay as they are.

## Build it yourself

This takes a few minutes, and needs git. Clone the repository instead of downloading the two files, and add this to `.env`:

```sh
COMPOSE_FILE=compose.yaml:compose.build.yaml
```

Then `docker compose up -d --build` builds and starts it. To update, run `git pull` and `docker compose build --pull --no-cache` first.

## Back up and restore

Everything is in the database and one key file. Keep both, and `.env`, somewhere safe:

```sh
docker compose exec -T db sh -c 'mysqldump --no-tablespaces --single-transaction -ulaf -p"$MYSQL_PASSWORD" laf' | gzip > laf.sql.gz
docker compose cp app:/data/secret.key secret.key
```

To restore on a new computer, [install](#install) again with your old `.env`, and then:

```sh
docker compose up -d --wait
docker compose stop app
gunzip -c laf.sql.gz | docker compose exec -T db sh -c 'mysql -ulaf -p"$MYSQL_PASSWORD" laf'
docker compose cp secret.key app:/data/secret.key
docker compose start app
```

`docker compose down -v` deletes the database and the key. Without `-v` they are kept.

## Other settings

Most settings are in the browser, in [**Settings > Server**](Configuration#in-the-browser). For anything in [Configuration](Configuration#in-configphp) that neither that page nor `.env` covers, make a `config.php` with only the settings you want to change:

```php
<?php
return ['hsts' => 'max-age=31536000; includeSubDomains'];
```

```sh
docker compose cp config.php app:/data/config.php
docker compose restart app
```

## If something is wrong

`docker compose logs app` shows the scans and any errors.

| What you see | What to do |
|---|---|
| `bind source path does not exist` | `LAF_MUSIC` isn't a folder on this computer |
| `can't reach the database` | `LAF_DB_PASSWORD` was changed after the first start. Put the old one back |
| `top_level_count FAIL` | The music folder is empty or much smaller than before, so the scan stopped to protect your library. Check that the disk is mounted, then run `docker compose restart app` |
| You log in and land back on the login page | `LAF_URL` starts with `https` but you opened the `http` address |

The commands in [Command-line tools](Command-line-tools) work with `docker compose exec app` in front.

## What is in the image

It holds other people's programs too, each under its own licence, and some of them under the GPL or LGPL:

- `docker compose exec app cat /licences.txt` lists every program, with its version, licence and home page.
- The licence texts are in `/licences` in the image.
- The complete source of all of it is in a second image, published next to it. For version 0.14.0, this unpacks it into `sources`:

  ```sh
  docker create --name laf-sources ghcr.io/nlenevez/lossless-and-found:0.14.0-sources none
  docker cp laf-sources:/ sources
  docker rm laf-sources
  ```

  Every weekly build has its own. The top of `/licences.txt` names the one that matches your image.

FFmpeg and ImageMagick are built with only the parts Lossless and Found uses, so there are no video encoders in it.
