# Events

The router's diary: "What happened on your router, newest first."  
The menu entry **Events** shows in Advanced mode and in View only. In Simple mode, open the page with **All events →** on the [Overview](overview.md).

## What the page shows

One list, the newest line on top. Each line has a message in plain words and its time. Error lines are red.

- The page shows the newest 200 events.
- The router keeps the newest 1000. When the list is full, the oldest lines go.
- If one device causes so many threat lines that they fill more than half of the list, the oldest of those threat lines go first. So they cannot push out the important lines.
- The list is read when you open the page. Reload the page to see newer lines.
- While there is nothing yet: "No events yet. Changes, protection and update events will show up here."

The last five events are also on the Overview, under **Recent events**.

## What gets a line

| Kind | Examples |
|---|---|
| Changes you apply | "Network "…" was created: VLAN …, addresses …." A network was changed or deleted. Other settings were applied. A change could not be applied. |
| Who made the change | Lines for a change end with "(by … on the CalmWall page)" or "(by … through an API key)". |
| Changes that were put back | "Undone automatically: …. It was not confirmed within 2 minutes." A change was undone after a restart. A backup could not be restored. |
| Repair | CalmWall put back rules or settings that were changed outside CalmWall. |
| Router login | "Router login changed: …." (a new password, two-step login on or off, the log-out time). |
| Emergency stop | "Emergency stop: the internet is blocked for all networks." And when the internet is back. |
| Protection | A threat was blocked. A device contacted a known threat address. A device was blocked for 15 minutes because it opened too many connections, or was unblocked. Active Protection stopped and was started again. |
| Updates | An update is available, was installed, could not be installed or was undone. Something does not work since an update. |
| Removing CalmWall | CalmWall is being removed. |

## Buttons

- **Technical details**: shows on lines that have more data, for example the single steps of a change. Click it to open or close the details.

There are no other buttons. The page has no search, no filter and no delete.

## What this changes on the router

Nothing. The page only reads.

CalmWall keeps the events in its own list on the router, apart from the OPNsense settings:

- Events are not part of backups. **Undo** or restoring a backup does not remove events and does not bring old ones back.
- Passwords, keys and codes are never written into an event.
