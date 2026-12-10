# Router login, About and the rest of the menu

This page covers the menu itself and the entries that have no page of their own in this guide.

## The menu

| Entry | Simple | Advanced | View only |
|---|---|---|---|
| **Overview**, **Networks**, **Health** | yes | yes | yes |
| **Protection**, **DNS**, **Backups** | yes | yes | no |
| **Firewall**, **Events** | no | yes | yes |
| **Emergency stop** | yes | yes | switched off |
| **Router login** | yes | yes | no |
| **Updates**, **Remove CalmWall**, **About**, **Log out** | yes | yes | yes |
| **Advanced features** | yes | no | no |
| **Switch to Simple mode** | no | yes | no |
| **Open full OPNsense**, the theme button | yes | yes | yes |

- In View only the menu also says "Mode: View only" ([Just look](just-look.md)).
- **Updates** has its own page: [Updates](updates.md).
- **Remove CalmWall** has its own page: [Leaving CalmWall](leaving-calmwall.md).
- The list of devices, **Who is online**, has no menu entry. Open it from the device numbers on the [Overview](overview.md).

## Router login

CalmWall has no login of its own: these are OPNsense's login features.  
Only a member of OPNsense's admins group can use this page.

Five buttons really change something:

**Turn on two-step login**

With two-step login, the router asks for a code from your phone and your password.  
You have 10 minutes for steps 1 to 6.

1. Click **Show the code to scan**.
2. Open an authenticator app on your phone and scan the code. If you cannot scan, type the setup key into the app.
3. Click **Print the key** and keep the card in a safe place. You need it if you lose your phone.
4. Type the 6-digit code the app shows and click **Check the code**. The page says "The code is right. Nothing has changed yet."
5. If the page lists users who have no code of their own, tick **I understand**: they can no longer open the router page.
6. Click **Turn on two-step login**, type your current password and click **Continue**.
7. The window "Log in again to keep this change" opens and your login ends. The login page opens by itself, or click **Log in again**.
8. Log in within 5 minutes. In the password field, type the 6-digit code first, then your password, with no space.  
   If you do not log in, the old login comes back by itself.

**Save the new password**

1. Type the new password twice: at least 12 characters.
2. Click **Save the new password**, type your current password and click **Continue**.
3. The window "Log in again to keep this change" opens. Log in with the new password within 5 minutes.  
   If you do not, the old password comes back by itself.

**Use 60 minutes**

It shows when the router page logs you out only after more than 60 minutes without activity.  
It asks for your current password.

**Only from trusted networks**

It shows when the router page also opens from networks that are not Trusted. It closes the page for those networks.

1. Click it. The window "Checking the change" opens.
2. If your browser cannot reach the router within 2 minutes, the change is undone by itself.

The button is refused while you are connected through one of those networks.

**Turn off two-step login**

It asks "Turn off two-step login?" (**Turn off**) and for your current password.  
It works at once, with no new login.

If you lose your phone: type the setup key from your printed card into a new authenticator app. Without the key, follow **If you lose your phone** on the page.

What the Router login page changes on the router:

- Two-step login on: your setup key is saved with your OPNsense user, and the login server "CalmWall login with code" becomes the only way to log in to the router page.
- Two-step login off: the router page uses OPNsense's "Local Database" (password only) again.
- New password: the password of your OPNsense user, also for the console and SSH.
- **Use 60 minutes**: OPNsense's time until an unused login ends.
- **Only from trusted networks**: firewall rules that block the router page in the listed networks.

A backup is made before each login change, and each one gets a line in [Events](events.md).

## About

**About CalmWall** shows the version and links to OPNsense, its documentation and its licence.

## Log out

**Log out** ends your login to the router.  
If changes are not applied yet, CalmWall asks first.  
Then you see "You were signed out". **Sign in again** opens the login page.

## Simple and Advanced

Simple hides **Firewall**, **Events** and the expert parts of pages.

- **Advanced features** (Simple mode, in the menu and on the Overview): shows a warning first. Click **Show advanced features** or **Stay in simple mode**.
- **Switch to Simple mode** (Advanced mode, under **Log out**): switches at once.

The router remembers the mode. Nothing else changes.

## Open full OPNsense

**Open full OPNsense** asks "Open the full OPNsense?".

- **Open OPNsense**: opens it in a new tab.
- **Don't show this again**: tick it to skip the question in this browser.

If you change something CalmWall created there, CalmWall shows it on the [Health](health.md) page.

## The theme button

The small button next to **Open full OPNsense** switches the colours: "Theme: system", "Theme: light", "Theme: dark".  
The choice is remembered in this browser only.
