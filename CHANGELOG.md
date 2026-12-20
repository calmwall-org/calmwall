# Changelog

## 0.5.5

1. Setup now starts Active Protection in **Only warn me** mode—it logs threats without blocking until you turn blocking on from the Protection page.
2. Enabling blocking now opens a dialog first with what it needs and a warning that some NICs can drop traffic on the port; you have to tick "I have read this" to confirm. The simple Protection card no longer flips into blocking on its own.
3. If auto-rollback fails, CalmWall now shows "Not undone" and points you to Backups instead of claiming it was undone.
4. In **Only warn me** mode, Overview counts threats as seen rather than blocked, and the weekly chart uses the same label.
5. The Firewall page now has a single summary line for rules and aliases created outside CalmWall, which CalmWall leaves alone.
6. If Intrusion Detection is already enabled in OPNsense, CalmWall drops into **View only** mode and explains why.
7. Removing CalmWall now spells out what stays behind for Active Protection: blocking, warnings only, or nothing.
8. User guides are updated to match.
9. Domain checks now parse OPNsense 26.7.11+ responses properly (previously reporting blocked domains as "Not blocked"), and fall back to a clear error if the response can't be read.
10. Changes to the DNS filter (new level, Always block, Always allow) take effect right away, and a new level or Always allow no longer leaves the filter nearly empty for up to a minute during the switch..

Known issue: When you block or unblock a domain, a device or browser that used it recently can hold on to the old answer for a few minutes (up to an hour after unblocking). The router applies the change right away, and we're working on this for the next release.

## 0.5.4

1. Toggling two-step login now keeps your other auth servers (LDAP, RADIUS) intact.
2. The confirmation window is safer: confirming and auto-rollback can no longer race and both fire; the timer tracks uptime instead of wall-clock time so clock changes can't stretch it; any change where the window can't be saved rolls back right away; and if a restore fails, CalmWall brings the networks back up.
3. Block now warns that on some NICs blocking can stop traffic on the port, with help text on how to turn it off from the console.
4. Fixed the confirmation line shown after an upgrade.
5. Security: CalmWall's router actions are now restricted to admins, more secrets are masked in more places, and `SECURITY.md` now includes a "How CalmWall is built for safety" section plus private vulnerability reporting.
6. Thanks to luuvasara (https://github.com/luuvasara) for an external code review and a private security report..

## 0.5.3

1. Firewall rules are now short and identical across all networks — what can reach what is handled by two aliases per network. After updating, Health will ask you to apply the rules once, and your existing access stays the same.
2. Per-network DNS servers are gone: every CalmWall network now uses this router's DNS. Any network with custom DNS switches over once you click Apply, and devices pick it up the next time they reconnect.
3. After an OPNsense update reboots the router, the Check step now confirms that the update is installed and the router is up, letting you know you're online and safe to close the page.
4. Security hardening: tighter checks on several internal API calls and temp files, plus error messages no longer leak internal details..

## 0.5.2

1. Logging in on a router installed from the CalmWall image now opens CalmWall straight away.
2. Added an "Update lists now" button under Protection to fetch threat lists immediately and show when they can be updated again.
3. After an OPNsense update reboots the router, the Updates window now shows that it’s finishing up and checking, instead of offering Download again.
4. Clicking a network's Internet cell on the access map now jumps straight to its underlying setting.
5. Added Restart and Shut down to the menu, complete with a confirmation prompt and a waiting screen until the router comes back online.
6. The DNS filter now shows the actual count of blocked domains alongside the list date.
7. The live traffic chart updates every second with a smoother line, and the menu got a calmer new look..

## 0.5.1

1. Removing CalmWall no longer prevents Intrusion Detection from starting in OPNsense. If you already removed version 0.5.0 and still use Intrusion Detection, just go to Services → Intrusion Detection and hit Apply once.
2. On a self-configured router (View only), installing CalmWall no longer messes with Intrusion Detection.
3. The Repair button on the Health page now also fixes a CalmWall network if it was changed in OPNsense, and it shows you exactly what it’s going to restore.
4. Overview now only claims connection quality is measured when it actually is. Active Protection level names are consistent everywhere.
5. Only admins can install CalmWall updates now. We also replaced the old spare signing key with a new one.

## 0.5.0

First public release.

1. Setup wizard, Networks, Firewall, DNS filter, Active Protection, Health, Backups and Updates.
2. Works on OPNsense 26.7 or newer (amd64). Install from the image on a clean router, or as a package on an existing OPNsense.
3. If you already configured OPNsense yourself, CalmWall opens in View only and changes nothing.
4. Updates are installed only when the signature matches the CalmWall key.
