# Leaving CalmWall

You can remove CalmWall and keep your internet working: everything CalmWall set up is a normal
OPNsense setting.

## From the CalmWall page

Open **Remove CalmWall** at the bottom of the menu.

- **Remove CalmWall, keep my network** (recommended): only the CalmWall app goes. Your networks,
  firewall rules, DHCP, DNS and Active Protection stay as normal OPNsense settings and keep
  working. A backup is made first. Then OPNsense removes the app through its firmware.
- **Remove everything CalmWall made** (Advanced mode): the page lists every object CalmWall
  created (networks with their VLANs and DHCP ranges, firewall rules, address lists, DNS filter
  lists, Active Protection's CalmWall settings). Exactly that list is deleted, with a backup first
  and the usual 2-minute confirm. If something changed since the list was shown, nothing is
  deleted and the page shows the new list. The LAN, the router login, the DNS server choice and
  rules you added in OPNsense yourself always stay. Devices on the deleted networks lose their
  network.

CalmWall cannot be removed while a change is being applied, while a change waits for its
confirmation, or while an update runs. The page says what to wait for.

### Emergency stop and pause

An active Emergency stop or pause is **never lifted silently**: lifting it opens the internet
again. On the Remove page you can tick "Lift the Emergency stop and remove". Without it, the
stop stays as an OPNsense firewall rule. To lift it later, remove the rules named "emergency stop"
(or "internet paused") in OPNsense: Firewall › Rules.

### Active Protection

"Keep my network" leaves Active Protection running as OPNsense's Intrusion Detection, in the mode it has now (blocking or only warning), with CalmWall's rules and settings. CalmWall's watchdog goes away: if blocking stops traffic, nothing switches it back by itself. In Advanced mode you can switch it to warn only while removing.

## From the console (when the page does not open)

On the router's console choose option **8 (Shell)**, then:

    configctl firmware remove os-calmwall

This is the same removal as on OPNsense's firmware page. `pkg delete os-calmwall` works too. Both
give the setup wizard's short DHCP lease back and print what stays (for example an Emergency
stop). They never lift a stop or a pause.

An update of CalmWall never runs this cleanup.

## What stays on the router

- Your CalmWall settings, in the OPNsense configuration, and `/conf/calmwall/` with the backups
  and state files. Installing CalmWall again finds its networks and rules again.
- Every OPNsense setting CalmWall made (unless you removed everything).

To reinstall CalmWall, install it again the same way as the first time
([Installing CalmWall on an existing OPNsense](install-plugin.md)). It finds your settings
again.
