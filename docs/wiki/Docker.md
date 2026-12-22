# Docker

This runs Lossless and Found in two containers: one with the app, nginx, PHP and ffmpeg, and one with MySQL. The image is built on your own computer the first time, which takes a few minutes.

You need [Docker](https://docs.docker.com/engine/install/) with Compose, git, and music [arranged as Artist/Album/songs](Music-libraries#how-to-arrange-the-main-library).

## Install

```sh
git clone https://github.com/nlenevez/lossless-and-found.git
cd lossless-and-found
cp .env.example .env
```

Edit `.env`:

| Setting | What to put |
|---|---|
| `LAF_MUSIC` | The folder with your music. It is mounted read-only |
| `LAF_DB_PASSWORD` | A password for the database: the output of `openssl rand -hex 24`. Don't change it later |
| `LAF_URL` | The address you will type into the browser |
| `LAF_LISTEN` | `127.0.0.1:8080` for this computer only, or `8080` for your whole network |
| `LAF_TIMEZONE` | Yours, such as `Australia/Sydney` |

Start it and ask for the setup link:

```sh
docker compose up -d --build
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
git pull
docker compose up -d --build
```

Database changes are made as it starts.

## Back up and restore

Everything is in the database and one key file. Keep both, and `.env`, somewhere safe:

```sh
docker compose exec -T db sh -c 'mysqldump --no-tablespaces --single-transaction -ulaf -p"$MYSQL_PASSWORD" laf' | gzip > laf.sql.gz
docker compose cp app:/data/secret.key secret.key
```

To restore on a new computer, clone, copy your `.env` back, and then:

```sh
docker compose up -d --build --wait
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

`docker compose exec app cat /licences.txt` lists every program in it, with its licence and where to get its source. FFmpeg and some others are under the GPL.
