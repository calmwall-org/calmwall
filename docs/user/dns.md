# DNS

DNS turns website names into addresses. The **DNS** page shows how this router looks up names for all networks, and which names it blocks.  
Simple mode shows only **Website names** and **Check a domain**. Advanced mode shows all cards.

In View only the page is not there ([Just look](just-look.md)).

## Website names

The card shows what is in use, for example "Now: Encrypted DNS (Cloudflare and Quad9)", and "All CalmWall networks use this router's DNS."  
Below is the result of a real lookup: "Website names work." or "Website names do not work right now."

- **Find a DNS that works** (only when the lookup fails): the button reads "Testing… (up to a minute)". The router tests encrypted DNS, then the same providers without encryption, then its own DNS, and uses the first that works. If none works, nothing changes. If you chose the DNS yourself, the button only tests and tells you the result; your choice stays.
- **Try encrypted again** (while DNS is not encrypted): tests only encrypted DNS and switches to it when it works. If you chose "not encrypted" yourself, the button is named **Use encrypted DNS**.

A switch made by these buttons is applied like a change from the bar (see "Applying a change").

## Unbound DNS (Advanced mode)

**Where this router asks**:

| Choice | Meaning |
|---|---|
| **Encrypted DNS via a provider (DNS over TLS) — recommended** | Your internet provider cannot read the questions; the DNS provider can. |
| **The same providers, not encrypted** | For networks that block encrypted DNS. |
| **Router's own DNS (recursive)** | Asks the internet's root servers directly. Does not work in some networks. |

- For the first two, turn on **Cloudflare**, **Quad9** or both.
- **DNSSEC**: checks that answers really come from the owner of the name.

## DNS filter (Advanced mode)

The filter blocks names with free lists that OPNsense downloads itself.

- **Router-wide settings**: used by every network without its own settings.
- **Level**: Off, Malware and phishing only, Light, Balanced or Strict. Each choice shows its number of entries and its memory. A level that needs too much of the router's memory cannot be chosen.
- **What is in this level**: names the lists.
- **Always allow** and **Always block**: type a domain and press **Add**; **✕** removes it. A domain also covers all its subdomains.
- **Networks**: one row per network, "Router-wide" or its own level.
- **Edit** on the LAN row: opens **Own DNS filter settings for the LAN**, **LAN level** and the LAN's own two lists. Other networks have their own settings on their network page.

A list entry is applied at once. A message such as "example.com will be blocked in all router-wide networks within 1–5 minutes." appears with **Undo**.

## Check a domain

Is a name blocked, and why?

1. Type the name under **Domain** and choose the **Network**.
2. Press **Check**.

The answer is "Blocked in …", "Not blocked in …" or "Allowed in …", with the reason.  
The check sends nothing anywhere and changes nothing.

When a level blocks the name, there is a button **Always allow**. It asks once. Then it adds the name to the Always allow list that network uses, at once, with **Undo**.

## Applying a change

Two kinds of changes:

- Through the bar: where the router asks, the providers, **DNSSEC**, **Level** and the LAN's own settings.
- At once, never through the bar: list entries (**Add**, **✕**, **Always allow**).

The steps for the bar:

1. Make the change. The panel **What will be done in OPNsense** lists the steps.
2. A bar says "1 change not applied yet", with **Cancel** and **Apply**. Press **Apply**.
3. A new DNS choice is first tested with a real lookup. If it does not work, nothing is changed, for example: "Encrypted DNS does not work in your network (port 853 is blocked), so nothing was changed."
4. For a new DNS choice, other providers or DNSSEC, the window **Checking the change** opens. If your browser cannot reach the router within 2 minutes, the change is undone by itself.  
   A change of only the filter level is applied without this window.
5. "DNS settings applied."

**Cancel** asks "Discard 1 change?" and puts the page back to the applied settings.

"Force router DNS" is not on this page: "Force router DNS and Strict are on the Firewall page."

## What this changes on the router

- Unbound DNS in OPNsense: the entries "[CalmWall] DNS over TLS: …" or "[CalmWall] DNS: …" for Cloudflare (1.1.1.1, 1.0.0.1) and Quad9 (9.9.9.9, 149.112.112.112). None for the router's own DNS.
- Unbound's DNSSEC switch.
- Unbound blocklists: entries "[CalmWall] DNS filter: …" and "[CalmWall] DNS block: …".
- A backup before every change you apply on this page. You can undo it on the Backups page.

CalmWall does not change OPNsense's "Use system nameservers" switch or forwarders you set in OPNsense yourself.
