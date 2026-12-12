# Overview

The first page of CalmWall. One look tells you whether the internet, the protection and the router are fine.  
Open it with **Overview** in the menu or by clicking the CalmWall name.

## What the page shows

**The line under the title.**  
How long the router has been running, the OPNsense and CalmWall versions, and either "nothing in your home is reachable from the internet" or how many rules let connections in.

**The status line.**  
A short summary of [Health](health.md): "All good", or how many things need a look and the first of them. **Check everything →** opens Health.

**Notices** (only when there is something to say):
- An update is available: "CalmWall … is available" or "OPNsense … is available".
- Something broke after an update, with **Undo update →**.
- "Your network has just changed. Devices need a few minutes; this is not a fault. …"

**Four cards:**

| Card | What it shows |
|---|---|
| **Internet** | Connected / Down / Working / Not measured / Website names do not work. Below: delay, loss, your IP, connections blocked today, DNS lookups. |
| **Protection** | Firewall, threat lists, Active Protection, and threats blocked today and in the last 7 days. |
| **DNS** | How names are looked up and whether the DNS filter is on. |
| **Router** | CPU, temperature (if there is a sensor), memory, disk, devices online. |

**Not measured** means OPNsense is not measuring the internet connection right now, so the card has no delay or loss to show; if OPNsense has an internet gateway, **Measure connection quality** on the Internet card turns it on.

**Internet right now**: download and upload speed over the last minute.

**Internet traffic**: the last 24 hours or this month, with a chart.

**Traffic per network, today**: one bar per network.

**Your networks**: a table with VLAN, access, protection and devices online. LAN is always the first row.

**Recent events**: the last five lines from [Events](events.md), and the last change with an **Undo** button.

While the page is open, the status line and the Internet, Protection and DNS cards refresh every 45 seconds. If the router does not answer, they say "Could not be checked since …". A number that could not be read shows as "—".

In View only you see the status, the Internet and Router cards, traffic and events. Buttons are off ([Just look](just-look.md)).

## Buttons

- **+ New network**: the form for a new network ([Networks](networks.md)).
- **Advanced features** (Simple mode only): switches to Advanced after a warning ([menu](menu.md)).
- **View** on an update notice opens [Updates](updates.md). **Remind me later** and **Skip this version** hide the notice.
- **Protection →**, **DNS →**, **Manage networks →**, **All events →**, **Backups →** open those pages. A network's name opens that network.
- **… devices online** and the numbers in the Online column open the device list (name, address, network). "Online" means active in the last 20 minutes.

Three buttons really change something:

**Measure connection quality** (on the Internet card, while quality is not measured)

1. Click it. A window explains: OPNsense will ping 1.1.1.1 every 5 seconds (about 90 MB a month).
2. Press **Measure**.
3. The window "Checking the change" opens. If your browser does not reach the router within 2 minutes, the change goes back by itself.
4. Then: "The connection quality is measured from now on."

**Find a DNS that works** (only when website names do not work)

1. Click it: the button says "Testing… (up to a minute)".
2. The router first tests the current DNS. If it works, nothing is changed.
3. If not, it tries the other ways and keeps the first that works. Again the window "Checking the change".
4. If nothing works, it says so.

A DNS you chose yourself on the [DNS](dns.md) page is only tested, never replaced.

**Undo** next to "Last change: …"

1. Click it. A window shows what comes back.
2. Press **Undo**. The router goes back to the backup made before that change ([Backups](backups.md)). Again the check window.

## What this changes on the router

Just looking at the page changes nothing; it only reads.

- **Measure connection quality**: turns on gateway monitoring in OPNsense, pinging 1.1.1.1.
- **Find a DNS that works**: changes how Unbound looks up names.
- **Undo**: puts all router settings back as they were before the last change (also what was changed in OPNsense itself). Emergency stop and paused networks stay as they are.

A backup is made before the first two. If the backup fails, nothing is saved.
