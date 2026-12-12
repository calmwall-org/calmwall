# Backups

A backup is a copy of all router settings at one moment: networks, firewall rules, DHCP, DNS and the other OPNsense settings.  
On the **Backups** page you undo the last change or go back to an earlier moment. The backups stay on the router.

In View only the page is not there.

## When a backup is made

- By itself, before CalmWall applies a change to the settings.
- By itself, before an update that CalmWall installs.
- By itself, before an undo or a restore. So you can go back from those too.
- When you press **Create backup**.

## What the page shows

**Last change**: the last change and its time, with the button **Undo last change**.  
If the change did not go through completely, the line adds "was not fully applied".

**All backups**: the newest 10, newest first, each with its time and a title.

| Title | Meaning |
|---|---|
| "Before: …" | Names the change that came after this backup. |
| "Manual backup" / "Manual backup: …" | Your own backup, with your note. Marked **Manual**. |
| "Before the update to …" | Made before an update. Marked **Before an update**. |

Below the list: how much space the backups use and how much is free.

## Buttons

- **Create backup**: the window "Create a backup now?" takes an optional note, for example "before the holidays". Press **Create backup**.
- **Delete**: only on manual backups. The window "Delete this backup?" asks first.
- **Show older backups (…)**: shows the whole list.

Undo, **Restore** and **Delete** need a user who is in the OPNsense group **admins**.

Two buttons really change something:

**Undo last change**

1. Press **Undo last change** (here, or **Undo** on the Overview).
2. The window "Undo the last change?" names the change and lists what goes back, for example 'Network "Guests" is removed again'.
3. Press **Undo**. The router goes back to the backup made just before that change.

The undone change then shows as "Undo: …". Pressing **Undo last change** again brings it back.

**Restore** (go back to an earlier moment)

1. Press **Restore** on the row of the backup.
2. The window "Restore the backup of …?" lists what changes for your networks and exceptions.
3. Press **Restore**. You see "Restoring… this takes a few seconds. Keep this page open."

A restore brings back the whole router configuration of that moment. Settings you changed in OPNsense itself since then, for example rules added by hand, go back too.

Three things stay as they are now:

- **The router logins**: users, passwords, two-step login and its settings. An old password never comes back with a backup.
- **The Emergency stop and paused networks.**
- **The installed versions** of CalmWall and OPNsense. For those, use **Undo update** on the [Updates](updates.md) page.

## The check afterwards

After an undo or a restore the window "Checking the change" opens.  
The page checks by itself that your browser still reaches the router. You do not have to press anything.  
If the check is slow, a **Try again now** button appears.  
If the router is not reached within 2 minutes, it undoes the restore by itself.

## How many backups are kept

| Kind | Kept |
|---|---|
| Automatic backups | Up to the newest 30; fewer when all backups would use more than 100 MB. |
| Backups from before an update | The newest 5. |
| Manual backups | Until you delete them, at most 20. With 20, **Create backup** is grey. |

- If all backups together are larger than 100 MB, the oldest automatic ones are removed first.
- Manual backups are never removed by the router.
- The backup that **Undo last change** needs is never removed.

## If it does not work

- "A change is waiting for your confirmation (… left). Try again after that.": wait, then try again.
- "Another change is being applied right now (usually under a minute). Try again after that.": wait, then try again.
- "This backup was made by a newer CalmWall. Undo the update first."
- "This backup is damaged and cannot be restored."

## What this changes on the router

- **Create backup**: only saves a copy of the settings. Nothing else changes.
- An undo or a restore: first a backup of the settings as they are now. Then the old settings are loaded and the router is set up from them again: networks (VLANs), addresses, DHCP, DNS, firewall rules and protection.
- Changes that were saved but not applied yet are thrown away.
- Events gets a line: "Last change undone: …" or "The backup of … was restored."
