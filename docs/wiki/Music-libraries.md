# Music libraries

A library is a folder of music Lossless and Found reads. You can have one or several. They are listed under `music_folders` in `config/config.php`.

Lossless and Found never changes, moves or deletes anything in a library.

## Main and additional libraries

| | Main | Additional |
|---|---|---|
| Arranged as | Artist/Album/tracks folders | Any way you like |
| Browsed by | Folder | Artist and album, from the songs' tags, or folder |
| Where it plays | Web player, Subsonic apps and Sonos | Web player only |
| Who can hear it | New users get it automatically | Only people you tick on the [Users page](Users-and-permissions), admins included |
| [Library health](Library-health) | Checked | Not checked |
| In `config.php` | The default | `'kind' => 'extra'` |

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

## The marker file

Each library needs a small file named `.laf-library`, holding the same text as `library_id` in `config.php`. If it is missing or different, the scan stops.

This protects you when a disk fails to mount. Without it, an empty folder would look as if all your music had gone.

If you can't put a file in the music folder, keep it somewhere else on the same disk or share and give its full path as `marker`.

## Add a library

This adds an additional library called **Singles**, in `/srv/singles`.

1. Make the marker file, and check that the web server can read the folder:

   ```sh
   echo my-singles | sudo tee /srv/singles/.laf-library
   sudo -u www-data ls /srv/singles
   ```

2. Add it to `music_folders` in `/var/www/laf/config/config.php`, below the first one:

   ```php
   'Singles' => ['path' => '/srv/singles', 'library_id' => 'my-singles', 'local' => true, 'kind' => 'extra'],
   ```

   Leave out `'local' => true` if the folder is a mounted disk or network share. Leave out `'kind' => 'extra'` if it is a second main library.

3. Let nginx send its files. In `/etc/nginx/nginx.conf`, below the `/_media/Music/` line, add one with the same name as in `config.php`:

   ```nginx
   location /_media/Singles/ { internal; alias /srv/singles/; }
   ```

   Keep both slashes at the end, and don't leave out `internal`: it is what stops people fetching files without logging in.

4. Let PHP read it. In `/etc/php/8.5/fpm/pool.d/laf.conf`, add the folder to `open_basedir`:

   ```ini
   php_admin_value[open_basedir] = /var/www/laf:/srv/music:/srv/singles:/tmp
   ```

5. Apply it all, then scan:

   ```sh
   cd /var/www/laf
   sudo -u www-data php bin/migrate.php
   sudo nginx -t
   sudo systemctl restart php8.5-fpm nginx
   sudo -u www-data php bin/scan.php
   ```

   `migrate.php` should say `music folder added: Singles => /srv/singles`.

6. In **Settings > Users**, tick the library for everyone who should have it, yourself included, and choose **Save**.

If the songs are listed but won't play, check steps 3 and 4.

### One library over several folders

```php
'Mixed' => ['paths' => ['/srv/mp3', '/srv/more-mp3'], 'library_id' => 'my-mixed', 'local' => true, 'kind' => 'extra'],
```

Every folder needs its own marker file with the same text, a place in `open_basedir`, and its own nginx line. The first is `/_media/Mixed/`, the second `/_media/Mixed-2/`, and so on.

## Move or remove a library

**Moved the music?** Change `path` in `config.php`, the `alias` in `nginx.conf` and `open_basedir`, then repeat step 5. As long as the library's name and the folders inside it stay the same, stars, playlists and play counts are kept.

**Don't want it any more?** Take it out of `config.php` and run `migrate.php`. It disappears from Lossless and Found but nothing is deleted, so putting it back brings everything back.
