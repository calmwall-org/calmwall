# Health

**Health** in the menu shows everything CalmWall checks on the router. Problems come first.  
Every line says in plain words what was found and what to do. Details for each line: [Health lines](health-lines.md).

## What the page shows

At the top, a coloured bar with the result:

| Bar | Text | Meaning |
|---|---|---|
| green | All good | no red or amber lines |
| amber | 1 thing to look at / 3 things to look at | the number of amber lines |
| red | 1 problem needs your attention / 2 problems… | the number of red lines |
| red | Internet is blocked for all networks | Emergency stop is on |
| amber | 1 network is paused / 2 networks are paused | only networks are paused |

Below, the list. Each line has a sign, a title, a short explanation and sometimes a button.

| Sign | Colour | Meaning |
|---|---|---|
| ✕ | red | A problem: something does not work or is not safe. Fix it. |
| ! | amber | Look at this: it works, but may not be what you want. |
| ✓ | green | Fine. |
| i | grey | Information only. Not counted in the bar. |

Red comes first, then amber, green and grey. Grey lines show only their title: click to open.  
If a line is about several rules, it has a **Show the list (…)** button.

The Overview shows the same bar, with **Check everything →** to open Health.

## When it is checked

- Every time you open the page and after every button on it. The router is asked again (this can take a few seconds). To check again, reload the page.
- While the Overview is open, its bar refreshes every 45 seconds.
- At night, after the update check, and after a CalmWall update, CalmWall runs Health by itself to catch new problems.

Some data is collected in the background (for example, Active Protection is checked every minute). The "How often" column in [Health lines](health-lines.md) says when.

## Buttons

Only the button that fits is shown.

- **Repair**: for CalmWall rules and settings that were changed in OPNsense. The window **Repair what CalmWall set?** shows what will be put back, a network changed in OPNsense included. **Repair** does it, **Cancel** leaves it. Then: "Repaired: CalmWall's own rules and settings are back."
- **Unblock**: at once lifts the block of a device caught by scan protection. Without it, the block ends by itself after 15 minutes.
- **Restore internet** ends the Emergency stop. **Resume** ends the pause of one network.
- **Find a DNS that works**: "Testing… (up to a minute)". The router tests the current DNS. If it works, nothing changes. If not, it tries the other ways and keeps the first that works. A DNS you chose yourself is only tested, never replaced.
- **Use encrypted DNS** / **Try encrypted again**: tries encrypted DNS and switches to it if it works.
- **Turn IPv6 off on "LAN"**: a window warns that devices will use IPv4 only. **Turn IPv6 off** does it.
- **Turn on**: opens the page where you can turn the feature on. **I understand, keep it off** keeps your choice: the line turns grey and is no longer counted.
- **Open the network**, **Open Firewall**, **Open DNS**, **Open Protection**, **Open Updates**, **Open Backups**, **Open Router login**, **Try blocking again**: open that CalmWall page. Nothing changes until you change it yourself.
- **Open Monit in OPNsense**: asks first, then opens the full OPNsense in a new tab.

In View only there are fewer lines, and buttons that would change something are grey with "View only: CalmWall changes nothing" ([Just look](just-look.md)).

## What this changes on the router

Just opening Health changes nothing. For the DNS test, the router only looks up a few names.

- **Repair**: a backup first. Then the firewall rules, address lists, device reservations, CalmWall settings and changed networks are put back. Your own rules are not touched. Like any change, Repair waits for your confirmation: if the router does not hear from you in time (for example because a network's address changed under you), it goes back by itself.
- **Unblock**: removes the device from the list of blocked scanners and writes an event.
- **Restore internet** / **Resume**: remove CalmWall's blocking rule.
- **Find a DNS that works**, **Use encrypted DNS**, **Try encrypted again**: if another DNS is chosen, a backup first, then Unbound's settings change.
- **Turn IPv6 off**: a backup, then IPv6 is turned off on the LAN interface.
- **I understand, keep it off**: saves one CalmWall setting. Nothing else.

Repair, the DNS buttons and turning IPv6 off are applied as normal changes: you can undo them on the Backups page.
