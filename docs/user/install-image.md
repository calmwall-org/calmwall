# Installing CalmWall from the image

The CalmWall image is OPNsense, exactly as its makers ship it, with CalmWall already added. You
write it to a USB stick, install it on the router computer, and open CalmWall in a browser.

## What you need

- The router computer: at least two network ports, 4 GB of memory, 16 GB of disk. Everything on
  its disk is erased.
- A USB stick of 4 GB or more. Everything on it is erased.
- Another computer with a browser, and a network cable.

## 1. Check the download

Next to the image there is a file `SHA256SUMS`. It lists four files: the image, `files.sha256` and
`BUILDINFO` (the build's own notes on the image's files and what it was built from), and the
CalmWall package for an existing OPNsense.

- **Windows** (PowerShell): `Get-FileHash calmwall-*.img.bz2`
- **macOS** (Terminal): `shasum -a 256 calmwall-*.img.bz2`
- **Linux**: `sha256sum calmwall-*.img.bz2`

The long number must be the same as the one in `SHA256SUMS`. If it is not, do not use the file:
download it again.

## 2. Write the USB stick

Use [balenaEtcher](https://etcher.balena.io/) (Windows, macOS, Linux): choose the
`.img.bz2` file, choose the stick, click **Flash**. You do not need to unpack the file first.

On Linux or macOS you can also use `dd` (only if you know which device is the stick):
`bzcat calmwall-*.img.bz2 | sudo dd of=/dev/<stick> bs=1M`

## 3. Start the router from the stick

1. Plug in the stick, a screen and a keyboard, and switch the router computer on.
2. Choose the USB stick as the boot device (often with F11, F12 or Esc right after switching on;
   the key is shown on the screen for a moment).
3. OPNsense starts from the stick. After a few minutes the screen shows `login:`.

While it runs from the stick, the router is in "live mode": nothing you set up is kept, and the
router accepts SSH on its LAN port with OPNsense's default password. **Install first.**

## 4. Install (about 20 minutes)

1. At `login:` type `installer`, then the password `opnsense`.
2. Keymap: press **Enter** to keep the default.
3. Choose **Install (ZFS)** and press **Enter**.
4. Choose **stripe** and press **Enter**.
5. Select the router's disk with the **space bar**, press **Enter**, then **Y** to erase it.
6. Wait until the files are copied (10 to 20 minutes). On **Final Configuration** choose
   **Root Password** and press **Enter**. Type a new password for the router twice (write it
   down).
7. Back on **Final Configuration**, go down to **Complete Install** and press **Enter**, then
   **Reboot now**.
8. Remove the stick while the router restarts.

After the install, SSH is off and the router's page answers only on the LAN port.

## 5. Open CalmWall

1. Connect your computer to the router's **LAN** port with the cable, and the router's other port
   to your internet modem.
2. The router's screen shows the address to open, for example:
   `CalmWall: open https://192.168.1.1/ui/calmwall from a computer on the LAN port.`
3. Open that address in the browser. The browser warns about the certificate once. That is
   expected: the router made its own certificate. Choose to continue.
4. Log in as `root` with the password you set in the installer.
5. CalmWall's setup starts. If this OPNsense is too old for CalmWall, it first asks you to update
   OPNsense. After the welcome it asks you to protect the router login, then about your networks.
   See [The setup wizard](setup.md) for the rest.
6. From then on, logging in at the router's plain address (without `/ui/calmwall`) opens CalmWall. To open
   OPNsense's dashboard after login instead, change root's landing page in OPNsense under
   System › Access › Users.

## If something goes wrong

- **The router does not start from the stick:** check the boot device again; some computers need
  "UEFI" or "Legacy" boot switched on in their setup screen.
- **The browser does not open the page:** check that the cable is in the LAN port, and that your
  computer gets its address automatically (DHCP).
- **CalmWall says "Install first":** the router still runs from the stick. Install (step 4).
