# Action Editor for WordPress

A WordPress plugin that connects [Action Editor](https://www.actioneditor.com/), a video editor that runs in the browser, to your site.

- **Your Media Library is the editor's storage.** Open any video, image or audio file in the editor; what you export is saved back to the Media Library.
- **Projects are saved on your site**, with a history of saved versions, and can be shared by person or by role.
- **No account needed to edit.** Editing happens in the browser. Cloud work (for example transcription) needs the site connected to an Action Editor account under Settings → Action Editor.
- **No other plugin required.** No Jetpack, no multisite.

In wp-admin the editor opens in its own window (Media → Action Editor, or "Edit in Action Editor" under a file). On a public page, the `[action_editor]` shortcode shows the editor to signed-in users who may use it.

The plugin itself is in [`action-editor/`](action-editor/); its [`readme.txt`](action-editor/readme.txt) covers capabilities, what is sent to Action Editor and when, and uninstalling.

## Install

Copy the `action-editor` folder into `wp-content/plugins/` (or zip it and upload it under Plugins → Add New → Upload Plugin), then activate it. Requires WordPress 6.6+ and PHP 7.4+.

## Local test site

`./start.sh` runs a throwaway WordPress on http://127.0.0.1:9400 with [WordPress Playground](https://wordpress.github.io/wordpress-playground/) (needs only Node). The site is rebuilt from `blueprint.json` on every start: the plugin is mounted from `action-editor/`, and sample media from `fixtures/` (FFmpeg test patterns) is added to the Media Library. The blueprint signs you in as `admin` (password `password`) and adds `subscriber`, `author` and `editor` users with the password `password`. These are local test accounts only.

The editor is expected at https://www.actioneditor.com. To use a local copy of the app, set `ACTIONEDITOR_ORIGIN` in `blueprint.json` (for example to `http://localhost:3000`).

A local site connects as "not verified": Action Editor cannot reach `127.0.0.1` to check the site's address. Editing, saving and exporting work; linking users' own accounts needs a public https site.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
