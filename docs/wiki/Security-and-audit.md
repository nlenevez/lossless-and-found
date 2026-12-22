# Security and audit

What Lossless and Found does to protect your server, and where to see what has been going on.

## The Audit page

**Settings > Audit** lists who did what, when, and from which address. Only admins can see it.

![The Audit page](images/audit.png)

| Filter | Shows |
|---|---|
| **All** | Everything |
| **Problems** | Scans that failed, lockouts, limits reached, recovery codes used, and songs that wouldn't play in someone's browser |
| **Logins** | Logins, failed logins and lockouts |
| **Accounts** | Changes to users, passwords, app passwords and two-factor |
| **Music** | Playlists, share links, downloads, scans that failed, and anything ignored in Library health |

There are 100 rows to a page; use **Older** and **Newer** for the rest. Problems stand out in colour. An address of "the server" means it was done with a command on the server.

![The Problems filter, with a scan that didn't complete](images/audit-problems.png)

When scanning has a problem, admins also see a notice on Home. [Scanning](Scanning#safety-checks) explains the reasons and what to do.

## Alerts

Lossless and Found never sends email. These events are shown on the Audit page and also written to the server's system log, with the tag `laf`:

- an admin logs in, or someone uses a recovery code
- a password is changed or a new app password is made
- someone is locked out
- someone reaches their daily limit, or seems to be downloading in bulk
- a scan fails (once, not at every scan until it is fixed)

To see them on Ubuntu:

```sh
sudo journalctl -t laf
```

If you already use a tool that watches system logs, point it at that tag to be told about them.

## Lockouts

After too many wrong passwords within 15 minutes, logging in is refused for 15 minutes:

| Wrong passwords | Who is locked out |
|---|---|
| 10 for one user from one address | That user, from that address |
| 30 from one address | Everyone at that address |
| 50 for one user from anywhere | That user, except from places where they are already logged in |

It ends by itself. Wrong passwords in Subsonic apps count too, so an app still trying an old password can lock out its owner.

If everybody gets locked out at once, your [reverse proxy](Reverse-proxies) is probably missing from `trusted_proxies`.

## How passwords are kept

- Passwords can't be read back by anyone, admins included. They are stored only as Argon2id hashes.
- Admins must use [two-factor login](Two-factor-login). Everyone else can choose to.
- Apps use [app passwords](Subsonic-apps#1-create-an-app-password), never the account password, so one lost phone can be cut off by itself.
- App passwords and two-factor secrets have to be readable by Lossless and Found, so they are encrypted with `config/secret.key`. Keep that file private and [backed up](Backups-and-upgrades).
- Security changes ask you to confirm it's you, even if you are logged in.

## What you should do

- Use [HTTPS](Installing#8-turn-on-https).
- Let only the web server read `config.php` and `secret.key`, as in [Installing](Installing#5-configure-lossless-and-found).
- Mount music read-only if you can. Lossless and Found never needs to write to it.
- Install updates to the server's system and to [Lossless and Found](Backups-and-upgrades#update-lossless-and-found).
- [Disable](Users-and-permissions#what-each-button-does) accounts nobody uses.

Found a security problem in Lossless and Found itself? Report it privately, as `SECURITY.md` on the project's GitHub page explains.

Keep the example `nginx.conf`'s log format as well. Subsonic apps can put a password in the web address, and that format leaves it out of the log.
