# Emergency stop and Pause

Two switches cut the internet and leave everything else working.  
Both stay on until you lift them. There is no timer.

| Switch | What it blocks | Where |
|---|---|---|
| **Emergency stop** | The internet for all networks at once. | In the menu, on every page. |
| **Pause internet** | The internet for one network. | On the network's page, in the card **Status**. |

## Emergency stop

Below the button: "Blocks the internet for all networks at once".  
"Use it if you think something is wrong — a virus, a strange device, unusual traffic."

1. Press **Emergency stop**.
2. A window asks "Block the internet for all networks?". Press **Stop internet**.

Devices in all networks lose the internet right away. Their open connections to the internet are ended.

These keep working:

- the router, its admin page, DHCP and DNS;
- your networks among themselves: devices still reach the networks they may reach today.

No backup is made and no "Checking the change" window opens.  
Changes on the open page that you have not applied yet are dropped without a question.

While the stop is on:

- A red line on every page: "Internet is blocked for all networks since …", with **Restore**.
- The menu button reads **Restore internet**.
- Health shows "The internet is blocked for all networks (emergency stop)", with **Restore internet**.

To lift it, press **Restore** or **Restore internet**. One click: "The internet is back for all networks."  
A paused network stays paused.

## Pause internet

Pause is for the networks CalmWall made. The LAN has no Pause; use the Emergency stop for it.

1. Open **Networks** and the network.
2. In the card **Status**, turn on **Pause internet**.
3. A window asks "Pause the internet for "…"?". Press **Pause internet**.

Devices in this network lose the internet until you resume it. The router and the local networks keep working.

While a network is paused:

- Its page shows a red line: "Internet is paused for this network since …", with **Resume**.
- The network is marked "Internet paused" on the Networks page.
- Health shows "Internet is paused for "…"", with **Resume**.

To lift it, press **Resume**, or turn the switch **Pause internet** off: "Internet is back for "…"."

Active Protection has no pause. It can only be turned on or off ([Protection](protection.md)).

## When another change is running

Emergency stop, Pause, Restore and Resume do not fail because the router is busy. They wait their turn.

If the router is busy with another change, for example while Active Protection restarts:

- A window **Applying the change** says "This is done when the change being applied now has finished. That can take up to 10 minutes." and "You can close this page: it continues on the router."
- Until then the pages show "Emergency stop, Pause or Resume: done as soon as the change that is running now ends."

## When something did not work

- CalmWall checks that every network really is blocked. If one is not, you see "Emergency stop is on, but the internet could not be blocked for: … Look at Health." Health then shows "The internet is not blocked in: …" and what to do.
- "Rules applied; some open connections could not be ended. They end when the devices reconnect.": press **End open connections again** to try once more.
- "Whether the Emergency stop is on could not be read.": press **Retry**.

## Removing CalmWall

An Emergency stop or a pause is never lifted silently when CalmWall is removed.  
The Remove page offers "Lift the Emergency stop and remove". Without it the rules stay in OPNsense.  
More: [Leaving CalmWall](leaving-calmwall.md).

## View only

In View only the **Emergency stop** button is shown but cannot be pressed: "View only: CalmWall changes nothing".  
There is no Pause. More: [Just look](just-look.md).

## What this changes on the router

Firewall rules in OPNsense. They exist only while the stop or the pause is on.

- Emergency stop: one rule per network and one for the LAN, named "[CalmWall] <network>: emergency stop (no internet)". It blocks everything that does not go to home (private) addresses.
- On the LAN one more rule: "[CalmWall] LAN: emergency stop: router stays reachable".
- Pause: one rule "[CalmWall] <network>: internet paused".

Restoring a backup does not change the Emergency stop or a pause.
