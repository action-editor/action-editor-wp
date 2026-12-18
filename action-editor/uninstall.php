<?php
/**
 * Runs when the plugin is deleted from Plugins. On every site of a network
 * (each with its own settings): capabilities and the connection to Action
 * Editor (signing key, sign-in, site id) are always removed; projects, shares,
 * settings and leftovers only when that site's admin ticked "Delete projects,
 * shares and settings" in Settings → Action Editor. Media Library files are
 * never deleted. Action Editor is not told; Disconnect first to tell it.
 *
 * @package ActionEditor
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/includes/capabilities.php';

/** Removes the plugin's data from the current site. */
function actioneditor_uninstall_site() {
	actioneditor_remove_all_caps();

	foreach ( array( 'actioneditor_site_secret_key', 'actioneditor_site_id', 'actioneditor_connection', 'actioneditor_oauth_tokens', 'actioneditor_pending_key', 'actioneditor_refresh_lock' ) as $option ) {
		delete_option( $option );
	}

	$settings = get_option( 'actioneditor_settings', array() );
	if ( empty( $settings['remove_data'] ) ) {
		return;
	}

	// Projects (and with them their revisions and meta).
	$projects = get_posts(
		array(
			'post_type'      => 'ae_project',
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'fields'         => 'ids',
		)
	);
	foreach ( $projects as $project ) {
		wp_delete_post( $project, true );
	}

	// The plugin's notes on Media Library files; the files stay.
	foreach ( array( '_actioneditor_export', '_actioneditor_source', '_actioneditor_project' ) as $key ) {
		delete_post_meta_by_key( $key );
	}

	delete_option( 'actioneditor_settings' );
	delete_option( 'actioneditor_role_credits' );

	// Sessions, notices and uploads in progress (they expire by themselves within a day).
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time cleanup of our own transients; there is no API to list transients.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_actioneditor_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_actioneditor_' ) . '%'
		)
	);

	// Parts of unfinished uploads.
	$uploads = wp_upload_dir();
	$tmp     = trailingslashit( $uploads['basedir'] ) . 'actioneditor-tmp';
	if ( is_dir( $tmp ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if ( WP_Filesystem() ) {
			global $wp_filesystem;
			$wp_filesystem->rmdir( $tmp, true );
		}
	}
}

if ( is_multisite() && ! wp_is_large_network() ) {
	$actioneditor_offset = 0;
	do {
		$actioneditor_sites = get_sites(
			array(
				'fields' => 'ids',
				'number' => 100,
				'offset' => $actioneditor_offset,
			)
		);
		foreach ( $actioneditor_sites as $actioneditor_site ) {
			switch_to_blog( $actioneditor_site );
			actioneditor_uninstall_site();
			restore_current_blog();
		}
		$actioneditor_offset += 100;
	} while ( count( $actioneditor_sites ) === 100 );
} else {
	// One site, or a network too large to walk here: the current site only.
	actioneditor_uninstall_site();
}
