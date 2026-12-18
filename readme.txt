=== Action Editor ===
Contributors: actioneditor
Tags: video editor, video, media library, captions, image editor
Requires at least: 6.6
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.2.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Edit videos, images and audio from your Media Library in Action Editor, save projects on your site, and share them with other users by role.

== Description ==

Action Editor is a video editor that runs in the browser. This plugin connects it to your WordPress site:

* **Your Media Library is the editor's storage.** Open any video, image or audio file in the editor, and the files you export are saved back to the Media Library.
* **Projects are saved on your site.** Each project belongs to the user who made it and keeps a history of saved versions.
* **Share projects by person or by role.** Give a person, or everyone with a role, view or edit access. Administrators decide which roles may use the editor, save files and share.
* **No account needed to edit.** Editing happens in the browser. Cloud work (for example transcription on Action Editor's servers) needs the site to be connected to an Action Editor account, under Settings → Action Editor.
* **You choose who pays for cloud work.** The site's account for everyone (with a monthly credit allowance per role), the site's account with the option for users to link their own, or each user's own account.

In wp-admin the editor opens in its own window (Media → Action Editor, or "Edit in Action Editor" under a file in the Media Library). On a public page, the `[action_editor]` shortcode shows the editor to signed-in users who may use it. The page itself holds no session: the editor's address is fetched for the signed-in user when the page loads, so a page cache cannot hand one person's session to another.

= Capabilities =

The plugin adds these capabilities, so role editor plugins list them too:

* `actioneditor_use` – open the editor and save projects
* `actioneditor_use_cloud` – cloud work on the site's Action Editor account, and signed file links for cloud work
* `actioneditor_upload` – save files to the Media Library (the role also needs Upload Files)
* `actioneditor_share` – share own projects
* `actioneditor_manage_shared` – open, edit, share and delete every project
* `actioneditor_publish` – publish (later release)
* `actioneditor_manage` – change the plugin's settings

On activation administrators get all of them; editors and authors get use, upload and share; contributors get use; subscribers get none. Change this under Settings → Action Editor.

== External services ==

This plugin works with Action Editor, a service run by Action Editor at https://www.actioneditor.com/.

**Before the site is connected**, the plugin makes no request to actioneditor.com from your server. The editor is a web page that opens in the user's browser:

* **When a signed-in user clicks "Edit in Action Editor", "Open" or "New video"** (or views a page with the `[action_editor]` shortcode), their browser opens `https://www.actioneditor.com/host/editor`. The address carries, after `#` (so it is not sent to actioneditor.com's servers): this site's REST address, a random session token valid for one hour, the id of the file or project being opened, and the site name.
* **While the editor is open**, the editor page in the user's browser calls this site's REST routes (`/wp-json/action-editor/v1/…`) with that token to list and read Media Library files, read and save projects and upload exports. These requests go from the browser to your site; files and projects are not stored on actioneditor.com.

**Connecting the site** (Settings → Action Editor → "Connect to Action Editor") is your consent to the following. Only a user with the `actioneditor_manage` capability can do it, and only by pressing that button:

* Your server registers the site with Action Editor (`POST /api/oauth/register`: the site's name and address, and the address Action Editor sends you back to), your browser goes to actioneditor.com to approve, and your server then exchanges the approval for a sign-in (`/api/oauth/token`).
* Your server sends Action Editor (`POST /api/hosts/connections`): the site's address, the site's name, a public signing key made for the site, the account mode, whether the site pays for cloud work, and the names of roles that have a monthly credit allowance with those numbers. The same is sent again when you change the account mode, whether the site pays, or the allowances, or press "Rotate key". The secret half of the key stays on your site and is never sent.
* "Check connection" renews the sign-in (`/api/oauth/token`). "Disconnect" tells Action Editor (`DELETE /api/hosts/connections`), revokes the sign-in (`/api/oauth/revoke`) and deletes the key and sign-in from your site.

**After the site is connected**, when a user opens the editor the address also carries a launch note signed with the site's key, valid for two minutes: the WordPress user id, the user's role, the names of the plugin capabilities they have, and the tier (free, site account or own account). When a user chooses to use their own Action Editor account, the editor receives a link note with the same fields plus their display name. Cloud work can ask for a signed address for one Media Library file (valid for 30 minutes), which an Action Editor server uses to read that file.

Nothing is sent to actioneditor.com for visitors who are not signed in. The plugin collects no analytics.

Action Editor terms of service: https://www.actioneditor.com/terms
Action Editor privacy policy: https://www.actioneditor.com/privacy

== Installation ==

1. Install and activate the plugin.
2. Go to Settings → Action Editor to choose which roles may use the editor.
3. Optional: press "Connect to Action Editor" there to allow cloud work, choose the account mode, and set each role's monthly cloud credits.
4. Open Media → Action Editor, or choose "Edit in Action Editor" under a file in the Media Library.

== Frequently Asked Questions ==

= Does the editor appear inside wp-admin? =

No. In wp-admin the editor always opens in its own browser window. Allow pop-ups for your site if the browser blocks it.

= Where are my projects stored? =

On your site, as a private post type (`ae_project`) that has no public pages. Revisions are kept (20 per project by default; filter `actioneditor_project_revisions`).

= Who can see a project? =

Its owner, the people and roles it is shared with, and users with the `actioneditor_manage_shared` capability.

= What does connecting to Action Editor do? =

It lets users with the Cloud work capability run cloud work. The site keeps a signing key; Action Editor holds only its public half, so it can tell that a user really is who the site says. Disconnecting, or deleting the plugin, deletes the key from the site.

= Does the plugin work with VideoPress? =

Public VideoPress videos open in the editor from VideoPress's own servers. Private VideoPress videos cannot be read by the editor; make them public or upload the file to the Media Library.

= What happens when I delete the plugin? =

The plugin's capabilities and the connection to Action Editor (signing key, sign-in, site id) are removed. Action Editor is not told; press Disconnect first to tell it. If "Delete projects, shares and settings" is ticked in Settings → Action Editor, projects and settings are deleted too. Media Library files are never deleted.

== Changelog ==

= 0.2.1 =
* The readme links to the live Action Editor terms of service and privacy policy.

= 0.2.0 =
* Connect the site to Action Editor (OAuth, a site signing key), with Check connection, Rotate key and Disconnect.
* Signed launch and link notes for cloud work; account modes and per-role monthly cloud credits.
* Signed, short-lived file links for cloud work.
* The shortcode fetches the editor's address when the page loads instead of printing a session into the page.
* VideoPress videos open from VideoPress; their poster images are no longer listed.

= 0.1.0 =
* Projects saved on the site, with revisions.
* Sharing projects with users and roles, as viewer or editor.
* Capabilities and a role access table in Settings → Action Editor.
* Media Library search, type filter and paging for the editor's file picker.

= 0.0.1 =
* First test build.
