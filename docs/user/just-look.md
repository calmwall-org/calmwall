# Just look (View only)

**View only: CalmWall only shows what this router has. It changes nothing.**

CalmWall manages a router it set up itself. If you install CalmWall on an OPNsense that you
already set up yourself, CalmWall only looks at it.

## When you see it

The first time you open CalmWall, it checks what the router already has. A fresh OPNsense has the
LAN, the internet port, OPNsense's own LAN rules and DHCP on the LAN. If CalmWall finds more, it
lists what it found, for example:

- other networks besides the LAN (VLANs or more ports);
- firewall rules you made yourself on the inside networks, or floating rules;
- port forwards;
- more DHCP ranges, or DHCP handed out by ISC DHCP or Kea instead of Dnsmasq;
- VPNs (WireGuard, OpenVPN, IPsec, Tailscale);
- your own aliases.

Rules on the internet side (WAN) do not count: they are about reaching the router from outside,
and CalmWall never changes them.

On such a router the setup offers only **Just look**.

## What you see

- **Overview:** the internet connection, the router (CPU, memory, disk), live traffic, traffic per
  network today and recent events.
- **Networks:** every network of the router as OPNsense has it: address, router address, VLAN tag
  or port, and the addresses it hands out.
- **Firewall:** OPNsense's own rule table, in OPNsense's order. Floating rules come first, then the
  rules of each interface, then the port forwards.
- **Health:** the checks about the router itself: internet, website names (DNS), the admin
  password, rules made by hand, what is open to the internet, updates and disk space. If
  intrusion detection is on in OPNsense but Suricata is not running, Health says so.
  If the LAN uses IPv6, Health says so: CalmWall filters nothing in View only, and its DNS filter
  covers IPv4 only once it manages the router.
- **Events, Updates, Remove CalmWall, About.**

The line "View only: CalmWall only shows what this router has. It changes nothing." is at the top
of every page. The menu says **Mode: View only**.

## What CalmWall never does in View only

- It changes no setting of OPNsense: no network, VLAN, DHCP, DNS, firewall rule, port forward,
  alias, intrusion detection or login setting.
- It switches nothing on or off. Buttons that would change the router, the Emergency stop
  included, are shown but disabled, with the line "View only: CalmWall changes nothing". On
  Health, the button that turns IPv6 off is not shown, and the password and backup lines have no
  button: they name the place in OPNsense.
- It does not restart Suricata or shorten its log.
- It does not install OPNsense updates. The Updates page shows them; you install them in OPNsense.
- It does not install its own updates at night. You can still update CalmWall yourself from the
  Updates page.

CalmWall writes only its own settings and its own files (events, statistics, update checks).

View only stays on. CalmWall cannot be switched to managing this router.

## Removing CalmWall

Open **Remove CalmWall** and choose **Remove CalmWall, keep my network**. A backup is made first,
then OPNsense removes the app. Your router stays exactly as it is. See
[Leaving CalmWall](leaving-calmwall.md).
