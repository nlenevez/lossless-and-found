# Command-line tools

These run on the server, from Lossless and Found's folder and as the web server's user:

```sh
cd /var/www/laf
sudo -u www-data php bin/scan.php
```

| Tool | What it is for |
|---|---|
| [`scan.php`](#scan) | Look for new and changed music |
| [`migrate.php`](#apply-changes-to-libraries-and-the-database) | Apply changes to libraries and the database |
| `setup-code.php` | Show the link and code for the setup page of a new server |
| [`user-add.php`](#add-a-user) | Add a user |
| [`user-password.php`](#reset-a-password-or-two-factor) | Reset a password or two-factor |
| [`purge.php`](#clear-out-missing-songs) | Clear out songs that have been gone for a long time |
| [`import-subsonic-playlists.php`](#bring-playlists-from-a-subsonic-server) | Copy playlists from a Subsonic server |
| `keygen.php` | Make `secret.key`, once, when [installing](Installing#5-configure-lossless-and-found) |

## Scan

| Command | What it does |
|---|---|
| `php bin/scan.php` | Reads new and changed folders. The one to use normally |
| `php bin/scan.php --verify` | Checks every folder and file, which takes longer |
| `php bin/scan.php --rederive` | Also works out albums and Library health again. Use it after changing `collection_folders` |
| `php bin/scan.php --dry-run` | Shows what a scan would change, without changing anything |

Add `--quiet` for only the result, as the scheduled scans do.

For scripts: the exit code is 0 when all is well, 1 for an error, and 2 when a [safety check](Scanning#safety-checks) stopped the scan.

## Apply changes to libraries and the database

```sh
sudo -u www-data php bin/migrate.php
```

Run it after changing `music_folders` in `config.php`, and after every [update](Backups-and-upgrades#update-lossless-and-found). It is safe to run at any time. Let it finish: don't pipe it into something like `head`, which can cut it off half-way.

## Add a user

You can also do this on the [Users page](Users-and-permissions).

```sh
sudo -u www-data php bin/user-add.php juno
sudo -u www-data php bin/user-add.php robin --admin
```

It asks for a password. With `--admin` it also sets up two-factor there and then.

## Reset a password or two-factor

This is the way back in if you are the only admin and can't log in.

| Command | What it does |
|---|---|
| `php bin/user-password.php robin` | Asks for a new password, and logs them out of their browsers |
| `php bin/user-password.php robin --temporary` | Prints a temporary password, which they must change when they log in |
| `php bin/user-password.php robin --temporary --revoke-apps` | The same, and their app passwords stop working |
| `php bin/user-password.php robin --reset-2fa` | Turns off two-factor. Admins set it up again at their next login |
| `php bin/user-password.php robin --force-change` | They must choose a new password at their next login |

For example, for someone who has lost their phone and their recovery codes:

```sh
sudo -u www-data php bin/user-password.php robin --reset-2fa
```

## Clear out missing songs

Songs that disappear from the disk are only hidden, in case they come back. `purge.php` removes those that have been missing for more than 30 days, along with their stars, ratings, play history and places in playlists. This can't be undone.

```sh
sudo -u www-data php bin/purge.php
sudo -u www-data php bin/purge.php --yes
```

The first command only lists them. The second removes them. `--days=90` waits longer; 30 is the least. It refuses to run if the last scan didn't complete.

It removes them from Lossless and Found's index. It never touches your files.

## Bring playlists from a Subsonic server

This reads the playlists of one user on a Subsonic server and makes the same ones for a Lossless and Found user.

```sh
sudo -u www-data php bin/import-subsonic-playlists.php https://old-server.example.com robin robin
```

The first name is the user on the old server and the second is the user here. Type the old server's password when the command waits, and press Enter.

It only reports what it would do and how many songs it found here. When you are happy, run it again with `--apply` at the end.

- Songs are matched by folder and file name, then by title, artist and length.
- Public playlists are shared with everyone here. Add `--private` to keep them private.
- `--only=12,15` imports only the playlists with those numbers.
- A playlist is skipped if you already have one of the same name, so it is safe to run twice.
