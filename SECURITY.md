# Security

CalmWall runs on your router with full rights, so we take every report seriously.

## Report a problem

1. Report it privately: use **Report a vulnerability** on the Security tab of this repository, or write to **security@calmwall.org**. Please don't open a public issue.
2. It helps if you include:
   - CalmWall and OPNsense versions (the “Installed: …” line on the **Updates** page);
   - what you did and what happened;
   - why you think it’s a security issue.
3. Leave out passwords, keys and your public IP.

## What we promise

1. A first reply within **7 days**.
2. A fix as soon as we can, and we’ll keep you updated.
3. Credit in the release notes if you want it.
4. No legal action against good-faith research that stays on your own systems and doesn’t harm anyone else.

## Check that your CalmWall is genuine

1. Every update and every download is signed.
2. Before installing a download, check it as shown on https://calmwall.org/verify
3. On an installed CalmWall, the **Updates** page shows the key fingerprint. Compare it with https://calmwall.org/verify and the update repository [calmwall-org/pkg](https://github.com/calmwall-org/pkg).
4. If a check fails or the fingerprint is different, don’t install anything and tell us.

## Supported versions

Only the latest CalmWall release gets security fixes.  
CalmWall needs OPNsense 26.7 or newer — please keep OPNsense updated too.

## How CalmWall is built for safety

CalmWall runs on your router with root privileges, so these rules are enforced across the entire codebase:

1. No command injection: user input never touches a shell or system command. Privileged actions accept only fixed, allowlisted parameters; hostnames, domains and IP addresses are validated and passed as data.
2. Scoped changes only: CalmWall modifies only objects it created (all tagged [CalmWall]) and leaves your existing rules and settings untouched. All configuration changes go through OPNsense's own models.
3. Safe file operations: files written as root are created with O_EXCL, never through a symbolic or hard link, and checked by file descriptor after opening.
4. Secret redaction: passwords, keys and tokens are masked in logs, events and error messages.
5. Web UI hardening: a strict Content Security Policy; names coming from the network are shown as plain text, never as page code; every change needs an authenticated session and OPNsense's CSRF token.
6. Safe apply and auto-rollback: every change starts with a preview of what will change, a config backup and pre-flight checks. If a network or firewall change locks you out of the router, it reverts automatically.
7. Signed, user-triggered updates: updates are signed and verified on the router before installation, and downgrades are refused. By default, nothing installs until you click the button.
8. Zero tracking: no telemetry, no accounts, no phone-home.

How it's verified: static taint analysis on every change; a scan that no secret appears in test logs or in the public code; automated tests of who can reach whom across all networks before every release; every change reviewed by a second, separate AI model; each release tested on real hardware. Found a security issue? See [Report a problem](#report-a-problem) above.
