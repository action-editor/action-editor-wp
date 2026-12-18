<?php
/**
 * Plugin Name:       Action Editor
 * Plugin URI:        https://www.actioneditor.com/
 * Description:       Edit videos, images and audio from your Media Library in Action Editor, save projects on your site and share them with other users by role.
 * Version:           0.2.1
 * Requires at least: 6.6
 * Requires PHP:      7.4
 * Author:            Action Editor
 * Author URI:        https://www.actioneditor.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       action-editor
 *
 * @package ActionEditor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ACTIONEDITOR_VERSION', '0.2.1' );
define( 'ACTIONEDITOR_FILE', __FILE__ );
define( 'ACTIONEDITOR_DIR', plugin_dir_path( __FILE__ ) );
define( 'ACTIONEDITOR_REST_NS', 'action-editor/v1' );
define( 'ACTIONEDITOR_SESSION_TTL', HOUR_IN_SECONDS );
/** Header the editor sends its session token in. Authorization is stripped by some Apache/CGI setups. */
define( 'ACTIONEDITOR_TOKEN_HEADER', 'X-ActionEditor-Token' );
define( 'ACTIONEDITOR_PROJECT_TYPE', 'ae_project' );

require_once ACTIONEDITOR_DIR . 'includes/capabilities.php';
require_once ACTIONEDITOR_DIR . 'includes/settings.php';
require_once ACTIONEDITOR_DIR . 'includes/sessions.php';
require_once ACTIONEDITOR_DIR . 'includes/connect.php';
require_once ACTIONEDITOR_DIR . 'includes/tokens.php';
require_once ACTIONEDITOR_DIR . 'includes/media.php';
require_once ACTIONEDITOR_DIR . 'includes/projects.php';
require_once ACTIONEDITOR_DIR . 'includes/rest-media.php';
require_once ACTIONEDITOR_DIR . 'includes/rest-projects.php';
require_once ACTIONEDITOR_DIR . 'includes/admin.php';
require_once ACTIONEDITOR_DIR . 'includes/shortcode.php';

register_activation_hook( __FILE__, 'actioneditor_activate' );

/**
 * Activation: give roles their default capabilities the first time only, so
 * what an admin changed later survives a deactivate/activate cycle.
 */
function actioneditor_activate() {
	actioneditor_maybe_grant_default_caps();
	actioneditor_register_project_type();
}
