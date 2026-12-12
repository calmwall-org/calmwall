# Health lines

Every line the [Health](health.md) page can show. "…" stands for a name or a number.  
The page sorts by colour (red first). This page sorts by topic.

| Colour | Meaning |
|---|---|
| Red | A problem. Fix it. |
| Amber | Look at this. |
| Green | Fine. |
| Grey | Information only. Never counted. |

- "Each run" in the column "How often": the line is worked out fresh each time Health runs (when you open Health or the Overview). Other rows name how often the router collects the fact behind the line.
- A line appears only when it applies. For example, a network line needs a CalmWall network.
- View only shows only the lines about: the internet connection, DNS (not the two encryption lines), rules added by hand, what is open to the internet, IPv6, the admin password, the updates, room for backups, the disk and background tasks. It has one line of its own (marked below).

## Internet connection

| Line | What it checks | How often | Colours | What to do |
|---|---|---|---|---|
| **The internet connection works** | The router reaches the internet. | Each run | Green | Nothing. |
| **No internet connection** | The connection does not answer, or there is no internet gateway. | Each run | Red | Check the cable and your provider's modem. Your home networks keep working. |
| **Website names do not work** | The connection is not measured, and names cannot be looked up. | Each run | Grey | Follow the red DNS line. |
| **The internet connection is not measured** | Gateway monitoring is off in OPNsense, and no traffic passed in the last 3 minutes. | Each run | Grey | Nothing. |

## DNS

Only one of these four shows at a time: "DNS reaches the internet", "Website names do not work (…)", "Devices cannot look up website names" and "DNSSEC does not check the answers".

| Line | What it checks | How often | Colours | What to do |
|---|---|---|---|---|
| **DNS answers** | Unbound DNS runs and answers. | Each run | Green | Nothing. |
| **DNS does not answer** | Unbound DNS is stopped or gives no answer. Devices cannot look up names. | Each run | Red | Restart Unbound DNS in OPNsense: Services, Unbound DNS. |
| **DNS could not be checked** | The router did not answer the check. | Each run | Amber | Open Health again in a minute. |
| **DNS reaches the internet (…)** | Names from the internet can be looked up. The brackets name your DNS choice. | Each run | Green | Nothing. |
| **Website names do not work (…)** | Names cannot be looked up with your DNS choice. | Each run | Red | Press **Find a DNS that works**. |
| **Devices cannot look up website names (the router itself can)** | DNS does not answer on the home network's address. | Each run | Red | Restart Unbound DNS in OPNsense: Services, Unbound DNS. |
| **DNSSEC does not check the answers** | DNSSEC is on, but answers are not marked as checked. | Each run | Amber | Wait a few minutes after a restart. Check the router's clock. |
| **DNS without encryption (your choice)** | You chose DNS without encryption. Your provider can see the names. | Each run | Grey | Nothing, or press **Use encrypted DNS**. |
| **Your network blocks encrypted DNS** | CalmWall had to switch to DNS without encryption. | Each run | Amber | Press **Try encrypted again**. |

## Addresses for devices (DHCP)

| Line | What it checks | How often | Colours | What to do |
|---|---|---|---|---|
| **DHCP gives out addresses in "…"** | The address service runs and has a range. The line shows the range. | Each run | Green | Nothing. |
| **DHCP is not running for "…"** | The address service is stopped. New devices get no address. | Each run | Red | Start Dnsmasq in OPNsense: Services, Dnsmasq DNS & DHCP. |
| **DHCP range of "…" is missing** | The range was removed in OPNsense. | Each run | Red | Press **Repair**. |
| **DHCP in "…" could not be checked** | The router did not answer the check. | Each run | Grey | Open Health again later. |
| **CalmWall does not manage DHCP in "LAN"** | The LAN has no range that CalmWall can check. | Each run | Grey | Nothing. |

## Emergency stop and pause

| Line | What it checks | How often | Colours | What to do |
|---|---|---|---|---|
| **The internet is blocked for all networks (emergency stop)** | The Emergency stop is on. | Each run | Red | Press **Restore internet** when you are ready. |
| **The internet is not blocked in: …** | A stop or pause is on, but its blocking rule is missing in the named networks. | Each run | Red | Press **Repair**. If it is still missing, restore the internet and stop again. |
| **Internet is paused for "…"** | You paused this network. | Each run | Amber | Press **Resume** when you are ready. |

## Networks and firewall rules

