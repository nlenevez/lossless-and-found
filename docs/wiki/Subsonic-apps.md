# Subsonic apps

Lossless and Found works with apps made for Subsonic servers. There are many, for iPhone, Android, Windows, Mac and Linux. Amperfy, AVSub and play:Sub are three for the iPhone.

Apps don't use your normal password. Each one gets its own **app password**, so you can cut off a lost phone without changing anything else.

## 1. Create an app password

1. Open **Settings**, then **Devices**.
2. Confirm that it is you, with your password or your two-factor code. You won't be asked again for 15 minutes.
3. Type a name for the device, such as "Phone".
4. If you see **Access**, choose **Stream + download (offline sync)** if the app should keep songs on the device. Otherwise leave it on **Stream only**. You see this only if your admin allows downloads.
5. Click **Create app password**.

![A new app password on the Devices page](images/app-password.png)

**It is shown once.** Type or paste it into the app before you leave the page. If you lose it, revoke it and make another.

## 2. Set up the app

Add a server in the app, with:

| The app asks for | Enter |
|---|---|
| Server address or URL | The address you use in the browser, such as `https://music.example.com`. No `/rest` at the end. |
| Username | Your Lossless and Found username |
| Password | The **app password** |

If it asks for a server type, choose Subsonic or OpenSubsonic.

## What works

Browsing, search, playing, stars, ratings, playlists, bookmarks, the saved queue and lyrics stored in your files. What you play in an app shows up in your [stats](Statistics-and-now-playing).

Apps see the main library. Additional libraries are only in the web player.

Podcasts, internet radio, video, chat and jukebox aren't part of Lossless and Found. If the app has buttons for them, they will be empty or give an error.

## Revoke a device

Go to **Settings**, **Devices** and click **Revoke** beside it. The app stops working at once.

**Browsers**, on the same page, lists where you are logged in. **Sign out** ends one of those.

## If the app can't connect

| Problem | Try |
|---|---|
| "Wrong username or password" | Use the app password, not your own. Your own never works in apps. |
| It worked, and now it doesn't | Look on the Devices page: was the password revoked? After many failed tries, the app is locked out for 15 minutes. |
| "User is not authorized for the given operation" when saving songs | The app password is **Stream only**. Make one with **Stream + download**. If you don't see that choice, ask your admin to allow downloads. |
| Songs or albums are missing | They may be in an additional library, or [not scanned yet](Scanning). |
| A certificate error | Tell your admin. Apps are often stricter about this than browsers. |
