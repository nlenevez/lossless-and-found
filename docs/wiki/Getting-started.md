# Getting started

You need three things from whoever runs the server: its address, your username and a password.

## Log in

Open the address in a web browser. Any recent version of Chrome, Edge, Firefox or Safari will do.

![The login page, with username and password](images/login.png)

You stay logged in on that browser for 90 days after your last visit, unless your admin has changed that.

## Your first time

A new account comes with a temporary password. Lossless and Found asks you to replace it straight away.

![Choosing a new password](images/choose-password.png)

Your new password:

- has at least 12 characters
- is different from the old one
- doesn't contain your username

If you are an admin, setting up [two-factor login](Two-factor-login) comes next. Have an authenticator app ready on your phone.

## Find your way around

The menu has the same six pages in every look:

| Page | What it is for |
|---|---|
| **Home** | Album covers: random, recently added, most played and more |
| **Index** | Every artist, A to Z |
| **Playing** | What people are listening to now |
| **Starred** | Your favourites |
| **Playlists** | Yours, and ones others have shared |
| **Stats** | What you have played |

Search is at the top. The player is along the bottom, and music keeps playing while you move around, settings included. It stops if you pause, close the tab or log out.

If you have more than one library, buttons with their names appear in the menu. Click one to switch. Home, Index and Search all show the library you are in.

## Change your password

Open **Settings**, then **Password**. Changing it logs you out of every other browser. Apps carry on working, because they have [their own passwords](Subsonic-apps). To cut those off too, tick **Also revoke all app passwords**.

## Trouble logging in

| You see | What to do |
|---|---|
| "Wrong username or password." | Check for a capital or a space. If you have forgotten the password, ask your admin for a temporary one. |
| "Too many attempts. Try again in 15 minutes." | Wait 15 minutes. Trying again sooner doesn't make the wait longer or shorter. |
| "That took too long. Log in again." | You have 5 minutes to enter a two-factor code. Start again. |
| The login page comes straight back, with no message | Tell your admin. The server's address is probably [set up wrongly](Troubleshooting#the-login-page-comes-back-without-an-error). |

Lossless and Found never sends email, so there is no "forgot password" link. A message that claims to be from it isn't.
