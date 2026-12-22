# Sonos S1

Lossless and Found can be a music service in the **Sonos S1** app. The speakers then play straight from your server.

This is for S1. The newer Sonos app (S2) hasn't been tested.

```mermaid
flowchart LR
  A["Sonos S1 app"] -->|"browse and search"| T["Lossless and Found"]
  A -->|"play this"| S["Speaker"]
  S -->|"fetch the music"| T
```

## Before you start

- You need an **[app password](Subsonic-apps#1-create-an-app-password)** for Sonos. Call it "Sonos" so you can recognise it later.
- The speakers must be able to open your Lossless and Found address over **https**.
- The server's certificate must use an **RSA key**. S1 speakers can't use the ECDSA certificates that Certbot and Caddy make by default. This is a job for your admin: see [below](#certificates-for-s1-speakers).

## 1. Tell the speakers about Lossless and Found

Do this once, on any one speaker.

1. In the Sonos app, open **Settings**, then **About My Sonos System**, and note the IP address of a speaker.
2. On a computer on the same network, open `http://SPEAKER-ADDRESS:1400/customsd.htm`.
3. Fill in the form, using your own address in place of `music.example.com`:

| Field | Value |
|---|---|
| SID | `246`, or any number from 240 to 253 that isn't in use |
| Service Name | `Lossless and Found` |
| Endpoint URL | `https://music.example.com/ws/sonos` |
| Secure Endpoint URL | `https://music.example.com/ws/sonos` |
| Polling Interval | `300` |
| Authentication SOAP header policy | `Session ID` |
| Strings Table | Version `1`, address `https://music.example.com/sonos/strings.xml` |
| Presentation Map | Version `1`, address `https://music.example.com/sonos/presentationMap.xml` |
| Container Type | `Music Service` |
| Capabilities | Tick **Search** only |

4. Send the form.

## 2. Add it in the Sonos app

Go to **Add Music Services**, choose **Lossless and Found** and say you already have an account. Log in with your Lossless and Found username and the **app password**.

## What you get

| Menu | Shows |
|---|---|
| **Folders** | Your music as it is arranged on disk |
| **Artists**, **Albums** | By tags |
| **Recently added** | The newest 500 albums |
| **Playlists** | Yours and shared ones |
| **Starred** | Your favourites |
| **Shuffle** | 100 random songs |

You can search for artists, albums, songs and folders. Playing a folder or an artist queues up to 1,000 songs.

Not possible from the Sonos app: starring, changing playlists, and playing additional libraries. Use the web player for those.

S1 speakers can't play everything. Songs over 16-bit or 48 kHz, and formats such as DSD and Opus, are converted as they play. You can't skip forward or back within a converted song.

## Stop using it

Revoke the app password on the **Devices** page. That signs out every speaker in the house.

## Certificates for S1 speakers

*For admins.* S1 speakers need TLS 1.2 with an RSA certificate and one of these ciphers: `ECDHE-RSA-AES256-GCM-SHA384` or `ECDHE-RSA-AES128-GCM-SHA256`. Serve the full chain. With Certbot, ask for an RSA key like this:

```sh
sudo certbot certonly --key-type rsa -d music.example.com
```

nginx can serve both kinds side by side: give it two pairs of `ssl_certificate` and `ssl_certificate_key` lines, and each visitor gets the one it can use.

## If it doesn't work

| Problem | Try |
|---|---|
| The `customsd.htm` page doesn't open | You must be on the same network as the speaker. Check the address, and that you typed `http`, not `https`. |
| Lossless and Found isn't in the list of services | Give it a minute, then restart the Sonos app. If it is still missing, fill in the form again with another SID. |
| "Unable to connect" when you add it | It is nearly always the certificate. See above. |
| It asks for the password again | The app password was revoked, or your account was disabled. |
| You changed something and the app still shows the old version | Fill in the form again with version `2` for the Strings Table and the Presentation Map. |

Admins can set `'sonos' => ['debug' => true]` in [config.php](Configuration) to log what the speakers ask for in PHP's error log. Passwords aren't logged.
