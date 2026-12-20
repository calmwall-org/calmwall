# Protection

**Protection** shows what keeps threats out of your home: Active Protection, the threat lists and scan protection.  
Simple mode shows one card with two switches. Advanced mode shows all cards.

In View only the page is not there ([Just look](just-look.md)).

## Simple mode

- **Block ads and trackers**: on or off, and **Light**, **Recommended** or **Strict**. It is applied on the click. Off still blocks dangerous and fake sites.
- **Active Protection**: on or off, and **Minimal**, **Balanced** or **Maximum** (levels 1, 3 and 5 of Advanced mode; the level that suits your router is marked "recommended for your router"; another level shows none of the three). A change opens the progress window described below.

## Active Protection (Advanced mode)

Active Protection notices attacks and infected devices and stops them.  
The first line shows its state, for example "Active Protection is working · checked … ago" or "Active Protection is off".

- The switch **Active Protection**: turns it on or off.
- **Level**: one of five. A level that does not fit the router's memory cannot be chosen.
- **What happens with a threat**: **Block threats** or **Only warn me**.
- **Where to check**: **Home networks (recommended)** or **Internet connection only**.

The setup wizard starts Active Protection with **Only warn me**. Turning on **Block threats** asks first: a window shows what blocking needs and warns about network cards, and **Turn on blocking** works only after you tick **I have read this**.

**Block threats on some network cards.** Blocking puts the network port through Active Protection. On
some network cards this can stop all traffic on that port. If the router no longer answers after you
turned on **Block threats**, use the router's console: choose option **8 (Shell)** and run
`configctl calmwall ids_off`. This turns Active Protection off. Then turn it on again with **Only warn
me**.

| Level | Name |
|---|---|
| Level 1 | Minimal |
| Level 2 | Basic |
| Level 3 | Balanced |
| Level 4 | Strong |
| Level 5 | Maximum |

The list marks the level recommended for your router.

**Applying a change**

1. Change the switch, the level or a choice. The panel **What will be done in OPNsense** lists the steps.
2. A bar says "1 change not applied yet", with **Cancel** and **Apply**. **Apply** can be pressed once the router has checked the change.
3. Press **Apply**. The window **Applying Active Protection** shows three steps:
   - "Saving the changes"
   - "Restarting Active Protection — usually up to 3 minutes. The first start downloads the protection rules; this can take up to 12 minutes."
   - "Checking that it works"
4. The window says "Your internet keeps working." and "You can close this page: it continues on the router."
5. At the end it shows the result, for example "All changes are applied. Active Protection is working." Press **OK**.

There is no "Checking the change" window. A backup is made first; you can undo the change on the Backups page.

**If it does not work**

The router puts the previous settings back by itself.  
The window shows "Putting the previous settings back" and then "Sorry, your changes were not applied. The previous settings are back. Try again later.", with the reason.  
If you closed the page, the result is shown when you open CalmWall again.

**Turning it off**

One click, done at once: "Active Protection is off. Your networks keep working."  
The level and the other choices are kept.

**If Active Protection stops**

CalmWall checks every minute that Active Protection works, and restarts it when it has stopped.  
If it keeps stopping while it blocks, CalmWall switches it to warnings only: "Switched to warnings only to keep your internet working", with the button **Try blocking again**.

## The other cards (Advanced mode)

| Card | What it shows |
|---|---|
| **Checked networks** | Every network, with "Checked" or why it is not checked. |
| **Recent threats** | The threat, when, which device, and "blocked" or "warning only". |
| **Router load** | CPU and memory now and over the last 24 hours. |
| **Threat lists** | Lists of known dangerous addresses. Each has a switch and says what it blocks, how many addresses it has and when it was last checked. |
| **Scan protection** | **On** or **Off** for every network. It blocks a device for 15 minutes when it sweeps addresses or ports. You set it on each network page. |

The threat lists: Spamhaus DROP, abuse.ch Feodo Tracker, HaGeZi Threat Intelligence, ET Open compromised hosts, HaGeZi DoH servers.

Two things on these cards really change something:

**This blocked something I need** (on a blocked row in **Recent threats**)

1. Press it. A window asks "Let this through?".
2. Press **Let it through**. That threat only warns from now on, for every device in every network.
3. It is then listed under **Let through by you**, with **Undo**.

**Let it through** and **Undo** both use the progress window.

**A threat list switch**

It is applied at once. A message such as "Spamhaus DROP is off now." appears with **Undo**.

## The nightly rule update

While Active Protection is on, the router downloads the newest protection rules every night, at its own fixed time between 3 and 6 in the morning. You do not have to do anything.

- Health shows "Protection rules last updated …", or "Protection rules will update tonight at …" before the first update.
- If an update does not work, Events gets a line, and the router tries again the next night.

## What this changes on the router

- OPNsense's Intrusion Detection (Suricata): on or off, blocking or warning, the checked ports and the rule sets of the level.
- One or two policies named "[CalmWall] threat protection…", and one entry per threat you let through.
- The scheduled job "[CalmWall] Protection rules update".
- Blocking also turns off VLAN hardware filtering on the network ports.
- Threat lists: one address list "[CalmWall] threat list: …" per list, and a firewall rule that stops your devices from connecting to those addresses.
- A backup before every change you make on this page.

As long as Active Protection was never turned on, CalmWall does not touch OPNsense's Intrusion Detection settings.
