# Networks

**Networks** lists your networks. Here you add, change or delete a separate network.  
Each separate network has its own number (VLAN). The router keeps devices in different networks apart.

In View only the page is a list you can only read ([Just look](just-look.md)).

## The list

- The first entry is **LAN**, "Home · main network": your main Wi-Fi and cables. It has no settings here and cannot be deleted. **DNS →** opens the DNS page.
- Every other network shows its name, its type, "VLAN 30" with its addresses, a line "Access: …" and its state.
- "(changed)" after the type: the network's rules differ from its type.
- **Cards** / **List**: switches the view.
- **Settings →**: opens a network.
- **Print the VLAN card**: shows each network with its number, to enter in your switch or Wi-Fi access point. **Print this card** prints it.

The states: **Applied**, **Pending**, **Needs attention** (the reason is next to it), **Deleting** or **Internet paused**.

## Network types

A type fills in the rules. The name is yours.

| Type | For | What it allows |
|---|---|---|
| **Trusted** | Your computers and phones | Internet, the router admin page and all your other networks. |
| **Guests** | Internet only, fully isolated | Internet only. No other network can reach it, not even a Trusted one. |
| **Smart home (IoT)** | Internet, isolated from your devices | Internet only. Your Trusted networks can reach it; it cannot reach them. |
| **TV / Media** | Internet for TVs and streaming boxes | The same as Smart home (IoT). |
| **Cameras** | No internet | No internet. Only your Trusted networks can reach it. |
| **Kids** | Internet with a content filter | The same as Smart home (IoT), with its own DNS filter that also blocks adult sites and search engines without SafeSearch. |

The LAN counts as a Trusted network.

## Add a network

1. Press **+ New network**.
2. **1. Type**: choose a type. The name and the number are filled in.
3. **2. Network**: change **Name** and **VLAN tag** if you like. The tag is a number from 2 to 4094. Enter the same number in your switch or Wi-Fi access point.
4. Read **What will be done in OPNsense**.
5. Press **Create network**. Then see "After Apply" below.

Advanced mode shows two more parts. They follow the VLAN tag until you change them.

**3. Addresses and DNS**
- **Network address (IPv4)**, **Mask**, **Router address (gateway)**.
- **Give out addresses automatically (DHCP)**, with the first and last address.
- **IPv6**.
- Under **Advanced**: **Lease time** and **Search domain**.

Devices in every CalmWall network use this router as their DNS server.

**4. Security**
- **Access level**: **Trusted**, **Isolated** or **Offline**.
- The switches **Block access to other networks**, **Block access from other networks**, **Also block your Trusted networks**, **Block the router admin page**, **Block ping to the router**, **Scan protection** and **Force router DNS**.
- The **DNS filter** of this network.
- A warning shows when a setting is less safe than the type.

## Change a network

Open it with **Settings →**. The page has the same parts as the form.

Most changes wait in the bar at the bottom: "1 change not applied yet", with **Cancel** and **Apply**.
- **Apply**: see "After Apply" below.
- **Cancel**: puts the page back to the applied settings.
- Leaving the page with changes asks "Discard 1 change?".

These do not wait in the bar:
- **Change type…**: gives the network the rules of another type. The number and the addresses stay.
- **Pause internet**: cuts the internet for this network until you press **Resume**. It asks once and is applied at once, without the windows below ([Emergency stop and Pause](emergency-stop.md)).
- **Always allow** and **Always block** (Advanced mode, with **Own DNS filter settings** on): **Add** and **✕** are applied at once. A message offers **Undo**.

## After Apply

**Create network**, **Apply** and **Delete network** work the same way:

1. The window **Applying the change** opens. The router checks the change first.  
   It refuses a change that would lock you out, for example new addresses for the network you are connected through.
2. The window **Checking the change** opens. Your browser must reach the router again. When it does, the change is kept.
3. If the browser cannot reach the router for 2 minutes, the router puts the old settings back by itself: "Your change was undone automatically." Press **Reload** and apply again.

Keep the page open while the windows show.  
After 20 seconds without an answer you see "The router does not answer yet." and **Try again now**. This button asks the router again at once.

## Delete a network

1. Open the network. Under **Danger zone** press **Delete network**.
2. Read what will happen: its devices lose their connection, and its firewall rules, DHCP range, exceptions and address reservations are removed.
3. Type the network's name and press **Delete network**.

The router refuses to delete the network you are connected through.

## The address of the LAN

This page cannot change the address of the LAN.  
Only the setup wizard on a new router can move the LAN to new addresses ([The setup wizard](setup.md)).

## What this changes on the router

- For each network: a VLAN on the home port, an interface with the router's address, a DHCP range, firewall rules and two aliases in OPNsense: "networks it may not reach" and "exceptions on all ports". All marked "[CalmWall]".
- **Force router DNS**: one rule for all such networks that sends DNS for other servers to the router, and a rule per network that blocks DNS over TLS.
- **Pause internet**: one blocking rule until you resume.
- **Delete network**: removes all of it.
- A backup is made before a network is created, changed or deleted. You can undo that on the [Backups](backups.md) page.
- **Pause internet** makes no backup. Undo it with **Resume**.
