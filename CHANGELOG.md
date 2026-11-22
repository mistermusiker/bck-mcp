# Changelog

Notable changes to bck-mcp. Each version is also published as a [GitHub release](https://github.com/mistermusiker/bck-mcp/releases).

## 0.7.2 - 2026-11-23

- Updates from GitHub: WordPress now offers new bck-mcp versions on the Plugins page, including automatic updates.
- Every release package is signed (Ed25519). The plugin installs an update only if the signature matches the key built into it.
- Updates wait while a backup, upload or check is running.
- English interface with German as the second language (de_DE, de_DE_formal, de_AT, de_CH, de_CH_informal). All names in the code, in stored data, in the hub protocol and in the MCP output are English.
- Clean start: backups made with earlier versions are no longer read, and every site needs a new key (key lines from earlier versions are not accepted). New backups go to the Drive folder `bck-mcp/<site>`. Settings, the Google connection, linked sites and MCP access tokens are converted on the first load.
- Hub and linked sites need 0.7.0 or newer on both sides.
- First public release.

## Before 0.7.2

Versions 0.1.0 to 0.7.1 (November 2026) were used privately and built the groundwork:

- encrypted full and daily backups to Google Drive, with every uploaded file verified
- setup page, self-test and diagnostics
- read-only MCP server
- the hub for several sites, which may start backups and switch a site's schedule on, never off
