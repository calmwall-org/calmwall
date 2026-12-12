# Changelog

## 0.5.1

1. Removing CalmWall no longer prevents Intrusion Detection from starting in OPNsense. If you already removed version 0.5.0 and still use Intrusion Detection, just go to Services → Intrusion Detection and hit Apply once.
2. On a self-configured router (View only), installing CalmWall no longer messes with Intrusion Detection.
3. The Repair button on the Health page now also fixes a CalmWall network if it was changed in OPNsense, and it shows you exactly what it’s going to restore.
4. Overview now only claims connection quality is measured when it actually is. Active Protection level names are consistent everywhere.
5. Only admins can install CalmWall updates now. We also replaced the old spare signing key with a new one.

## 0.5.0

First public release.

1. Setup wizard, Networks, Firewall, DNS filter, Active Protection, Health, Backups and Updates.
2. Works on OPNsense 26.7 or newer (amd64). Install from the image on a clean router, or as a package on an existing OPNsense.
3. If you already configured OPNsense yourself, CalmWall opens in View only and changes nothing.
4. Updates are installed only when the signature matches the CalmWall key.
