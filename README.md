# bck-mcp

Encrypted nightly backups of a WordPress site to your own Google Drive. Built for ordinary shared hosting, and checkable by an AI assistant through a read-only MCP server.

> [!WARNING]
> **Experimental.** bck-mcp is at an early stage (0.x) and still changes quickly. It has run every night on the author's own sites only since November 2026, and a new version may need a fresh start (a new key, a new folder in Google Drive).
>
> Do not rely on it as your only backup. Keep your existing backup running alongside it, try it on a staging site first, and test a restore before you trust it. Putting a backup back into a running website (page Restore) is new: try it on a test installation first.

The plugin speaks English and German. It follows the language of your WordPress site, and in the admin the language set in your profile.

## What it does

- **Backs up every night by itself.** A full backup on Sundays, and on the other days a daily backup with everything new or changed since the full backup.
- **Encrypts before anything leaves the server.** Each backup gets its own key, sealed to your public key with libsodium (X25519 sealed box); the files are encrypted with XChaCha20-Poly1305. The private key is a single line of text that only you keep. The site never stores it.
- **Sees only its own files in Google Drive.** The plugin uses the `drive.file` scope, so it can only read and write files it created itself.
- **Proves the result.** Every uploaded file is checked against the size and MD5 checksum Google reports. A test decryption compares every file byte for byte with the original.
- **Copes with shared hosting.** Work runs in steps of at most 12 seconds, survives processes the host kills, and resumes interrupted uploads. No cron job in the hosting panel is required; an external cron call makes the nightly start punctual.
- **Speaks up only when something is wrong.** You get a mail when a night fails, when uploads fail three times in a row, or when no backup has reached Google Drive for 26 hours.

## Putting a backup back

The page "Restore" lists every backup of the site. Choose one, decide what to put back (everything, only the database or only the files) and enter the key line. The plugin fetches the backup from Google Drive where needed and unpacks it next to the website; the key line is used once and not stored. "Put the backup in" then swaps the files and tables; visitors see a maintenance notice for a few seconds. The state from before stays until you delete it, and "Undo" brings it back.

After the plugin was deleted and installed again, or on a fresh WordPress at the same address, "Check backups in Google Drive" reads the backups of the site back into the list.

## In an emergency: the rescue page

When a site no longer runs, its backups can still be opened. The rescue page is a single HTML file (`bck-mcp-rescue.html`, in German `bck-mcp-rettung.html`) that ships with the plugin and is attached to every release. Download the week folder from Google Drive, open the rescue page in a current browser, drag the files in, enter the key line and save the day you need as a TAR file with `database.sql` and the folder `files`. The page works offline: it has no network access, and the key line never leaves your computer. The page "Emergency" in the plugin shows whether these three things are at hand (the Google account, the key line and the rescue page), and offers the rescue page and a printable emergency sheet that says where they are kept. The sheet can carry the key line for a printout to keep in a safe: when a key is created, or by inserting the line you keep. The line is checked in the browser and never sent or saved.

## Several sites: the hub

One installation can be the hub for your other sites. It shows all backups on one page, checks Google Drive itself every morning, mails you when a site goes quiet, and wakes the linked sites every five minutes, so only the hub needs a cron job. Linked sites use the hub's key, so one key line opens every backup.

The hub's rights are deliberately narrow. It may start a backup (at most three a day), switch a site's schedule on or change its time, and update bck-mcp to the newest signed release. It can never switch a schedule off, delete or restore anything, change other settings, install other software or see the private key. Each site decides what the hub may do when it is linked and can change it later.

A site that moves to another address, for example from a staging address to its live domain, keeps its backups and its link. When the hub has not reached it for a day, the site reports its new address to the hub itself; the hub checks the site there before it takes the address over. The site's folder in Google Drive gets the new name as well.

## MCP server

The built-in MCP server lets Claude or another MCP client check your backups, for example every morning. It is read-only: `backup_status`, `list_backups`, `get_run_log`, `check_drive`, and `hub_overview` on the hub. It returns dates, sizes, checksums and errors, never content, and it cannot start, change or delete anything. Access uses named tokens that you create and revoke on the plugin's MCP page, with a main switch and an access log.

## Requirements

- WordPress 6.0 or newer
- PHP 7.4 or newer with libsodium (the setup checks this)
- A Google account for Google Drive

## Installation

1. Download `bck-mcp-x.y.z.zip` from the [latest release](https://github.com/mistermusiker/bck-mcp/releases/latest). Use this file, not the "Source code" archive.
2. In WordPress go to Plugins → Add New Plugin → Upload Plugin, choose the file and activate it.
3. The setup page opens by itself and walks you through four steps: server check, Google Drive, key, schedule.
4. Keep the key line in a safe place, and not in the same Google Drive as the backups. Without it nobody can open a backup, including you.

To add another site, open *All sites* on the hub, choose *Add site* and confirm on the other site.

## Updates

New versions are published as GitHub releases. Settings, Updates asks one question: when does this site install a new version? Without a hub: automatically 3 days after the release (recommended), automatically at once, or by hand. On a site linked to a hub: with the hub (recommended), which installs a version once it runs on the hub, or by hand. The switch for automatic updates on the Plugins page shows the same choice. The hub can also update its sites with one button. Every release package is signed: the plugin installs an update only if the signature matches the key built into it, and it waits while a backup or upload is running.

## External services

- **Google Drive** (Google LLC) stores the encrypted backup files. [Google Privacy Policy](https://policies.google.com/privacy)
- **bck-mcp Gateway** at grp.solutions, with grpservice.de as a fallback, is used only when you connect Google Drive and when access is renewed. It holds the secret of the shared Google app, adds it to the token request and passes the request on to Google. It stores no tokens; its only record is a short-lived request counter per hashed IP address. Backup files never pass through it.
- **GitHub** is asked about twice a day whether a new version exists.

There is no telemetry.

## Security

Please report vulnerabilities privately through *Security → Report a vulnerability* in this repository, not as a public issue.

## Changes

See [CHANGELOG.md](CHANGELOG.md).

## License

GPL-2.0-or-later. © Roger Kirchhoff, [grp.solutions](https://grp.solutions)
