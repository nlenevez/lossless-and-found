# Users and permissions

Admins look after accounts in **Settings > Users**.

If the page says "To change users, first confirm it's you on the Devices page", click **Devices** and enter your code. It brings you back. You are asked again after 15 minutes.

![The Users page](images/users.png)

## Add a user

1. Under **Add a user**, type a **Username**: 2 to 64 letters, digits, dots, dashes or underscores.
2. Choose a **Role**. A **user** listens. An **admin** can also manage users and see Library health and Audit.
3. Choose **Add user**.
4. Copy the temporary password. It is shown once.

Send it to them yourself, along with your server's address: Lossless and Found never sends email. They choose their own password when they first log in, and admins also set up [two-factor login](Two-factor-login). You can point them to [Getting started](Getting-started).

## What each button does

| Button | What it does |
|---|---|
| **Temporary password** | Replaces their password with one you can pass on, and logs them out of their browsers. For someone who has forgotten theirs. Tick **and revoke app passwords** if somebody else may have had access: their apps then stop working too |
| **Require change at next login** | They must choose a new password next time. **Don't require change** cancels it |
| **Allow downloads**, **Remove downloads** | Whether their Subsonic apps may save songs for offline listening |
| **Allow share links**, **Remove share links** | Whether they may make public [share links](Share-links). Admins always can |
| **Disable**, **Enable** | Stops them logging in, in the browser and in apps, without deleting anything. You can't disable yourself |

Accounts can't be deleted, only disabled. Nor can a role be changed on this page.

For someone who has lost their authenticator app and recovery codes, see [Reset a password or two-factor](Command-line-tools#reset-a-password-or-two-factor).

## Libraries

With more than one library, each person has a tick box for each. Change the ticks and choose **Save** beside them.

- New users get every **main** library there is when you add them.
- A library you add later isn't given to anyone who already has an account. Tick it for them.
- [Additional libraries](Music-libraries#main-and-additional-libraries) are never given automatically, not even to admins.

## Playlists

Everyone can make playlists. An admin can edit any playlist that has been [shared with everyone](Playlists-and-stars) on the server, but not see other people's private ones.

## Limits

Limits stop a stolen password from being used to copy your whole library. Normal listening doesn't come near them.

| Limit | Per person | Change it |
|---|---|---|
| Songs streamed | 300 different songs an hour | [**Settings > Server**](Configuration#in-the-browser) |
| Songs downloaded | 1,500 an hour | [**Settings > Server**](Configuration#in-the-browser) |
| Data streamed | 20 GB a day | Can't be changed in the settings yet |
| Songs being converted at the same time | 3 | Fixed |

Someone who reaches a limit can't start more songs until time has passed. Lossless and Found notes it under **Settings > Audit** when someone reaches the daily limit, or fetches so much that it looks like bulk downloading.
