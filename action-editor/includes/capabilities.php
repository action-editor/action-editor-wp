<?php
/**
 * Capabilities and their role defaults.
 *
 * @package ActionEditor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Bumped when a release adds a capability that existing sites should receive. */
define( 'ACTIONEDITOR_CAPS_VERSION', '1' );

/**
 * Every capability the plugin adds.
 *
 * @return string[]
 */
function actioneditor_capability_names() {
	return array(
		'actioneditor_use',
		'actioneditor_use_cloud',
		'actioneditor_upload',
		'actioneditor_share',
		'actioneditor_manage_shared',
		'actioneditor_publish',
		'actioneditor_manage',
	);
}

/**
 * Labels for the settings screen. Only call after init (translations).
 *
 * @return array<string,string>
 */
function actioneditor_capability_labels() {
	return array(
		'actioneditor_use'           => __( 'Use the editor', 'action-editor' ),
		'actioneditor_use_cloud'     => __( 'Cloud work', 'action-editor' ),
		'actioneditor_upload'        => __( 'Save files', 'action-editor' ),
		'actioneditor_share'         => __( 'Share own projects', 'action-editor' ),
		'actioneditor_manage_shared' => __( 'Manage all projects', 'action-editor' ),
		'actioneditor_publish'       => __( 'Publish', 'action-editor' ),
		'actioneditor_manage'        => __( 'Settings', 'action-editor' ),
	);
}

/**
 * Role defaults on first activation.
 *
 * @return array<string,string[]>
 */
function actioneditor_default_role_caps() {
	$author = array( 'actioneditor_use', 'actioneditor_upload', 'actioneditor_share' );
	return array(
		'administrator' => actioneditor_capability_names(),
		'editor'        => $author,
		'author'        => $author,
		'contributor'   => array( 'actioneditor_use' ),
		'subscriber'    => array(),
	);
}

/**
 * Grants the defaults once per site. Runs on activation and on init, because a
 * plugin activated before this code existed (or by a tool that skips hooks)
 * would otherwise have no capabilities anywhere.
 */
function actioneditor_maybe_grant_default_caps() {
	if ( get_option( 'actioneditor_caps_version' ) === ACTIONEDITOR_CAPS_VERSION ) {
		return;
	}
	foreach ( actioneditor_default_role_caps() as $role_name => $caps ) {
		$role = get_role( $role_name );
		if ( ! $role ) {
			continue;
		}
		foreach ( $caps as $cap ) {
			$role->add_cap( $cap );
		}
	}
	update_option( 'actioneditor_caps_version', ACTIONEDITOR_CAPS_VERSION, false );
}
add_action( 'init', 'actioneditor_maybe_grant_default_caps', 5 );

/** Takes every plugin capability off every role and every user that was given one directly. */
function actioneditor_remove_all_caps() {
	$names = actioneditor_capability_names();
	foreach ( wp_roles()->role_objects as $role ) {
		foreach ( $names as $cap ) {
			if ( $role->has_cap( $cap ) ) {
				$role->remove_cap( $cap );
			}
		}
	}
	delete_option( 'actioneditor_caps_version' );
}

/** The current user's capabilities as the editor sees them. */
function actioneditor_capability_snapshot() {
	return array(
		'cloud'   => current_user_can( 'actioneditor_use_cloud' ),
		'upload'  => current_user_can( 'actioneditor_upload' ) && current_user_can( 'upload_files' ),
		'share'   => current_user_can( 'actioneditor_share' ),
		'publish' => current_user_can( 'actioneditor_publish' ),
	);
}
