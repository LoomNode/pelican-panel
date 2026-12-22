# LoomNode's Pelican Panel

This is a modified version of [Pelican Panel](https://github.com/pelican/panel), run by
[LoomNode](https://loomnode.cloud) as the game panel at panel.loomnode.cloud. It is licensed,
like Pelican, under the GNU Affero General Public License v3.0 only (see LICENSE).

- **Branch `loomnode`**: Pelican plus LoomNode's changes. It currently builds on Pelican v1.0.0-rc.4 (since 2026-11-27). The Pelican v1.0.0 releases (`loomnode-1.0.0.1`, live since 2026-12-17, and later) are in the tags, not on this branch. The Panel's footer links to the tag that is running.
- **Tags `loomnode-<pelican version>.<n>`**: the exact code of each build that ran on panel.loomnode.cloud.
  The Panel's footer links to the tag that is running.
- `main` is upstream Pelican, untouched.

## What LoomNode changed

First made 2026-09-28. Each change is its own commit on `loomnode`; `git log v1.0.0-rc.4..loomnode-1.0.0-rc.4.1` shows them all as they stand on rc.4 (they were rebased onto it; the branch itself moved there with one merge commit, so its older history, on rc.2 and before, is kept).

- 2026-09-28: Fix backup/database creation on PostgreSQL
- 2026-09-28: Evaluate schedule cron expressions in America/Chicago
- 2026-09-28: Enforce node resource limits on every server create and resize
- 2026-09-28: Add a power endpoint to the Application API
- 2026-09-28: Fix node updates that set a value back to its default
- 2026-09-20: Fix daemon deauthorize and cancel transfer requests to match Wings API (#2576)
- 2026-10-10: Show the server start command to admins only
- 2026-10-11: Import schedules from a URL: admins only
- 2026-10-11: Backup downloads: admins only
- 2026-10-14: Sign-in links and shared passkeys for an external customer site
- 2026-10-16: Server panel: "Startup" reads "Game Settings" for customers
- 2026-10-16: Game Settings: hide the start command row from customers
- 2026-10-20: Game Settings: show variable env names and rules to admins only
- 2026-10-21: Game Settings: only the game's settings, for admins too
- 2026-10-22: Game Settings: a dropdown saves the moment a choice is picked
- 2026-10-22: Activity log: a password, token or key setting is kept only as set or empty
- 2026-10-23: Game Settings: a typed value saves when you click away, even to a page link
- 2026-10-24: Node capacity check: a setting to switch it off, off in the test suite, and tests
- 2026-10-24: Schedules: every schedule runs in one panel timezone (America/Chicago)
- 2026-10-24: Power endpoint: reinstall() gets its own docs back; imports sorted
- 2026-11-01: Game Settings: one fold-out section per setting group
- 2026-11-01: Console: a server's owner sees its install output
- 2026-11-08: Footer: link to this Panel's source code (AGPL-3.0 section 13)
- 2026-11-08: this file
- 2026-11-10: Game Settings: a Mods button (a Modrinth browser for Minecraft server mods) and an Update modpack button
- 2026-11-13: Mods page for Minecraft servers (replaces the Mods button): browse and search Modrinth with filters,
  add, remove and pin mods, see what is installed or waiting, and install the changes (with a backup first when
  a mod is removed). Mod pictures are fetched through the Panel, so browsers don't contact Modrinth.
- 2026-11-13: Mods page: a Modpack tab (pick a pack, change its version, remove it) and a mod loader dialog. The
  mod settings and buttons are gone from Game Settings (the egg hides them). An install that removes a mod or
  changes the modpack or loader backs up first, also when started with Reinstall in Settings.
- 2026-11-13: Console: the power buttons come back by themselves when an install finishes (the page looked
  stuck on "installing" until a reload)
- 2026-11-13: Console: the Minecraft start command (its start script packed as base64) shows as one short
  "starting the server" line instead of a wall of text
- 2026-11-13: Minecraft servers move to the Java image their Minecraft version needs after each install
- 2026-11-14: Mods page and Reinstall: a change to an older Minecraft version says the world is kept in its own folder
  and the server starts a new one (worlds can't go back; the egg's installer moves it)
- 2026-11-25: Mods page for Don't Starve Together servers: browse and search the game's Steam Workshop, add and
  remove mods, follow a Workshop collection, see what waits for a restart and restart from the page. Steam's
  search needs an API key LoomNode doesn't have, so the page reads the public Workshop page; pictures are
  fetched through the Panel, so browsers don't contact Steam.
- 2026-12-04: Opening the Panel no longer sends a browser to another site. The file editor (Monaco 0.49.0) and
  the API docs viewer (Stoplight Elements 8.3.4) are served from `public/vendor/`, the published packages
  unchanged, with their licences beside them; before, they loaded from cdnjs and unpkg. Avatars have a new
  choice, `initials`, drawn by the Panel, and it is the default in place of Gravatar.
- 2026-12-10: Backup downloads: admins only on the client API too. The 2026-10-11 change covered the Backups
  page; the API call behind it still handed out the link.
- 2026-12-11: The server's own picture (the tile at the top left of every server page) no longer comes from
  ui-avatars.com. A server without an icon, and an egg without one, had none, so Filament asked that site for
  one: the first letter of the server's name, and the visitor's address, went there. The 12-04 change had only
  covered users' avatars. Every panel now has a default avatar the Panel draws itself (`initials` picture,
  also behind `defaultAvatarProvider`).
- 2026-12-11: DST Mods page: a collection made on the game's own Workshop page can be used on the Collection tab,
  and is no longer taken for a mod by "Add by link or ID". Steam's lookup by ID doesn't mark such a collection
  (no file type, the game as creator, no file), so it was refused as "not a collection" (3 of the 4 most
  popular ones); it is now asked of Steam's collection call, which answers only for a collection.
- 2026-12-18: Free trial (tag `loomnode-1.0.0.2`). A server the billing app has marked as running only on free sats
  (`servers.free_trial`, set through `PATCH /api/application/servers/{id}/free-trial`, read back as `free_trial` in
  the server's attributes) takes no files in until something has been paid into it: no signed upload URL, no pull
  from a link, writes only as plain text (valid UTF-8, no NUL byte, at most 1 MiB, so config files can still be
  edited), and SFTP is download-only. Each refusal says one line (`server/file.free_trial_uploads`). Downloads,
  renames, copies, deletes, archives, the console, power, startup, backups and looking through the Mods pages are as
  before, root admins are not held to it, and a server that isn't marked is never touched
  (`Server::isFreeTrial()` is the only condition, in `FreeTrialUploadGuard`). The column defaults to false, so the
  code from before it ignores it. A free server is also unmodded: a change to a mod variable
  (`FreeTrialUploadGuard::MOD_VARIABLES`: the Minecraft pack/mod/loader settings, DST's mod list/collection/options
  and `DST_MODS_OWN`, ARK's `MOD_ID`) is refused with a second line (`server/file.free_trial_mods`) on the Mods and
  DST Mods pages (at their one write each, plus Install changes and Update modpack), the Startup page and the
  client API's startup variable route; a value that is already there passes, so a page that re-sends every value
  keeps working. Same lifting rule and the same root admin exemption.
- 2026-12-18: Mods page for Minecraft servers (tag `loomnode-1.0.0.3`): easier search and pasted lists. Every pasted
  line gets a reason; add-ons for mods that can't run here say so; the best-known mods named like a search come
  first, and a mod searched for by its own name is found; the list of changes waiting for an install names the
  first 10 by title, and Undo all takes the waiting changes back. Tests for what a free server is refused here.
- 2026-12-19: Free servers: the buttons look locked (tag `loomnode-1.0.0.4`). On a free server the upload buttons on
  the Files page and the Add buttons on the Mods and DST Mods pages (and the DST link buttons) are grey and faint,
  with the reason as a tooltip, and one line above the file list says that uploads and mods unlock after any
  payment. A click still gets the same refusal as before; what is refused did not change, and a paid server looks
  as it did.
- 2026-12-21: Free servers: the Mod loader button on the Minecraft Mods page looks locked the same way (tag
  `loomnode-1.0.0.5`). A click still opens its dialog, and saving a changed loader or version is refused with the
  same line as before; saving what is already set passes.

Two of the early changes were reverted before Pelican v1.0.0-rc.2 was merged, because upstream had
replaced them: the PostgreSQL fix by Pelican's own (#2592), and the America/Chicago schedule change by
Pelican's schedule timezone code (#2626), with LoomNode's America/Chicago default added back on
2026-10-24 (above). The 2026-09-20 Wings fix was picked early from upstream (#2576) and is identical to it.

Questions: support@loomnode.cloud
