<?php
/**
 * Settings → Action Editor.
 *
 * @package ActionEditor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ACTIONEDITOR_OPTION', 'actioneditor_settings' );

/**
 * Stored settings merged over the defaults.
 *
 * @return array{account_mode:string,site_billing:bool,visitor_access:bool,max_upload_mb:int,remove_data:bool}
 */
function actioneditor_settings() {
	$defaults = array(
		// Which Action Editor account cloud work runs on once connected: site, site_optional or own.
		'account_mode'   => 'site',
		// Whether cloud work may run on the site owner's Action Editor plan. Off by default.
		'site_billing'   => false,
		// Stored for the visitor editor; nothing acts on it yet.
		'visitor_access' => false,
		// 0 = only the site's own limits.
		'max_upload_mb'  => 2048,
		'remove_data'    => false,
	);
	$stored = get_option( ACTIONEDITOR_OPTION, array() );
	return array_merge( $defaults, is_array( $stored ) ? $stored : array() );
}

/**
 * Account modes, value => label.
 *
 * @return array<string,string>
 */
function actioneditor_account_modes() {
	return array(
		'site'          => __( 'Site account for everyone', 'action-editor' ),
		'site_optional' => __( 'Site account, users may link their own', 'action-editor' ),
		'own'           => __( 'Each user links their own account', 'action-editor' ),
	);
}

/**
 * Sanitize callback for the settings option.
 *
 * @param mixed $input Submitted values.
 * @return array
 */
function actioneditor_sanitize_settings( $input ) {
	$input = is_array( $input ) ? $input : array();
	$modes = actioneditor_account_modes();
	$mode  = isset( $input['account_mode'] ) ? sanitize_key( $input['account_mode'] ) : 'site';
	return array(
		'account_mode'   => isset( $modes[ $mode ] ) ? $mode : 'site',
		'site_billing'   => ! empty( $input['site_billing'] ),
		'visitor_access' => ! empty( $input['visitor_access'] ),
		'max_upload_mb'  => isset( $input['max_upload_mb'] ) ? min( 1048576, absint( $input['max_upload_mb'] ) ) : 2048,
		'remove_data'    => ! empty( $input['remove_data'] ),
	);
}

add_action( 'admin_init', 'actioneditor_register_settings' );

/** Settings API registration. */
function actioneditor_register_settings() {
	register_setting(
		'actioneditor',
		ACTIONEDITOR_OPTION,
		array(
			'type'              => 'array',
			'sanitize_callback' => 'actioneditor_sanitize_settings',
			'default'           => array(),
		)
	);

	add_settings_section( 'actioneditor_main', __( 'General', 'action-editor' ), '__return_false', 'actioneditor' );

	add_settings_field( 'actioneditor_account_mode', __( 'Accounts', 'action-editor' ), 'actioneditor_field_account_mode', 'actioneditor', 'actioneditor_main', array( 'label_for' => 'actioneditor_account_mode' ) );
	add_settings_field( 'actioneditor_site_billing', __( 'Site pays', 'action-editor' ), 'actioneditor_field_site_billing', 'actioneditor', 'actioneditor_main' );
	add_settings_field( 'actioneditor_visitor_access', __( 'Visitors', 'action-editor' ), 'actioneditor_field_visitor_access', 'actioneditor', 'actioneditor_main' );
	add_settings_field( 'actioneditor_max_upload_mb', __( 'Largest file the editor may save', 'action-editor' ), 'actioneditor_field_max_upload', 'actioneditor', 'actioneditor_main', array( 'label_for' => 'actioneditor_max_upload_mb' ) );
	add_settings_field( 'actioneditor_remove_data', __( 'On uninstall', 'action-editor' ), 'actioneditor_field_remove_data', 'actioneditor', 'actioneditor_main' );
}

/** Users with actioneditor_manage may save this option group (options.php asks for manage_options otherwise). */
add_filter(
	'option_page_capability_actioneditor',
	function () {
		return 'actioneditor_manage';
	}
);

/** Account mode select. */
function actioneditor_field_account_mode() {
	$settings = actioneditor_settings();
	echo '<select id="actioneditor_account_mode" name="' . esc_attr( ACTIONEDITOR_OPTION ) . '[account_mode]">';
	foreach ( actioneditor_account_modes() as $value => $label ) {
		printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $settings['account_mode'], $value, false ), esc_html( $label ) );
	}
	echo '</select>';
	echo '<p class="description">' . esc_html__( 'Applies to cloud work once this site is connected to Action Editor. Editing in the browser needs no account.', 'action-editor' ) . '</p>';
}

