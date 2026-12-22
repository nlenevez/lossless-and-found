# Library health

**Library health** lists things worth tidying in your main libraries: missing covers, tags that don't match the file name, unreadable songs and so on. Admins open it from the top of any page or from **Settings**.

Nothing here stops music from playing, apart from "Unreadable files". Lossless and Found only reports: it never renames or changes a file.

![Library health](images/library-health.png)

Problems are grouped by album folder. Choose a check at the top to see only that kind.

- **Fixed something?** It drops off the list after the next scan.
- **Happy with it as it is?** Choose **Ignore**. **Show ignored** lists what you have ignored, with **Un-ignore** beside each.
- **Working through a lot?** **Export CSV** gives you the list as a spreadsheet.

[Additional libraries](Music-libraries#main-and-additional-libraries) aren't checked.

## The checks

| Check | What to do |
|---|---|
| Empty folders | Delete the folder |
| Extra artwork | Keep only the front cover |
| Album folder names | Rename to `Album (YYYY) [FORMAT]`, such as `Origami Harbour (2009) [MP3]` |
| Track file names | Rename to `NN - Artist - Title.ext`, such as `02 - The Paper Ferries - Origami Harbour.mp3` |
| Track numbering | Use two digits on a single disc, and three when discs share a folder (`201` is disc 2, track 1) |
| Filename artist, title, disc or number ≠ tag | Correct the file name or the tag, whichever is wrong |
| Artist, album or year folder ≠ tag | Correct the folder name or the tag |
| [FORMAT] ≠ files | Correct the format in the folder name |
| Mixed album artists | Give every song in the album the same album artist tag |
| Duplicate track numbers | Correct the track number tags |
| Missing tags | Add the title, artist, album or track number |
| No cover art | Add `cover.jpg` to the folder |
| Unreadable files | The file is damaged: copy or rip it again |
| Audio outside an album | Move the songs into an artist and album folder |
| Possible collection folders | The folder seems to hold albums by many artists. Add it to [`collection_folders`](Configuration#optional-settings), or ignore it |

A tag editor such as [MusicBrainz Picard](https://picard.musicbrainz.org/) or [Mp3tag](https://www.mp3tag.de/en/) can fix many songs at once.

## Show the path from your own computer

If you reach the music over the network, Lossless and Found can show the path you would use, ready to copy. In `config.php`:

```php
'library_share_paths' => ['Music' => '\\\\nas\\music'],
```

In this file each `\` is typed twice, so that one means `\\nas\music`.

With a Windows path like this, the CSV file also gets a `command` column. For problems with one clear fix, it holds a PowerShell command that makes it. Read each command before you run it: it changes your files.
