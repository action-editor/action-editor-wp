#!/bin/sh
# Local WordPress for the plugin: WordPress Playground (PHP in WebAssembly, SQLite), nothing to install but Node.
# The site is rebuilt from blueprint.json on every start; nothing in it persists.
#   ./start.sh            WordPress latest on http://127.0.0.1:9400
#   WP=6.6 ./start.sh     another WordPress version
#   WORKERS=1 ./start.sh  PHP worker count (Playground's default is min(6, cpus-1)); one worker
#                         serializes every request, so a slow outbound call stalls wp-admin pages
# The editor is expected on https://www.actioneditor.com; for a local app set ACTIONEDITOR_ORIGIN in blueprint.json to http://localhost:3000.
#
# Admin sign-in: the admin is user "admin", password "password" (set by the blueprint on every start).
# The blueprint's mu-plugin playground-admin-autologin.php signs in as admin on wp-admin and wp-login.php
# whenever nobody is signed in, also when Playground's own auto-login (below) skips because the browser
# kept its cookie from an earlier run. A POST to wp-login.php (signing in as another user) is left alone.
#
# Auto-login (--login): Playground signs in as admin on any request without the cookie
# playground_auto_login_already_happened, including a POST to wp-login.php. Scripts that sign in as
# another user must send that cookie (value 1). REST calls are exempted by the mu-plugin blueprint.json writes.
here="$(cd "$(dirname "$0")" && pwd)"
exec npx -y @wp-playground/cli@latest server \
	--port "${PORT:-9400}" \
	--wp "${WP:-latest}" \
	${WORKERS:+--workers "$WORKERS"} \
	--login \
	--mount="$here/action-editor:/wordpress/wp-content/plugins/action-editor" \
	--mount="$here/fixtures:/fixtures" \
	--blueprint="$here/blueprint.json"
