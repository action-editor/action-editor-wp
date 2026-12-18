<?php
/**
 * Public pages: [action_editor] frames the editor for a signed-in user who may
 * use it. The page itself carries no session token; assets/frame.js asks for one. (Visitors come in a later release; the setting is stored already.)
 *
 * @package ActionEditor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_shortcode( 'action_editor', 'actioneditor_shortcode' );

/**
 * [action_editor attachment="" project="" height="720"].
 *
 * @param array|string $atts Attributes.
 */
function actioneditor_shortcode( $atts ) {
	$atts = shortcode_atts(
		array(
			'attachment' => 0,
			'project'    => 0,
			'height'     => '720',
		),
		$atts,
		'action_editor'
	);
	if ( ! is_user_logged_in() ) {
		return '<p>' . esc_html__( 'Sign in to use the editor.', 'action-editor' ) . '</p>';
	}
	if ( ! current_user_can( 'actioneditor_use' ) ) {
		return '<p>' . esc_html__( 'Your account does not have access to the editor on this site.', 'action-editor' ) . '</p>';
	}
	$attachment = absint( $atts['attachment'] );
	if ( $attachment && 'attachment' !== get_post_type( $attachment ) ) {
		$attachment = 0;
	}
	$project = absint( $atts['project'] );
	if ( $project && ! current_user_can( 'read_post', $project ) ) {
		$project = 0;
	}
	// No session token in the page: a page cache could hand one person's page to another. The
	// script asks the site for a launch address (cookie + REST nonce) and sets the frame's src.
	wp_enqueue_script( 'action-editor-frame', plugin_dir_url( ACTIONEDITOR_FILE ) . 'assets/frame.js', array( 'wp-api-fetch', 'wp-i18n' ), ACTIONEDITOR_VERSION, true );
	wp_set_script_translations( 'action-editor-frame', 'action-editor' );
	wp_add_inline_script( 'action-editor-frame', 'window.actionEditorFrame = ' . wp_json_encode( array( 'namespace' => ACTIONEDITOR_REST_NS ) ) . ';', 'before' );
	return sprintf(
		'<div class="actioneditor-frame" data-attachment="%d" data-project="%d" data-height="%d" data-title="%s" style="width:100%%;min-height:%dpx"><p class="actioneditor-frame-status">%s</p></div>',
		$attachment,
		$project,
		absint( $atts['height'] ),
		esc_attr__( 'Action Editor', 'action-editor' ),
		absint( $atts['height'] ),
		esc_html__( 'Loading the editor…', 'action-editor' )
	);
}