/** Site billing checkbox. */
function actioneditor_field_site_billing() {
	$settings = actioneditor_settings();
	printf(
		'<label><input type="checkbox" name="%s[site_billing]" value="1"%s> %s</label>',
		esc_attr( ACTIONEDITOR_OPTION ),
		checked( ! empty( $settings['site_billing'] ), true, false ),
		esc_html__( 'Let users run cloud work on the Action Editor plan of the account that connected this site', 'action-editor' )
	);
	echo '<p class="description">' . esc_html__( 'Off: users edit for free in the browser, or use their own linked Action Editor account where the account setting allows it. Each role\'s monthly credits below apply only while this is on.', 'action-editor' ) . '</p>';
}

/** Visitor access checkbox. */
function actioneditor_field_visitor_access() {
	$settings = actioneditor_settings();
	printf(
		'<label><input type="checkbox" name="%s[visitor_access]" value="1"%s> %s</label>',
		esc_attr( ACTIONEDITOR_OPTION ),
		checked( $settings['visitor_access'], true, false ),
		esc_html__( 'Let visitors who are not signed in use the editor on public pages', 'action-editor' )
	);
	echo '<p class="description">' . esc_html__( 'Off by default. Until it is on, nothing on a public page contacts Action Editor for a visitor.', 'action-editor' ) . '</p>';
}

/** Max upload size. */
function actioneditor_field_max_upload() {
	$settings = actioneditor_settings();
	printf(
		'<input type="number" min="0" step="1" class="small-text" id="actioneditor_max_upload_mb" name="%s[max_upload_mb]" value="%d"> %s',
		esc_attr( ACTIONEDITOR_OPTION ),
		(int) $settings['max_upload_mb'],
		esc_html__( 'MB', 'action-editor' )
	);
	echo '<p class="description">' . esc_html__( 'The editor sends files in parts, so this can be larger than the site\'s own upload limit. 0 means no limit beyond the site\'s storage.', 'action-editor' ) . '</p>';
}

/** Remove data checkbox. */
function actioneditor_field_remove_data() {
	$settings = actioneditor_settings();
	printf(
		'<label><input type="checkbox" name="%s[remove_data]" value="1"%s> %s</label>',
		esc_attr( ACTIONEDITOR_OPTION ),
		checked( $settings['remove_data'], true, false ),
		esc_html__( 'Delete projects, shares and settings when the plugin is deleted', 'action-editor' )
	);
	echo '<p class="description">' . esc_html__( 'Files in the Media Library are never deleted. Capabilities are always removed.', 'action-editor' ) . '</p>';
}

add_action( 'admin_menu', 'actioneditor_settings_menu' );

/** Adds Settings → Action Editor. */
function actioneditor_settings_menu() {
	add_options_page(
		__( 'Action Editor', 'action-editor' ),
		__( 'Action Editor', 'action-editor' ),
		'actioneditor_manage',
		'actioneditor-settings',
		'actioneditor_render_settings_page'
	);
}

