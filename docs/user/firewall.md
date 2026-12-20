# Firewall

**Firewall** shows who can reach what between your networks. With exceptions you allow more.  
The menu entry shows in Advanced mode.

In View only it opens a list of the OPNsense rules that you can only read ([Just look](just-look.md)).

## Access map

Each row is where a connection starts. Each column is where it goes: **Internet**, **Router**, the LAN and each of your networks.

| In the box | Meaning |
|---|---|
| **Allowed** / **Blocked** | The connection is allowed or blocked. |
| **Partly** | Only a part is allowed, for example "Web only". |
| **Inside** | The same network. Devices inside one network talk directly; the router cannot block that. |
| **Paused** | The internet is paused for this network, or the Emergency stop is on. |
| ⚠ "Less safe than Guests" | This network is more open than its type. |
| ⚠ "Changed in OPNsense, so this may not be what happens. Repair on the Health page." | A CalmWall rule was changed outside CalmWall. |

The colours are explained under the map.

- **Show the OPNsense rules (expert)**: lists the names of the router's rules inside each box.
- On a phone the map is a list per network: "Can reach: …" and "Can be reached from: …". Use **+ Add exception** there.

## Click a box

A box between two different networks opens a window with these choices:

- **Allow everything from … to …**: adds an exception for everything.
- **Allow one service…**: opens **Add an exception** with both networks filled in.
- **Back to the default (remove 1 exception)**: shown when this box has exceptions. It removes them.

Choose one and press **Continue**.

The **Internet** and **Router** columns and the **Inside** boxes cannot be clicked. Change those on the network's page ([Networks](networks.md)).

## Exceptions

An exception lets one network, or one device, reach another network that is blocked by default.  
An exception never opens the router itself, and none is needed inside one network.

**Add an exception**

1. Press **+ Add exception**.
2. **From** and **To**: choose the network, then **The whole network** or **One device…** and the device. A device you pick keeps its address.
3. **What**: choose from the table below.
4. Press **Apply**.

| What | Ports |
|---|---|
| Web | 80, 443 |
| Printing | 631, 9100 |
| Video from cameras | RTSP 554 |
| File sharing | SMB 445 |
| Home Assistant | 8123 |
| SSH | 22 |
| Everything | everything |
| Custom | your **Protocol** and **Port or range** |

**Remove an exception**

1. Press **Remove** next to it. The window "Remove this exception?" opens.
2. For an exception with a device, **Keep the address reservation of the device** is ticked. Untick it to free the address.
3. Press **Remove**.

**What happens then**

Adding and removing do not wait in the bar at the bottom. They are applied when you press the button, like a network change:

1. The window **Applying the change** opens while the router checks and makes the change.
2. The window **Checking the change** opens. Your browser must reach the router again; then the change is kept.
3. If the browser cannot reach the router for 2 minutes, the router undoes the change by itself.

Afterwards you see "The exception was added.", "The exception was removed." or "Back to the default.".

## Force router DNS

This part shows in how many networks **Force router DNS** is on, for example "Used in 1 network.".  
The switch itself is on each network's page, under **Security**.  
In those networks devices can only use this router for DNS, and known encrypted DNS servers are blocked.

Under **Advanced** there is one switch: **Strict: also block DNS-over-HTTPS servers on shared CDN addresses**.  
It stops a few more ways around the DNS filter, but some normal websites may not open.

1. Change the switch. It waits in the bar at the bottom: "1 change not applied yet".
2. **What will be done in OPNsense** shows the step.
3. Press **Apply**. You see "Force router DNS applied.".

The window **Checking the change** does not open for it.

## Access from the internet

"All incoming ports are closed. No port forwards." is the normal state.  
Otherwise the page lists the rules and port forwards that let connections in from the internet. CalmWall does not change them; remove one in full OPNsense.

At the bottom, the line **Made outside CalmWall** counts the firewall rules and aliases that were added in OPNsense itself. CalmWall doesn't change or manage them, and the map may not show them. Open the line to see their names.

## The firewall rules need an update

After an update of CalmWall the page may show "The firewall rules need an update. CalmWall has newer firewall rules for your networks. Apply puts them in place.", with the bar at the bottom. Health shows "CalmWall firewall rules need an update".  
Press **Apply** to put the newer rules in place. Until then the networks keep the rules they had.

From 0.5.2 to 0.5.3 the Apply says: "CalmWall moves its firewall rules to aliases. Who can reach whom stays the same."  
A network that had its own DNS servers (earlier versions offered them) changes to this router's DNS with this Apply. The step says so, for example "Kids: devices will use the router's DNS instead of 10.57.10.5. Devices in Kids get the new DNS when they reconnect: turn Wi-Fi off and on." Health names those networks before the Apply.

## What this changes on the router

- An exception on all ports to a network or a device: an entry in the alias "exceptions on all ports" of the network the connection starts from. That alias has one allow rule.
- Any other exception (one service, or from one device): one allow rule in the OPNsense firewall, on the network the connection starts from.
- All marked "[CalmWall]". Exceptions are for IPv4.
- Each device you picked: a fixed address (DHCP reservation) for that device.
- **Strict**: CalmWall's own list of encrypted DNS addresses and the rules that use it.
- Removing an exception removes its rule or its alias entry, and ends the connections it allowed.
- With very many open connections, ending them can make the Apply take longer.
- Rules and port forwards without the "[CalmWall]" mark are never changed.

A backup is made before an exception is added or removed. You can undo it on the [Backups](backups.md) page.
