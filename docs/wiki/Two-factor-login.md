# Two-factor login

With two-factor on, logging in needs your password and a six-digit code from an app on your phone. Someone who learns your password still can't get in.

Admins must use it. For everyone else it is optional, and a good idea.

Any authenticator app works: the ones from Google and Microsoft, or a password manager that makes codes.

## Turn it on

Admins are taken to this page the first time they log in. Everyone else:

1. Open **Settings**, then **Devices**. Type your password in **Your password to manage app passwords** and click **Confirm**. This tells Lossless and Found that it is really you.
2. Go to **Two-factor** and click **Set up two-factor**.
3. Scan the picture with your authenticator app. If you are on the phone that has the app, tap **Open in an authenticator on this device** instead. You can also type the key in by hand.
4. Enter the code the app shows and click **Turn on two-factor**.

![The QR code to scan, and the box for the code](images/two-factor-setup.png)

"That code didn't match" usually means the code had just changed. Try the next one. If it keeps happening, check that your phone sets its clock automatically.

## Save your recovery codes

Next, you get ten recovery codes. Each one logs you in once if you lose your phone.

![Ten recovery codes](images/recovery-codes.png)

**They are shown only now.** Print them or put them in a password manager. Don't keep them only on the phone they are meant to replace. Then click **I've saved them**.

## Log in with a code

After your password, Lossless and Found asks for a code. Open your authenticator app, type in the six digits and click **Verify**.

If you don't have your phone, click **Lost your authenticator?**, type in one of your recovery codes and click **Log in**. Capitals and dashes don't matter. That code won't work a second time.

![The code page, with the recovery code box open](images/two-factor-login.png)

## Change phones, or get new recovery codes

Go to **Settings**, then **Two-factor**. If you logged in more than 15 minutes ago, Lossless and Found first asks you to confirm it's you, then brings you back.

![Two-factor settings](images/two-factor-on.png)

- **Move to a new authenticator** shows a new picture to scan. The old app keeps working until you have entered a code from the new one.
- **Replace them with new ones** makes ten new recovery codes. The old ones stop working.

## Lost your phone and your recovery codes?

Ask someone who can get onto the server itself. They can turn two-factor off for your account [from the command line](Command-line-tools#reset-a-password-or-two-factor).
