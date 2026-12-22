# Music libraries

A library is a folder of music Lossless and Found reads. You can have one or several. An admin manages them in **Settings > Libraries**.

Lossless and Found never changes, moves or deletes anything in a library.

## Main and additional libraries

| | Main | Additional |
|---|---|---|
| Arranged as | Artist/Album/tracks folders | Any way you like |
| Browsed by | Folder | Artist and album, from the songs' tags, or folder |
| Where it plays | Web player, Subsonic apps and Sonos | Web player only |
| Who can hear it | New users get it automatically | Only people you tick on the [Users page](Users-and-permissions), admins included |
| [Library health](Library-health) | Checked | Not checked |

An additional library suits loose singles, demos, DJ mixes or an old collection you haven't sorted.

![An additional library](images/additional-library.png)

The first library in the list is the one people see on Home.

## How to arrange the main library

```text
/srv/music
├── .laf-library
├── Tin Lantern Parade
│   ├── artist.jpg
│   └── Lights on the Causeway (2014) [FLAC]
│       ├── cover.jpg
│       ├── 01 - Tin Lantern Parade - Causeway.flac
│       └── 02 - Tin Lantern Parade - Paper Weather.flac
└── Compilations
    └── Songs for a Long Drive (1998) [MP3]
        └── 01 - Copper Heron - Early Start.mp3
```

- **Artist folder, then album folder, then songs.** That is all Lossless and Found needs to play them. The year, format and numbers in the names are what [Library health](Library-health) checks for.
- **Albums on several discs:** use a folder for each disc (`CD1`, `CD2`), or keep them together with three-digit numbers: `101` is disc 1, track 1. Disc folders show up as separate albums.
- **Compilations:** folders such as `Compilations` and `Soundtracks` hold albums by many artists. An admin can add others in [**Settings > Server**](Configuration#in-the-browser).
- **Covers:** `cover.jpg` in the album folder. `folder`, `front` and `album` work too, as `.jpg` or `.png`. Otherwise Lossless and Found uses the largest picture in the folder, or the one inside the songs.
- **Artist pictures:** `artist.jpg` in the artist folder.

Hidden files are ignored, and so are a NAS's own `@eaDir`, `#recycle` and `#snapshot` folders.

## Add a library

![Settings, Libraries: the list, and the form to add one](images/libraries.png)

1. Put the music in a folder inside one of your [music folders](#music-folders), such as `/srv/music/Singles`. No two libraries can overlap, so if your main library is the whole of `/srv/music`, move its artists into a folder of their own first and change its folder under **Edit**.
2. In **Settings > Libraries**, give the new library a name and choose its folder and how it is arranged.
3. Choose **Add library**. The first scan starts within a minute.
4. In **Settings > Users**, tick it for everyone who should have it, unless you let everyone use it when you added it.

Lossless and Found checks the folder before it saves: it has to be there, hold music and not be part of another library.

An additional library can have several folders. Choose **Edit** and add another.

## Change or hide a library

- **Rename it:** its web addresses stay the same.
- **Moved the music?** Change its folder. Stars, playlists and play counts are kept as long as the folders inside it are the same.
- **Don't want it any more?** Hide it. Nothing is deleted, so showing it again brings everything back. The first library can't be hidden, because Home and the apps use it.

Libraries can't be changed or hidden while a scan is running. Try again when it has finished.

## Music folders

`media_roots` in `config/config.php` lists the folders on the server that hold music. Admins can only use folders inside them, so nobody can reach the rest of the server from the browser. With Docker they are `/music` and each folder in `/libraries`: see [More libraries](Docker#more-libraries).

To add one, for example a second disk at `/mnt/disk2`:

1. Make its [marker file](#the-marker-file), and check that the web server can read the folder:

   ```sh
   echo disk2 | sudo tee /mnt/disk2/.laf-library
   sudo -u www-data ls /mnt/disk2
   ```

2. Add it to `media_roots`:

   ```php
   '/mnt/disk2' => ['library_id' => 'disk2'],
   ```

   Add `'local' => true` if it is an ordinary folder on the server's system disk, not a mounted disk or share.

3. Let nginx send its files. In `/etc/nginx/nginx.conf`, below the `/_files/srv/music/` line, add one with the same path twice:

   ```nginx
   location /_files/mnt/disk2/ { internal; alias /mnt/disk2/; }
   ```

   Keep both slashes at the end, and don't leave out `internal`: it is what stops people fetching files without logging in.

4. Let PHP read it. In `/etc/php/8.5/fpm/pool.d/laf.conf`, add it to `open_basedir`:

   ```ini
   php_admin_value[open_basedir] = /var/www/laf:/srv/music:/mnt/disk2:/tmp
   ```

5. Apply it all:

   ```sh
   cd /var/www/laf
   sudo -u www-data php bin/migrate.php
   sudo nginx -t
   sudo systemctl restart php8.5-fpm nginx
   ```

If songs are listed but won't play, check steps 3 and 4.

## The marker file

Each music folder needs a small file named `.laf-library`, holding the same text as its `library_id` in `config.php`. If it is missing or different, the scan stops.

This protects you when a disk fails to mount. Without it, an empty folder would look as if all your music had gone.

If you can't put a file there, keep it somewhere else on the same disk or share and give its full path as `marker`.

## If your libraries are in config.php

Before 0.13.0, libraries were listed in `config.php` under `music_folders`. That still works, but then they can't be changed in the browser. To switch:

1. Add `media_roots` with the folders your libraries are in, and an nginx line for each, as [above](#music-folders). Use the `library_id`, `local` and `marker` your libraries have now.
2. Take `music_folders` out of `config.php`.
3. Run `php bin/migrate.php`, check nginx with `nginx -t`, and restart PHP and nginx.

Your libraries stay as they are, with their stars, playlists and play counts. The old `/_media/` lines in `nginx.conf` can go once everything plays.
