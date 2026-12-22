# Playing music

Click the round play button on an album, or the small one beside a song. Playing a song puts the whole list it is in on the queue and starts there, so the rest follows.

![The player bar](images/player-bar.png)

From left to right: what is playing, a star for the song, repeat, **A↔B** loop, speed, shuffle, previous, play or pause, next, the time, volume, the queue, and the [now playing panel](Statistics-and-now-playing). Click the thin line above them to jump to another part of the song.

Some details worth knowing:

- **Gapless.** Albums that run together do so here, for FLAC, MP3, WAV and AAC (M4A) files. Other formats may have a short gap between songs.
- **Repeat** goes from off, to repeating the queue, to repeating one song. Hover over it to see which.
- **Previous** goes back to the start of the song. Click it again within three seconds for the song before.
- **Shuffle** mixes up the rest of the queue and leaves the current song playing.
- **Volume** is remembered in each browser.
- The play and skip keys on your keyboard or headphones work, as do the controls on a phone's lock screen.

## The queue

Click the queue button, or press `q`.

![The play queue](images/queue.png)

Click a song to jump to it, or ✕ to take it out. **Clear** empties the queue and stops the music.

The queue is saved on the server. Log in on another computer and it is there, paused where you left it. Subsonic apps that support saved queues can pick it up too.

## Play slower or faster

Click **1×** and drag the slider, from half speed to one and a half times. The pitch stays the same, which makes it handy for learning a part.

![The speed panel at 0.75×](images/speed.png)

**Reset to 1×** puts it back. So does reloading the page. At any other speed, there can be a short gap between songs.

## Repeat part of a song

Click **A↔B** while a song is playing. It loops 15 seconds, starting from where you are.

![The loop panel, repeating fifteen seconds](images/loop.png)

Drag **A** and **B** to set the start and end, or listen and click **Set to now** at the right moment. It goes well with a slower speed. **Cancel loop** ends it, and so does changing song.

## Keyboard shortcuts

They work whenever you aren't typing in a box.

| Key | Does |
|---|---|
| `Space` | Play or pause |
| `→` / `←` | Next / previous song |
| `q` | Show or hide the queue |
| `/` | Go to the search box |
| `g` then `h` | Home |
| `g` then `i` | Index |
| `g` then `p` | Playing |
| `g` then `s` | Starred |
| `g` then `l` | Playlists |
| `g` then `t` | Stats |

## Which formats play

FLAC, MP3, AAC (M4A), WAV, Ogg and Opus are sent as they are. The rest, such as Apple Lossless, WMA, APE and DSD, are converted to Opus while you listen. You don't have to do anything, though a converted song can take a moment to start.

You can have three converted songs going at once. A fourth, say on another device, has to wait for one to finish.

## If a song won't play

- **"Play a song first":** the loop needs something playing.
- **It stops after a lot of listening:** your admin can limit how many songs one person plays in an hour (normally 300).
- **Anything else:** reload the page. If that doesn't help, tell your admin: problems in the player are listed on their [Audit page](Security-and-audit).
