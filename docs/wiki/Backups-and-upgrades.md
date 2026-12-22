# Backups and upgrades

## What to back up

| What | Why |
|---|---|
| The `laf` database | Users, playlists, stars, ratings and play history |
| `config/secret.key` | Without it, everyone's app passwords, two-factor and recovery codes stop working |
| `config/config.php` | Your settings |

Anyone who has both the database and `secret.key` can read the app passwords, so keep the backup somewhere private.

Cover art isn't on the list: if it is missing, the next scan makes it again from your music.

Lossless and Found doesn't back up your music, so make sure something does.

## Make a backup

```sh
sudo install -d -m 700 /var/backups/laf
sudo sh -c 'mysqldump --single-transaction laf | gzip > /var/backups/laf/laf-$(date +%F).sql.gz'
sudo cp -p /var/www/laf/config/config.php /var/www/laf/config/secret.key /var/backups/laf/
```

People can keep listening meanwhile. Copy the folder to another machine, and make it a regular job.

## Restore a backup

On a new server, first follow [Installing](Installing) up to step 3. Use the same database password as before, the one in your `config.php`.

**This replaces the whole database.** Use the date of the backup you want:

```sh
cd /var/www/laf
sudo systemctl stop php8.5-fpm
sudo mysql -e 'DROP DATABASE laf; CREATE DATABASE laf CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci'
sudo sh -c 'gunzip -c /var/backups/laf/laf-2026-12-22.sql.gz | mysql laf'
sudo cp /var/backups/laf/config.php /var/backups/laf/secret.key config/
sudo chown root:www-data config/config.php config/secret.key
sudo chmod 640 config/config.php config/secret.key
sudo -u www-data php bin/migrate.php
sudo systemctl start php8.5-fpm
```

On a new server, carry on with steps 4 and 6 of [Installing](Installing), the scheduled scans in step 7, and HTTPS in step 8. Then [run a scan](Scanning#when-scans-run).

## Update Lossless and Found

The version you have is at the bottom of **Settings > Personal**. Subsonic apps that show a server version show the same one. `CHANGELOG.md`, in Lossless and Found's folder and on the project's GitHub page, says what is new in each one.

Read it before you update. When the first number goes up, such as from 1.4.0 to 2.0.0, there is something you need to do by hand, and it says what.

1. [Make a backup](#make-a-backup) of the database and `config/secret.key`.

2. Get the new version and apply it:

   ```sh
   cd /var/www/laf
   sudo git pull
   sudo composer install --no-dev --optimize-autoloader
   sudo -u www-data php bin/migrate.php
   sudo systemctl reload php8.5-fpm
   ```

3. Look at **Settings > Personal** again. It should show the new version.

`migrate.php` makes any changes the database needs, and says `schema up to date` when there are none. Don't skip the reload: until then, the old version keeps running.

Your `config.php`, `secret.key`, users and music aren't touched. New settings have sensible defaults, so an old `config.php` keeps working; compare it with `config/config.example.php` now and then to see what has been added.

### If something goes wrong

- **`git pull` says your changes would be overwritten.** You have edited one of Lossless and Found's own files. `sudo git status` lists them. Put your settings in `config/config.php`, and undo the edit with `sudo git checkout -- path/to/file`.
- **An error page after updating.** Run the commands in step 2 again, in order, and read what each one says. [Troubleshooting](Troubleshooting) shows where the logs are.
- **You want the old version back.** Go to its tag, for example `sudo git checkout v0.9.0`, run the `composer` command, and [restore the backup](#restore-a-backup) you made in step 1. A database that has been updated may not work with an older version. Run `sudo git checkout main` before you next update.
