# Action Editor for WordPress

A WordPress plugin that connects [Action Editor](https://www.actioneditor.com/), a video editor that runs in the browser, to your site.

- **Your Media Library is the editor's storage.** Open any video, image or audio file in the editor; what you export is saved back to the Media Library.
- **Projects are saved on your site**, with a history of saved versions, and can be shared by person or by role.
- **No account needed to edit.** Editing happens in the browser. Cloud work (for example transcription) needs the site connected to an Action Editor account under Settings → Action Editor.
- **No other plugin required.** No Jetpack, no multisite.

In wp-admin the editor opens in its own window (Media → Action Editor, or "Edit in Action Editor" under a file). On a public page, the `[action_editor]` shortcode shows the editor to signed-in users who may use it.

The plugin's files are at the top of this repository; [`readme.txt`](readme.txt) covers capabilities, what is sent to Action Editor and when, and uninstalling.

## Install

Requires WordPress 6.6+ and PHP 7.4+.

1. Download `action-editor.zip` from the [latest release](https://github.com/action-editor/action-editor-wp/releases/latest).
2. In wp-admin, go to Plugins → Add New Plugin → Upload Plugin, choose the zip, and press Install Now.
3. Activate it. The editor is under Media → Action Editor, and the settings under Settings → Action Editor.

GitHub's own "Download ZIP" of the code installs the same way (the plugin folder is then named `action-editor-wp-main`). Both zips hold only the plugin: the development files below are left out by [`.gitattributes`](.gitattributes).

## Local test site

`./start.sh` runs a throwaway WordPress on http://127.0.0.1:9400 with [WordPress Playground](https://wordpress.github.io/wordpress-playground/) (needs only Node). The site is rebuilt from `blueprint.json` on every start: this folder is mounted as the plugin, and sample media from `fixtures/` (FFmpeg test patterns) is added to the Media Library. The blueprint signs you in as `admin` (password `password`) and adds `subscriber`, `author` and `editor` users with the password `password`. These are local test accounts only.

The editor is expected at https://www.actioneditor.com. To use a local copy of the app, set `ACTIONEDITOR_ORIGIN` in `blueprint.json` (for example to `http://localhost:3000`).

A local site connects as "not verified": Action Editor cannot reach `127.0.0.1` to check the site's address. Editing, saving and exporting work; linking users' own accounts needs a public https site.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).

## Making a release

Set the version in `action-editor.php` (`Version:`) and `readme.txt` (`Stable tag:`), commit, then:

```sh
git tag v0.2.0 && git push origin main v0.2.0
git archive --prefix=action-editor/ -o action-editor.zip v0.2.0
```

and attach `action-editor.zip` to a GitHub release for the tag. The zip unpacks to an `action-editor` folder.