| Line | What it checks | How often | Colours | What to do |
|---|---|---|---|---|
| **Network "…" needs attention** | The last change of this network failed. The line shows the error. | Each run | Red | Press **Open the network**. |
| **Network "…" was changed in OPNsense** | Its VLAN, interface or DHCP is not what CalmWall set. The line names each field and the value Repair sets back. If its interface was replaced in OPNsense, one Repair gives it an interface of its own and moves its rules there. | Each run | Amber | Press **Repair**. |
| **Firewall rules are ready for … network** / **Firewall rules are ready for … networks** | A CalmWall update brought rules that are not applied yet. | Each run | Amber | Press **Open Firewall** and apply there. |
| **CalmWall firewall rules need an update** | A newer CalmWall builds its rules in another way. | Each run | Amber | Press **Open Firewall** and apply there. |
| **… CalmWall firewall rule was changed outside CalmWall** / **… CalmWall firewall rules were changed outside CalmWall** | A CalmWall rule was changed or deleted in OPNsense. The line names up to three. | Each run | Amber | Press **Repair**. |
| **… CalmWall setting was changed outside CalmWall** / **… CalmWall settings were changed outside CalmWall** | A setting CalmWall made in OPNsense was changed there. | Each run | Amber | Press **Repair**. |
| **… CalmWall rules and settings were changed outside CalmWall** | Both of the above. | Each run | Amber | Press **Repair**. |
| **… device address reservation was changed outside CalmWall** / **… device address reservations were changed outside CalmWall** | The fixed address of a device in an exception was changed in OPNsense. | Each run | Amber | Press **Repair**. |
| **… rule added by hand lets traffic through inside your networks** / **… rules added by hand let traffic through inside your networks** | Your own allow rules may let through what CalmWall blocks. | Each run | Amber | Check them in full OPNsense: Firewall › Rules. |
| **CalmWall firewall rules are in place** | Nothing was changed outside CalmWall. | Each run | Green | Nothing. |
| **… firewall rule was added by hand in OPNsense** / **… firewall rules were added by hand in OPNsense** | Rules you made yourself. CalmWall does not change them. | Each run | Grey | Nothing. |
| **… object looks like CalmWall's but was not made by it** / **… objects look like CalmWall's but were not made by it** | Something carries CalmWall's mark but is not CalmWall's. CalmWall leaves it alone. | Each run | Grey | If it is your copy, give it your own description. |
| **Nothing is open to the internet** | No rule or port forward lets connections in from the internet. | Each run | Green | Nothing. |
| **… rule lets connections in from the internet** / **… rules let connections in from the internet** | Your own rules or port forwards let connections in. | Each run | Amber | Check that each is still needed. Remove one in full OPNsense. |

## Safety of each network

| Line | What it checks | How often | Colours | What to do |
|---|---|---|---|---|
| **"…" is …; its type is …** | The network is more open than its type, for example Isolated instead of Offline. | Each run | Amber | Not meant? Press **Open the network** and change it back. |
| **"…": … is off** | A protection of the type is off, for example "Scan protection" or "Force router DNS". | Each run | Amber | Not meant? Press **Open the network** and turn it on. |
| **All networks use the safe settings of their type** | No network is more open than its type. | Each run | Green | Nothing. |
| **Devices in "LAN" use IPv6; the DNS filter does not cover it** | The LAN uses IPv6. CalmWall filters IPv4 only. | Each run | Amber | Press **Turn IPv6 off on "LAN"**. |
| **Device … is blocked (scan protection)** | The device opened too many connections. Blocked for 15 minutes. | Each run | Amber | Wait, or press **Unblock**. |

## DNS filter

The lines about the filter lists show only while a DNS filter is on somewhere.  
The router fetches the lists again once a night.