/** Settings screen. */
function actioneditor_render_settings_page() {
	if ( ! current_user_can( 'actioneditor_manage' ) ) {
		return;
	}
	$labels  = actioneditor_capability_labels();
	$roles   = wp_roles();
	$credits = actioneditor_role_credits();
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Action Editor', 'action-editor' ); ?></h1>
		<?php
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only, set by our own redirect.
		if ( isset( $_GET['actioneditor-roles'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Role access saved.', 'action-editor' ) . '</p></div>';
		}
		?>
		<?php actioneditor_print_notices(); ?>
		<?php actioneditor_render_connection_panel(); ?>
		<form action="options.php" method="post">
			<?php
			settings_fields( 'actioneditor' );
			do_settings_sections( 'actioneditor' );
			submit_button();
			?>
		</form>

		<h2><?php esc_html_e( 'Role access', 'action-editor' ); ?></h2>
		<p><?php esc_html_e( 'What each role may do. These are ordinary WordPress capabilities, so role editor plugins show them too. Saving files to the Media Library also needs the role\'s own Upload Files capability.', 'action-editor' ); ?></p>
		<p><?php esc_html_e( 'Monthly cloud limit (optional): the most cloud credits each user in the role may use per month on the site\'s Action Editor account. Empty means no limit from this site: the account\'s own plan decides, and jobs wait their turn in the queue. 0 means none. Sent to Action Editor while the site is connected; it does not limit users working on their own linked account.', 'action-editor' ); ?></p>
		<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
			<input type="hidden" name="action" value="actioneditor_roles">
			<?php wp_nonce_field( 'actioneditor_roles' ); ?>
			<table class="widefat striped actioneditor-roles">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Role', 'action-editor' ); ?></th>
						<?php foreach ( $labels as $label ) : ?>
							<th scope="col"><?php echo esc_html( $label ); ?></th>
						<?php endforeach; ?>
						<th scope="col"><?php esc_html_e( 'Monthly cloud credits', 'action-editor' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $roles->role_objects as $role_name => $role ) : ?>
					<tr>
						<th scope="row"><?php echo esc_html( translate_user_role( $roles->role_names[ $role_name ] ) ); ?></th>
						<?php foreach ( $labels as $cap => $label ) : ?>
							<?php $locked = ( 'administrator' === $role_name && 'actioneditor_manage' === $cap ); ?>
							<td>
								<input type="checkbox"
									name="caps[<?php echo esc_attr( $role_name ); ?>][]"
									value="<?php echo esc_attr( $cap ); ?>"
									aria-label="<?php echo esc_attr( translate_user_role( $roles->role_names[ $role_name ] ) . ': ' . $label ); ?>"
									<?php checked( $role->has_cap( $cap ) || $locked ); ?>
									<?php disabled( $locked ); ?>>
							</td>
						<?php endforeach; ?>
						<td>
							<input type="number" min="0" max="<?php echo esc_attr( ACTIONEDITOR_MAX_CREDITS ); ?>" step="1" class="small-text"
								name="credits[<?php echo esc_attr( $role_name ); ?>]"
								value="<?php echo isset( $credits[ $role_name ] ) ? esc_attr( $credits[ $role_name ] ) : ''; ?>"
								aria-label="<?php echo esc_attr( translate_user_role( $roles->role_names[ $role_name ] ) . ': ' . __( 'Monthly cloud credits', 'action-editor' ) ); ?>">
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php submit_button( __( 'Save role access', 'action-editor' ) ); ?>
		</form>
	</div>
	<?php
}

add_action( 'admin_post_actioneditor_roles', 'actioneditor_save_roles' );

/** Saves the role access table. */
function actioneditor_save_roles() {
	if ( ! current_user_can( 'actioneditor_manage' ) ) {
		wp_die( esc_html__( 'You are not allowed to change Action Editor settings.', 'action-editor' ), 403 );
	}
	check_admin_referer( 'actioneditor_roles' );

	$names = actioneditor_capability_names();
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each key and value is checked against known roles and capabilities below.
	$submitted = isset( $_POST['caps'] ) && is_array( $_POST['caps'] ) ? wp_unslash( $_POST['caps'] ) : array();

	foreach ( wp_roles()->role_objects as $role_name => $role ) {
		$wanted = isset( $submitted[ $role_name ] ) && is_array( $submitted[ $role_name ] ) ? array_map( 'sanitize_key', $submitted[ $role_name ] ) : array();
		foreach ( $names as $cap ) {
			$on = in_array( $cap, $wanted, true );
			// Never lock every administrator out of this screen.
			if ( 'administrator' === $role_name && 'actioneditor_manage' === $cap ) {
				$on = true;
			}
			if ( $on && ! $role->has_cap( $cap ) ) {
				$role->add_cap( $cap );
			} elseif ( ! $on && $role->has_cap( $cap ) ) {
				$role->remove_cap( $cap );
			}
		}
	}

	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each key is checked against known roles and each value made a bounded integer below.
	$submitted_credits = isset( $_POST['credits'] ) && is_array( $_POST['credits'] ) ? wp_unslash( $_POST['credits'] ) : array();
	$credits           = array();
	foreach ( array_keys( wp_roles()->role_objects ) as $role_name ) {
		if ( isset( $submitted_credits[ $role_name ] ) && is_scalar( $submitted_credits[ $role_name ] ) && '' !== trim( (string) $submitted_credits[ $role_name ] ) ) {
			$credits[ $role_name ] = min( ACTIONEDITOR_MAX_CREDITS, absint( $submitted_credits[ $role_name ] ) );
		}
	}
	if ( actioneditor_role_credits() !== $credits ) {
		update_option( ACTIONEDITOR_OPT_CREDITS, $credits, false );
		if ( actioneditor_is_connected() ) {
			$outcome = actioneditor_sync_site();
			if ( is_wp_error( $outcome ) ) {
				actioneditor_add_notice( 'error', __( 'Saved here, but Action Editor has not received the new monthly credits yet:', 'action-editor' ) . ' ' . $outcome->get_error_message() );
			} else {
				actioneditor_add_notice( 'success', __( 'Action Editor received the new monthly credits.', 'action-editor' ) );
			}
		}
	}

	wp_safe_redirect( add_query_arg( 'actioneditor-roles', '1', admin_url( 'options-general.php?page=actioneditor-settings' ) ) );
	exit;
}
