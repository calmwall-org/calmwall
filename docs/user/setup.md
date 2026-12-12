# The setup wizard

The wizard opens by itself when you open CalmWall on a router that is not set up yet.
How to get here: [Installing CalmWall from the image](install-image.md) or [Installing CalmWall on an existing OPNsense](install-plugin.md).

Almost nothing changes on the router before you press **Apply** in step 7. The one exception is the login in step 2.

## Before the first step

Sometimes the wizard first shows one of these pages:

- **Install first**: the router still runs from the install stick. Install OPNsense first.
- **First, update OPNsense**: this OPNsense is too old. **Update OPNsense now** updates it (with a backup first) and restarts the router.
- **This router is already set up**: the router was set up by hand before. CalmWall shows what it found and offers only **Just look** (it shows everything and changes nothing). This cannot be switched back. More: [Just look](just-look.md).

## The steps

The top of the page shows "Step … of 8" (of 7 with **I know networking**, which skips the VLAN step). **Back** keeps your answers.

1. **Let's make your home network safe.**  
   Tick "I understand that CalmWall will change my router's settings" and press **Start setup**.  
   The link **I know networking — skip to advanced setup** skips step 4 and turns on Advanced mode.

2. **Protect the router login.**
   - Password: if the router still has the installer's password, choose your own (at least 12 characters) and type it twice.
   - Two-step login (optional): **Turn on two-step login** or **Skip for now**. To turn it on, scan the code with an authenticator app, type the 6 digits and press **Check the code**.
   - **Continue**. If you changed something, see "After a login change" below.

3. **Your ports.**  
   Choose the **Home port**: the port that goes to your switch or Wi-Fi access point. The current one is already chosen.

4. **Can your equipment keep networks apart?**  
   **Yes, I have one**: your switch or access point supports VLANs.  
   **No, or I'm not sure**: you get one protected home network and can add more later.

5. **Which networks do you want?**  
   (After "No" in step 4 the page is called **Your home network**.)
   - **Home** is always on. **Guests** and **Smart home** are ticked, **Kids** is not.
   - Addresses: all networks get addresses like 10.x.x.x. CalmWall picks the second number; you may type your own (2 to 254).
   - For Home: **Move Home to …** (recommended) or **Keep … for Home**. If Home uses the same addresses as the internet side, it has to move.

6. **How should CalmWall protect you?**
   - **Block ads and trackers**: on, level Light / Recommended / Strict.
   - **Active Protection**: on, level Minimal / Balanced / Maximum (levels 1, 3 and 5). The level that suits your router is marked "recommended for your router".
   - **Measure the connection quality**: ticked.

7. **Ready to apply.**  
   **What will be done** lists everything in plain words. A red box names problems; while there are any, **Apply** stays grey. Press **Apply**.

8. **Your network is ready.**  
   A card with the settings for your switch or access point. You can print it (**Print this card**).  
   Choose **Simple** (recommended) or **Advanced**.  
   **Go to my dashboard** opens the Overview.

## After a login change

A new password or two-step login is switched on at once, in step 2. Your login ends and you see "Log in again to keep this change".  
Log in again within 5 minutes (with two-step login: the code first, then the password). If you don't, the old login comes back by itself. After the login the wizard opens at step 2 again.

## After Apply

The router checks the plan, makes a backup and applies it. What follows depends on step 5:

- **Home keeps its addresses.**  
  The window "Checking the change" opens. If your browser does not reach the router within 2 minutes, everything goes back by itself. The wizard returns to step 7 with your answers.

- **Home moves.**  
  This step does not go back by itself. The page "Your network gets its new addresses" shows the router's new address as a button.
  1. Unplug the network cable for 20 seconds, or restart the computer.
  2. Press the button with the new address.
  3. The browser warns once that the address is "not private". That is expected: continue.
  4. Log in. The wizard shows step 8.

## If you close the page

You can close it at any step. Your answers are kept while the browser tab stays open.  
When you open CalmWall again, the wizard opens again. If you go to another page before the setup is done, you see "CalmWall is not set up yet." and the button **Start setup**.

## What this changes on the router

- First, a backup of the current settings.
- The networks you chose: for each a VLAN, a DHCP range and firewall rules in OPNsense (all marked "[CalmWall]").
- The DNS filter, Active Protection, how the router looks up website names (CalmWall tests what works) and the connection measurement.
- IPv6 is turned off on Home in this version.
- If you chose it: the address of Home and the addresses it hands out.
- The router login, if you changed it in step 2.
- While the wizard is open, Home hands out addresses for 2 minutes at a time, so devices follow a move quickly. The usual value comes back afterwards.

The internet port is never changed.