| Line | What it checks | How often | Colours | What to do |
|---|---|---|---|---|
| **"…": the DNS filter is off** | This network has its own DNS settings, and the filter is off. | Each run | Amber | Not meant? Press **Open the network**. |
| **The router-wide DNS filter is off** | The filter is off for all networks with the router-wide settings. The line names them. | Each run | Amber | Not meant? Press **Open DNS**. |
| **LAN: the DNS filter is off** | The LAN has its own DNS settings, and the filter is off. | Each run | Amber | Not meant? Press **Open DNS**. |
| **The DNS filter lists are up to date** | The lists are loaded. The line shows the number of blocked names. | Each run | Green | Nothing. |
| **The DNS filter is loading (up to a minute)** | New lists are there, but not in use yet. | Each run | Grey | Wait. |
| **The DNS filter lists are loading** | The router is downloading the lists. Few sites are filtered until then. | Each run | Grey | Wait. |
| **The DNS filter lists were not downloaded** | A filter is set, but there are no lists. | Each run | Red | Check the internet connection, then apply again. |
| **Unbound DNS could not read the DNS filter lists** | Unbound DNS cannot use the list file. | Each run | Red | Apply again. If it stays: OPNsense, Services, Unbound DNS, Blocklists, apply there. |
| **The new DNS filter lists are not in use** | New lists were not loaded within 10 minutes. The older lists still filter. | Each run | Amber | Restart Unbound DNS in OPNsense: Services, Unbound DNS. |
| **The DNS filter lists are not up to date** | Fewer than 1,000 names are in the filter: the download failed. | Each run | Amber | Check the internet connection. The router tries again by itself. |
| **The DNS filter lists are … days old** | The lists are more than 2 days old. | Each run | Amber | Check the internet connection. The router tries again by itself. |

## Threat lists

Except for "Threat lists are off", these lines show only once the lists are in place on the router.  
The router fetches the lists every 6 hours (Spamhaus DROP once a day).

| Line | What it checks | How often | Colours | What to do |
|---|---|---|---|---|
| **Threat lists are up to date** | All lists in use are loaded and fresh. The line names them. | Each run | Green | Nothing. |
| **Threat lists are off** | You turned all threat lists off. | Each run | Grey | Nothing, or press **Open Protection** to turn them on. |
| **Threat list "…" is loading** | The router is downloading this list. | Each run | Grey | Wait. |
| **Threat list "…" is not up to date** | Not loaded yet, not downloaded, the last update failed, or not checked for 2 days. | Each run | Amber | Check that the router reaches the internet. |

## Active Protection

| Line | What it checks | How often | Colours | What to do |
|---|---|---|---|---|
| **Active Protection is working · checked … ago** | Active Protection runs. The line shows its level and mode. | Every minute | Green | Nothing. |
| **Starting… usually up to 3 minutes** | Active Protection is starting. | Every minute | Grey | Wait. |
| **Active Protection is off** | It is off, and you did not say you want that. | Each run | Amber | Press **Turn on** or **I understand, keep it off**. |
| **Active Protection: off by your choice** | You chose to keep it off. | Each run | Grey | Nothing. |
| **Active Protection stopped and was switched to warnings only to keep your internet working** | It kept stopping (twice in 10 minutes, or three times in an hour). Threats are noticed, not blocked. | Every minute | Red | Press **Try blocking again**; it opens the Protection page. |
| **Can't check Active Protection right now** | The check gave no result for 3 minutes. | Every minute | Amber | Wait. If it stays, restart the router. |
| **Not working — CalmWall is restarting it** | Active Protection stopped. CalmWall starts it again. | Every minute | Red | Wait. If it stays, press **Open Protection**. |
| **Not working — it keeps stopping, and CalmWall stopped restarting it.** | Restarting did not help. | Every minute | Red | Press **Open Protection**, then turn Active Protection off and on again. If it stops again, choose a lower level. |
| **Protection rules will update tonight at …** / **Protection rules will update tonight** | The nightly rule update has not run yet. | Once a night | Grey | Nothing. |
| **Protection rules last updated …** | When the protection rules were last updated. | Once a night | Green: in the last 3 days. Grey: the same, by your own scheduled job. Amber: not for 3 days or more. | Amber: check the internet connection; the line says what went wrong. |
| **Protection rules not updated yet** | No rule update has worked yet. | Once a night | Amber: no update for 3 days or more, or the update failed. Grey: your own scheduled job has not run yet. | Amber: check the internet connection; the line says what went wrong. |
| **Your own Monit check restarts Suricata** | A Monit check of yours starts Active Protection again after CalmWall turns it off. | Each run | Amber | Press **Open Monit in OPNsense** and turn that check off. |
| **Active Protection writes a lot to its log (… MB in the last hour)** | The log grew by more than 100 MB in an hour. CalmWall shortens it at 256 MB. | Every minute | Amber | Turn Active Protection off and on again. |
| **The Active Protection log was shortened today (it had … MB)** | CalmWall shortened the log in the last 24 hours to keep the disk free. | Every minute | Amber | Every day? Turn Active Protection off and on again. |
| **Intrusion detection is on in OPNsense, but Suricata is not running** | View only: OPNsense's intrusion detection is on but stopped. CalmWall does not restart it. | Each run | Amber | Look at Services: Intrusion Detection in OPNsense. |

