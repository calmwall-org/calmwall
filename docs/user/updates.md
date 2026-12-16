# Updates

**Updates** shows which updates wait, installs them and lets you undo the last update.  
It is at the bottom of the menu. A dot on the menu entry means an update is available that you have not skipped.

The router looks for updates once a day, at 03:00 unless you change the time.

## What the page shows

- At the top: "Installed: CalmWall … · OPNsense …" and the time of the last check.
- If the check failed: "Could not check for updates." A failed check is never shown as "up to date".
- The result of the last update, with **Undo update** where that is possible.
- **Where CalmWall updates come from**: the fingerprint of the CalmWall key, to compare with the one on calmwall.org.

Three cards, never mixed:

| Card | What it shows |
|---|---|
| **CalmWall** | A newer CalmWall, marked **Fix** or **New features**, with "What's new:". |
| **OPNsense update** | A newer OPNsense of the same series. |
| **OPNsense major version** | The next OPNsense series, marked **Tested with CalmWall ✓** or **Not tested with CalmWall yet**. |

An OPNsense card may also say **Security fixes** or "Known issue with CalmWall: …".

## Buttons

- **Check now**: looks for updates at once (up to 2 minutes).
- **Update in OPNsense**: opens OPNsense's own update page. This way has no backup by CalmWall and no **Undo update**.
- **Skip this version**: hides the notice for this version. A security update still reminds you after 3 and 7 days.
- **Save**: saves the night settings (see "At night").

Three buttons really change something:

**Update CalmWall**

1. Press **Update CalmWall**.
2. The window "Update CalmWall to …?" says what happens. Press **Update CalmWall**.
3. The router makes a backup of all settings and keeps a copy of the installed CalmWall. Then it installs the new one.
4. This takes about a minute. The page reloads by itself. Your networks keep working.

CalmWall installs its updates only from its own signed repository.  
If the list of updates cannot be verified with the CalmWall key, nothing is installed and Health says so.

**Update through CalmWall** (the safe way to update OPNsense)

It is offered when the router can keep a copy of the whole system (a ZFS boot environment). For a major version, only when it is tested with CalmWall.

1. Press **Update through CalmWall**.
2. The window "Update to OPNsense … through CalmWall?" says what happens. Press **Update OPNsense**.
3. The router makes a backup and a boot environment. Without both, nothing is installed.
4. OPNsense's own update runs. The page shows **Download**, **Install**, **Restart** and **Check**. "Do not turn off the router." shows during Download, Install and Restart.
   On **Check** the update is installed: "Update installed. The router has restarted and works." CalmWall then checks that every setting came back as before. This takes a few minutes; you can use the internet and close the page.
5. If the router restarts, the page comes back by itself in 2–5 minutes. Sign in again.

**Undo update**

It brings back the version from before the last update that CalmWall installed.

- A CalmWall update:
  1. The window "Undo the CalmWall update?" opens. Press **Undo update**.
  2. The earlier CalmWall is installed again and the backup from before the update is restored.
  3. Changes you made after the update are undone too. The router logins stay as they are now.
- An OPNsense update:
  1. The window "Undo the update to OPNsense …?" lists the CalmWall changes made since the update.
  2. Type the version number and press **Undo update**.
  3. Your settings of now are saved as a manual backup.
  4. The router restarts with the whole system from before the update (a few minutes without internet). The router login from before the update comes back too.

The button is gone when the update was already undone or OPNsense was updated again since.

## At night

Under **CalmWall fixes** you choose:

- **Ask me first** (chosen at the start): you see a notice and install with the button.
- **Install fixes automatically at night**: the router installs a fix (for example 0.4.0 → 0.4.1) by itself, at the **Time of the night check** (03:00 at the start). It does not do so while Health shows a problem.

New features and OPNsense updates always wait for you.  
Press **Save** after a change here.

## The check afterwards

After an update, CalmWall compares Health with Health from before the update.  
The page then says "Health found no new problem." or names what does not work since the update.  
In that case the Overview shows the same with **Undo update →**.

## Who may press what

**Update CalmWall**, **Update through CalmWall** and **Undo update** need a user who is in the OPNsense group **admins**.

In View only the page shows the same cards ([Just look](just-look.md)).

| In View only | Buttons |
|---|---|
| Work | **Update CalmWall**, **Check now**, **Update in OPNsense** |
| Not available | **Update through CalmWall**, **Skip this version**, **Undo update**, the night settings |

Nothing is installed at night in View only.

## What this changes on the router

- A CalmWall update: replaces the CalmWall app.
- An OPNsense update: OPNsense's own update, with packages from OPNsense's own servers.
- Before an update: a backup ("Before the update to …" on the [Backups](backups.md) page), a copy of the installed CalmWall and, for OPNsense, a boot environment.
- Events gets a line when an update is available, installed, failed or undone.
