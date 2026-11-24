# Changelog

Notable changes to bck-mcp. Each version is also published as a [GitHub release](https://github.com/mistermusiker/bck-mcp/releases).

## 0.7.4 - 2026-11-24

- Updates from GitHub: WordPress now offers new bck-mcp versions on the Plugins page, including automatic updates.
- Every release package is signed (Ed25519). The plugin installs an update only if the signature matches the key built into it.
- Updates wait while a backup, upload or check is running.
- English interface with German as the second language (de_DE, de_DE_formal, de_AT, de_CH, de_CH_informal). All names in the code, in stored data, in the hub protocol and in the MCP output are English.
- Clean start: backups made with earlier versions are no longer read, and every site needs a new key (key lines from earlier versions are not accepted). New backups go to the Drive folder `bck-mcp/<site>`. Settings, the Google connection, linked sites and MCP access tokens are converted on the first load. A site linked to a hub accepts the new key of the hub under Settings, Key.
- A site linked to a hub says so at the top of every bck-mcp page, shows that its key comes from the hub, and offers "Accept key" instead of "Create key" while a new key of the hub waits. The hub names the waiting key as the cause when such a site has no key.
- Hub page "All sites": while it is open, it asks every site once a minute, so a backup started on the site itself shows up without reloading; it looks into Google Drive itself at most every five minutes. "Back up now" asks the site first and opens no dialog while a backup is already running there.
- A site that is making its first backup, or catching up after a failed night, is shown as "running" in blue instead of as a problem. The summary on top links to the details of every site it names.
- Exact wording: "backed up last night" only for backups from the schedule; a backup started by hand after a failed night is no longer reported as a late attempt, the failed night shows as a note.
- The bck-mcp menu stays open on the setup page after the setup is done.
- Hub and linked sites need 0.7.0 or newer on both sides.
- First public release.

## Before 0.7.4

Versions 0.1.0 to 0.7.3 (November 2026) were used privately and built the groundwork:

- encrypted full and daily backups to Google Drive, with every uploaded file verified
- setup page, self-test and diagnostics
- read-only MCP server
- the hub for several sites, which may start backups and switch a site's schedule on, never off