## Router login

The lines about the router page, two-step login and logging out do not show in View only.

| Line | What it checks | How often | Colours | What to do |
|---|---|---|---|---|
| **The admin password was changed** | The admin password is not OPNsense's default. | Each run | Green | Nothing. |
| **The admin password is still the default one** | Anyone who knows the default password can change your router. | Each run | Red | Press **Open Router login** and choose a new password. |
| **Whether the admin password was changed could not be read** | The password could not be checked. | Each run | Grey | Press **Open Router login** and look there. |
| **The router page opens only from trusted networks** | Only the LAN and Trusted networks can open the router page. | Each run | Green | Nothing. |
| **The router page also opens from: …** | Devices in the named networks can try to log in to your router. | Each run | Amber | Press **Open Router login**. |
| **Two-step login is on** | The router page asks for a code from your phone and your password. | Each run | Green | Nothing. |
| **Two-step login can be bypassed** | The router page also accepts the password alone. | Each run | Amber | Press **Open Router login** and turn two-step login on again. |
| **Two-step login is off** | Only the password protects the router. | Each run | Amber | Press **Turn on** or **I understand, keep it off**. |
| **Two-step login: off by your choice** | You chose to keep it off. | Each run | Grey | Nothing. |
| **Logged out after … minutes without activity** | An unused page is logged out after 60 minutes or less. | Each run | Green | Nothing. |
| **Logged out only after … minutes without activity** | The time is longer than the recommended 60 minutes. | Each run | Grey | Nothing, or press **Open Router login** to shorten it. |

## Updates

The router checks for updates once a night (at 3 unless you changed the hour) and when you press **Check now** on the Updates page.  
These lines use the result of the last check.

| Line | What it checks | How often | Colours | What to do |
|---|---|---|---|---|
| **Could not check for updates** | The last update check failed. The line says when a check last worked. | Once a night | Amber | Check the internet connection and DNS. Then **Open Updates** and **Check now**. |
| **CalmWall updates cannot be verified** | The update settings were changed, or the list of updates was not signed with the CalmWall key. CalmWall installs no update. | Once a night | Red | Press **Open Updates** and compare the fingerprint with the one on calmwall.org. |
| **CalmWall's update server could not be reached** | No list of CalmWall updates could be fetched for 7 days. | Once a night | Amber | Check the internet connection and DNS. Then **Open Updates** and **Check now**. |
| **An OPNsense security update is waiting** | An OPNsense security update is not installed. | Once a night | Amber | Press **Open Updates** and install it. |
| **An OPNsense security update has been waiting for 2 weeks** | The same, for 14 days or more. | Once a night | Amber | Press **Open Updates** and install it. |
| **This CalmWall is older than its settings (… > …). Update CalmWall or restore a backup.** | The settings were made by a newer CalmWall. Until this is fixed, CalmWall changes nothing. | Each run | Red | Press **Open Updates** and update CalmWall, or restore a backup. |
| **OPNsense needs an update before CalmWall can set up networks** | This OPNsense is too old for CalmWall to change networks. | Each run | Red | Press **Open Updates** and update OPNsense. |

## The router itself

| Line | What it checks | How often | Colours | What to do |
|---|---|---|---|---|
| **The router has no room for backups (… MB free)** | Less than 5 MB is free. CalmWall makes no changes without a backup. | Each run | Red | Press **Open Backups** and delete manual backups, or free space on the router. |
| **Little room left for backups (… MB free)** | Less than 20 MB is free. | Each run | Amber | Press **Open Backups** and delete manual backups you no longer need. |
| **The router's disk is almost full (… % free)** | Less than 15 % of the disk is free. | Each run | Amber | Delete manual backups, or shorten how long OPNsense keeps logs (System, Settings, Logging). |
| **CalmWall background tasks are stuck** | CalmWall work has waited for more than 20 minutes, or more than 15 CalmWall tasks run at once. Your networks keep working. | Each run | Red | Restart the router. If it comes back, report it. |
| **CalmWall needs OPNsense's standard web GUI user** | "Strict security" is on in OPNsense. CalmWall changes nothing, and Health shows only this line. | Each run | Red | Turn off Strict security in System › Settings › Administration and restart the router. |
| **A CalmWall test file is on the router** | A file used only for testing CalmWall is there. CalmWall ignores it. | Each run | Amber | Remove the file the line names. |
