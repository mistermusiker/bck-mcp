# Changelog

Notable changes to bck-mcp. Each version is also published as a [GitHub release](https://github.com/mistermusiker/bck-mcp/releases).

## 0.9.22 - 2026-12-11

- Page Backups: the line that the hub has been quiet for more than 26 hours sits in a light amber box with a border all around, like the other notes, instead of next to a stripe on the left.

## 0.9.21 - 2026-12-11

- Moving a site to another address, for example from a staging address to its live domain: the site notices the move, because the address it stored differs from its address now or because its hub has not asked for more than 26 hours. It then reports its new address to the hub, signed with the secret of the link. The hub finds the site by that secret, asks it at the new address and only then takes the new address over. On the page "All sites" the row then shows the new address, and its details name the earlier one.
- After a move the site renames its folder in Google Drive to the new address, if the folder still bears the name of the old one, so a fresh installation under the new address finds the backups again. For 14 days the page Backups and Settings, Hub say that the site moved, whether the hub knows the new address and the new name of the folder.
- A site of a hub that has not been asked for more than 26 hours says so on the page Backups and under Settings, Hub, instead of "Connected to the hub".
- "Add site" first asks the site at /wp-json/, which plugins for a maintenance or coming soon mode let through more often, and only then at ?rest_route=. When the site shows a web page instead of an answer, the message names a maintenance or coming soon mode as the likely cause. The hub also wakes its sites at the address they reported when they were linked.
- A site that does not answer: the advice on the hub adds what to do if it moved.
- MCP server: list_backups names the folder in Google Drive as it is called, not as a new folder would be named.

## 0.9.20 - 2026-11-29

- Backups, location "Server": the window shows the folder and one sentence on what is in it (how many encrypted files, their size together, and that they are the database, a table of contents and the parts with the files of the website) instead of a line for every file.
- No window of bck-mcp grows taller than the screen any more: with a lot of content only its middle scrolls, the title, the × and the buttons stay visible.

## 0.9.19 - 2026-11-28

- Settings, Updates: one question, "When does this site install a new version of bck-mcp?", with one choice. Without a hub: "Automatic, 3 days after release" (recommended), "Automatic, at once" or "By hand". On a site of a hub: "With the hub" (recommended), which installs a version once it runs on the hub, or "By hand". The row says the choice and what happens next. The waiting time of 7 days and the long notes are gone.
- The switch for automatic updates on the Plugins page is the same choice: saving the choice sets it, and switching it there changes the choice. Below it one line says what applies.
- A fresh installation switches automatic updates on at its first activation; connecting to a hub chooses "With the hub".
- Hub page "All sites": behind the version, the update choice of each site instead of "updates itself".

## 0.9.18 - 2026-11-28

- Hub page "All sites": a site that only waits for the hub to run the new version now has an active button "Update to 0.9.x"; it updates the hub first, then the site. So the number on the button above the list matches the active buttons in the rows.
- The line about the newest version says how many sites run an older one and, where not all of them can be updated from the hub, how many can.

## 0.9.17 - 2026-11-28

- Hub page "All sites": the section Sites starts with the line about the newest version on GitHub; the sentence "Every site backs itself up every night ..." is gone. The line and the note of the greyed button "Update" no longer add that unpublished versions are installed by hand.
- First release on GitHub since 0.7.7; 0.7.8 to 0.9.16 were built but not released.

## 0.9.16 - 2026-11-28

- Hub page "All sites": every row, the hub included, always has the button to update bck-mcp. With a newer published version it reads "Update to 0.9.x"; otherwise it reads "Update", is greyed and says on a click why there is nothing to update.

## 0.9.15 - 2026-11-28

- Hub page "All sites": below the first sentence of the section Sites, the newest version of bck-mcp published on GitHub with its date, and how many sites run an older one (their rows have the button "Update to ..."). "Ask GitHub again" checks at once instead of using the answer of up to six hours ago.

## 0.9.14 - 2026-11-28

- Rights of the hub as a list: the settings of a site (row Hub) and the details of a site on the hub show every right with ✓ when it is allowed and ✗ when it is not, instead of a sentence that named only the allowed ones.

## 0.9.13 - 2026-11-28

- Hub: update bck-mcp on the connected sites from the page "All sites". Every row with an older version has the button "Update to 0.9.x", the hub itself included; from two sites on, one button on top updates all of them, the hub first. The hub only sends the order: each site fetches the newest signed release from GitHub itself, checks it as every update and installs only versions that already run on the hub. While a backup or check runs there, the update waits until it is done.
- New right "update bck-mcp" for the hub, checked for new connections. Sites connected before 0.9.13 allow it on the site under Settings, Hub, "Change rights". The button works with sites that run 0.9.13 or newer.
- "All sites" shows behind the version whether a site updates itself, and a waiting or failed update. The settings of a site name the last update ordered by the hub.

## 0.9.12 - 2026-11-27

- Emergency: "Save rescue page" notes the save only after the file has gone out, and the page waits for the file before it loads again. An open dialog is no longer closed by that.
- Restore: without Google Drive, backups that are no longer on the server cannot be chosen; the list says so.
- Backups: the line below the list leads to the page Restore and to the page Emergency.

## 0.9.11 - 2026-11-27

- Restore: the page now starts with the list of all backups of this site, the newest week open, older weeks folding open. Each row has the button "Put in"; it opens the dialog with this backup already chosen, so only the scope and the key line are left. A backup that is being prepared, is prepared or is in shows in a card above the list.
- New page "Emergency": what you need when the website fails completely, and whether it is at hand. A sentence on top says what is still missing; below it the three things (Google account, key line, rescue page), the two checks of the backups, and the two ways to your data. The page notes when the rescue page was last saved. These sections stood on top of the page Restore before.

## 0.9.10 - 2026-11-27

- Restore: one button for Google Drive instead of two. "Check backups in Google Drive" first adds every backup of this site that is in Google Drive but missing from the list (what "Read backups from Google Drive" did in 0.9.9), then checks every file of the last 14 days. The result names both. The separate button is gone; the section "Put a backup in" points to this one.

## 0.9.9 - 2026-11-27

- Restore: new button "Read backups from Google Drive". After the plugin was deleted and installed again, or on a fresh WordPress at the same address, the list of backups is empty although the backups are still in Google Drive. The button reads every complete backup of the last 200 days from the folders of this site in Google Drive back into the list, so "Prepare a backup" can fetch and put them in. It needs no key line, changes nothing in Google Drive and says at the end how many backups it read, which key line opens them and which backups it left out and why.
- Backups: when the list is empty, a note names this button.

## 0.9.8 - 2026-11-27

- Texts reviewed throughout: about 220 messages and page texts are clearer. Wrong or outdated ones are fixed: where to switch the hub off, the progress of "Prepare a backup" (it said "Restore"), the hint on the server folder and on the rescue page, which said bck-mcp cannot put a backup back yet, and the copy hint that only named Cmd+C.
- Dialog "Put the backup in": says what is lost, depending on the scope: what was added since the backup is then no longer on the website.
- Cancelling on the page Backups: the dialog and its button name what is cancelled ("Cancel backup", "Cancel upload"), instead of a button "Cancel" that reads like "close the dialog". The note on the last failed or cancelled run names it too.
- Hub, All sites: the sentence on top speaks of the backups of a site, not of the site ("The backups of all 4 sites are fine").
- Messages without a next step now name one: server errors, Google Drive full, wrong key line, steps cut off by the server, a readable working folder, a missing header file on the rescue page.
- German: one word for one thing: "verschlüsseln" (not "verschließen"), "Schlüsselzeile", "Schlüssel UBCK-..." (not "Fingerabdruck"), "Backup" (not "Sicherung", "Lauf", "Aufgabe"), "aufrufen", "einspielen", "Hochladen", "Versuch", "eingeschaltet".

## 0.9.7 - 2026-11-27

- Removing a site from a hub, disconnecting and switching the hub off: the texts no longer say "as before". They say what it means: the site backs up on its own, without a hub, by its own schedule and with the same key.
- The note on a removed site names the time of its schedule and its key, and says when a cron job of its own is needed because the hub no longer calls the site.

## 0.9.6 - 2026-11-27

- German wording: a backup is "erzeugt", no longer "gemacht" (button "Erstes Backup jetzt erzeugen" and the sentences around it).

## 0.9.5 - 2026-11-27

- Setup, step 3, "There is already a hub": the address of the site has a small button that copies it to the clipboard.

## 0.9.4 - 2026-11-27

- Hub, All sites: a site connected within the last 26 hours that has no backup yet is no longer shown as a problem. It gets the state "New", and the sentence on top asks for the first backup, with the button "Make the first backup now". The dialog no longer offers a choice there: the first backup is always a full backup.
- After a night without a backup, such a site counts as a problem as before.
- A site added a moment ago is asked while the page loads, so its real state shows at once.

## 0.9.3 - 2026-11-27

- The page Setup stays in the menu after all four steps are done. Before, its menu item disappeared then.

## 0.9.2 - 2026-11-27

- Connecting a site to a hub: the result ("Connected.") stays open until you close it. Before, the tab closed by itself after three seconds. The result names the key that encrypts from now on and, where the site had a key of its own, the key that older backups still need.
- Removing a site from a hub: the hub confirms it ("Site removed"). The site itself shows a note on every page of bck-mcp: which hub removed it and when, that it keeps backing up with its key, and how to connect it again. The note stays until "Hide this note" or until the site is connected again.

## 0.9.1 - 2026-11-26

- Restore, second part: a prepared backup can be put in. "Put the backup in" makes the unpacked files and the website's files change places, and the tables of the backup and the website's tables as well. For a few seconds, visitors see a maintenance notice.
- The dialog asks two things every time: whether the settings of bck-mcp (key, Google connection, hub, schedule) stay as they are today or come from the backup, and the same for wp-config.php. Keeping those of today is the choice made in advance.
- The state from before stays until you delete it. Until then "Undo putting the backup in" brings the website back to what it was right before; the row "Old state" says how much space it takes and deletes it.
- What never moves: the working folder with the backups, cache and backup folders of other plugins, bck-mcp itself, another WordPress in a sub-folder, symbolic links.
- Safety: only one such action runs at a time. The planned moves are written down before the first one; if a request ends in the middle, the next page view finishes it or takes it back.
- The section and its texts now say "put in" throughout (German: einspielen).

## 0.9.0 - 2026-11-26

- Restore, first part: the page Restore has a section "Put a backup back". "Prepare a backup" asks for the backup, the scope (everything, database only, files only) and the key line. The backup is fetched from Google Drive where it is no longer on the server, every file is checked against its checksum, the files are unpacked into the working folder and the database is put into tables of its own prefix. The website itself is not changed: switching over to the unpacked state comes with a later version.
- A daily backup is put back together with its full backup; files deleted between the two are removed again.
- "Discard" removes the unpacked files and the tables. A failed or cancelled run removes them itself.
- The key line is used once to open the data keys of the backups needed and is not stored.

## 0.8.9 - 2026-11-26

- Diagnostics has two tabs: "Tests" with the tests as before, and "Log" with the recent runs, the calls for the schedule and the technical details of the Google connection.
- Fixed: on the page Restore, the details of "Open a backup as a test" ran out of their box on the right. Each backup now has a block of its own with one row per fact.
- Settings, Key: the fold-out "1 older key" lists only the older keys; the active one stands in the row above.
- Settings, Schedule: the fold-out is called "Cron job on the server" once a cron job calls the website, and "Set up a cron job on the server" only while none does.
- Backups on narrow screens: the line of a week wraps instead of being cut off.

## 0.8.8 - 2026-11-26

- Settings: one list instead of five status cards and six sections. Each row says what it is, what applies and what can be changed: Google Drive, Key, Schedule, Notifications, Updates, Hub.
- Every change is made in a dialog with "Cancel" and "Save": the schedule (on or off, and the time), the address for notifications and the waiting time of updates. There is no "Save" on the page any more and no switch that acts at once. Switching the schedule off asks once more.
- Notifications have a row of their own, with "Change" and "Send test mail".
- The technical details of the Google connection moved to Diagnostics.
- Backups on narrow screens: each backup is shown as a block, so "Download" no longer lies beyond the right edge.

## 0.8.7 - 2026-11-26

- Styles: the button "Delete on the server" in the details of a backup and the line that folds the cron job open use the colours and the corner radius of the design system.

## 0.8.6 - 2026-11-26

- Backups: one sentence on top says whether the website is backed up, when the last backup was confirmed in Google Drive and when the next one is due; it replaces the four status cards. With a problem, "What is going on?" and "What you can do" stand below it, as on the page All sites.
- Backups: shorter rows with date, kind, size, state and "Download". Content, duration, name, location and "Delete on the server" fold open under "Details". The weeks are headed "Week from ...".
- Backups: one button "Back up now" with the same dialog as on the hub; it recommends the daily backup. The two buttons that started at once are gone.
- "Recent runs" moved from Backups to Diagnostics.
- A site that belongs to a hub names the hub in one line on the page Backups. The notice on top of every page only appears while a new key of the hub waits to be accepted.
- Fixed: on the page Settings, the "Copy" buttons for the cron job address and line copied the wrong text.

## 0.8.5 - 2026-11-26

- New page "Restore": everything for the day the website fails, in one place. It lists what is needed then (the Google account with the backups, the key line, the rescue page, the emergency sheet) and what can be checked beforehand: "Open a backup as a test" (so far "Test decryption" under Diagnostics) and "Check backups in Google Drive" (so far on the page Backups). Each check shows when it last ran and what came out; a backup that was never opened as a test is marked.
- The key line of the active key is verified on the page Restore. Settings keep the button only for a new key that waits for its first check.
- The page Backups ends with a link to Restore; the section "In an emergency" moved there.
- All sites: the details of every site offer its emergency sheet.
- Restoring into a running website is not part of this version; the rescue page hands out the files and the database.

## 0.8.4 - 2026-11-26

- On the hub, a click on "bck-mcp" in the menu opens All sites first. What belongs to the hub itself (morning check, hub mails, switching the hub off) moved from Settings to that page; the address of the hub mails is changed in a dialog. The button "Open All sites" is gone.
- Schedule: one sentence says when the backup starts. The section "External cron job" is gone. Below the sentence, "Set up a cron job on the server" folds open and explains what to enter at the host: the address, the interval and, for hosts that want a command, the line. Where the plugin can add the cron job itself, that button comes first.
- The calls of the last 24 hours (cron job on the server, hub, WP-Cron) moved from Settings to Diagnostics, section "Calls for the schedule".
- Clearer names: "Backups of this site" instead of "All backups", "Last backup" and "Next backup" instead of "Last run" and "Next run", "Check backups in Google Drive", "Test connection".

## 0.8.3 - 2026-11-26

- New key, button "Print": prints the emergency sheet with the new key line, to keep in a safe. The sheet loads in a hidden frame of the page, gets the line there and is printed; the line is not sent to the server again. The sheet says that backups from now on use the new key and older ones still need the previous key line.
- Emergency sheet: a field to insert the key line you already keep, for the printout. The line is checked in the browser only (its checksum, and its key ID where the browser has X25519) and is neither sent nor saved; a line of another key is refused. Reloading the page removes it.
- On the sheet the key line stands large, in capitals and in groups of four, for typing it back from paper. The rescue page and the plugin ignore spaces, line breaks and capitals.
- The emergency sheet of the hub names the other websites the same key opens.

## 0.8.2 - 2026-11-26

- Week folders in Google Drive are named after the website first: `example.com-week-2026-11-29`, so the ZIP file downloaded from Google Drive starts with the website. The hub sorts week folders by the day in their name, so old names (`week-2026-11-24`) and new names sort together. It applies from the next full backup on; daily backups of the running week still go into the folder of their full backup.
- Rescue page and settings say how week folders are named.
- 0.8.1 was built but not released; its name `week-2026-11-29-example.com` was never used.

## 0.8.1 - 2026-11-26

- Rescue page: a backup is known by its website and its name. Backup names hold only date, time and kind, so two websites can have backups with the same name; a daily backup is now saved only together with the full backup of its own website, never with a full backup of the same name from another website. Files of two websites that lie in folders of the same name are refused with a note to add one website at a time. With backups of several websites, each website gets a heading, and the line above "Save" names the website.
- Week folders in Google Drive carry the website: `week-2026-11-29-example.com` instead of `week-2026-11-29`, so a ZIP file downloaded from Google Drive names the website. It applies from the next full backup on; daily backups of the running week still go into the folder of their full backup. Older week folders keep their names.

## 0.8.0 - 2026-11-25

- Rescue page: one HTML file, in English (`bck-mcp-rescue.html`) and German (`bck-mcp-rettung.html`), that opens the backups on your own computer, without internet and without any website. Drag in the week folder or the ZIP files from Google Drive, enter the key line, choose the day and save. You get the same TAR file as the download in the WP-Admin: `database.sql` and the folder `files`, a daily backup together with its full backup. Every file is checked against its SHA-256 from `header.json`, every message is authenticated while decrypting, and the database must match its checksum. The key line stays in the page; the page has no network access. Chrome and Edge write the file straight to the disk; other browsers keep it in memory until it is saved.
- Page "Backups", new section "In an emergency": the Google account, the folder in Google Drive, the key and who keeps the key line, and the buttons "Save rescue page" and "Emergency sheet". On the hub there is an emergency sheet for every linked site.
- Emergency sheet: a printable page with what an emergency needs (Google account, folder, key ID, where the key line and the rescue page are kept, who helps) and the four steps of the rescue page.
- Setup, step "Key": a line to keep the rescue page with the key line.
- Every release on GitHub carries both rescue pages as well.

## 0.7.9 - 2026-11-25

- Hub page "All sites": the version of every site, the hub included, is the last line in the column "State" ("bck-mcp v0.7.9"), as of the site's last answer. The page asks every site once a minute while it is open. The note "The hub runs ..., the site was running ..." is gone.
- Weekly report of the hub: a site with an older version reads "bck-mcp 0.7.3, older than on the hub" instead of "new version available".
- 0.7.8 was built but not released.

## 0.7.8 - 2026-11-25

- Hub page "All sites": every site shows its bck-mcp version below its name, the hub included.

## 0.7.7 - 2026-11-25

- Hub page "All sites": a site with an older version than the hub now reads "The hub runs 0.7.7, the site was running 0.7.6" instead of "New version 0.7.7 available". The hub's own version need not be released on GitHub yet, so the site may not be offered it.
- 0.7.6 was built but not released.

## 0.7.6 - 2026-11-24

- A site linked to a hub installs updates by itself only once the hub runs the new version. Update the hub first; the other sites follow at the next update check of WordPress after the hub has passed on its version (at its morning check, or while its page "All sites" is open). The hub gets no right to install anything.
- On a site of a hub, automatic updates wait no extra days by default; Settings, Updates and the Plugins page say that the hub releases new versions.
- 0.7.5 was built but not released.

## 0.7.5 - 2026-11-24

- Settings, Updates: automatic updates of bck-mcp wait none, 3 or 7 days (3 by default), counted from when the site first sees the new version. An even newer version starts the waiting again. Updating by hand on the Plugins page is always possible. A good choice is no waiting on a test site and 3 days on all others.
- The section shows the installed and the newest version, whether automatic updates are on for bck-mcp, and from when the new version is installed. The Plugins page says the same below the switch for automatic updates.
- When GitHub cannot be asked, automatic updates wait as well.
- The switch for automatic updates on the Plugins page no longer turns into "Auto-updates disabled" while a backup runs.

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
