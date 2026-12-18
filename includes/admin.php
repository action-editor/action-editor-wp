<?php
/**
 * wp-admin: Media → Action Editor, the "Edit in Action Editor" row action and
 * the share dialog. The editor itself always opens in its own window.
 *
 * @package ActionEditor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'admin_menu', 'actioneditor_media_menu' );

/** Adds Media → Action Editor. */
function actioneditor_media_menu() {
	add_media_page(
		__( 'Action Editor', 'action-editor' ),
		__( 'Action Editor', 'action-editor' ),
		'actioneditor_use',
		'action-editor',
		'actioneditor_render_admin_page'
	);
}

add_filter( 'media_row_actions', 'actioneditor_media_row_action', 10, 2 );

/**
 * "Edit in Action Editor" under each video, image and audio file.
 *
 * @param array   $actions Row actions.
 * @param WP_Post $post    Attachment.
 */
function actioneditor_media_row_action( $actions, $post ) {
	if ( current_user_can( 'actioneditor_use' ) && preg_match( '#^(video|image|audio)/#', $post->post_mime_type ) ) {
		$url                      = add_query_arg(
			array(
				'page'       => 'action-editor',
				'attachment' => $post->ID,
			),
			admin_url( 'upload.php' )
		);
		$actions['action-editor'] = sprintf( '<a href="%s">%s</a>', esc_url( $url ), esc_html__( 'Edit in Action Editor', 'action-editor' ) );
	}
	return $actions;
}

add_action( 'admin_enqueue_scripts', 'actioneditor_admin_assets' );

/**
 * Script and style for Media → Action Editor only.
 *
 * @param string $hook Screen hook.
 */
function actioneditor_admin_assets( $hook ) {
	if ( 'media_page_action-editor' !== $hook ) {
		return;
	}
	$url = plugin_dir_url( ACTIONEDITOR_FILE );
	wp_enqueue_style( 'action-editor-admin', $url . 'assets/admin.css', array(), ACTIONEDITOR_VERSION );
	wp_enqueue_script( 'action-editor-admin', $url . 'assets/admin.js', array( 'wp-api-fetch', 'wp-i18n' ), ACTIONEDITOR_VERSION, true );
	wp_set_script_translations( 'action-editor-admin', 'action-editor' );

	$roles = array();
	foreach ( wp_roles()->get_names() as $role => $name ) {
		$roles[] = array(
			'role' => $role,
			'name' => translate_user_role( $name ),
		);
	}
	wp_localize_script(
		'action-editor-admin',
		'actionEditorAdmin',
		array(
			'namespace' => ACTIONEDITOR_REST_NS,
			'origin'    => actioneditor_origin(),
			'roles'     => $roles,
			'canSearch' => current_user_can( 'actioneditor_share' ) || current_user_can( 'actioneditor_manage_shared' ),
		)
	);
}

/**
 * The user's recent exports.
 *
 * @return WP_Post[]
 */
function actioneditor_recent_exports() {
	return get_posts(
		array(
			'post_type'   => 'attachment',
			'post_status' => 'inherit',
			'author'      => get_current_user_id(),
			'numberposts' => 10,
			'meta_key'    => '_actioneditor_export', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- the user's own exports, ten at most.
			'orderby'     => 'date',
			'order'       => 'DESC',
		)
	);
}

/** Media → Action Editor. */
function actioneditor_render_admin_page() {
	if ( ! current_user_can( 'actioneditor_use' ) ) {
		return;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only selects which row is highlighted.
	$selected = isset( $_GET['attachment'] ) ? absint( $_GET['attachment'] ) : 0;
	$user_id  = get_current_user_id();
	$projects = actioneditor_list_projects( $user_id, 'both' );
	$exports  = actioneditor_recent_exports();
	$media    = array(
		'post_type'      => 'attachment',
		'post_status'    => 'inherit',
		'post_mime_type' => array( 'video', 'image', 'audio' ),
		'numberposts'    => 40,
		// VideoPress's poster images are not files to edit.
		'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one NOT EXISTS on an indexed key.
			array(
				'key'     => 'videopress_poster_image',
				'compare' => 'NOT EXISTS',
			),
		),
	);
	if ( ! current_user_can( 'edit_others_posts' ) ) {
		$media['author'] = $user_id;
	}
	$files       = get_posts( $media );
	$date_format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
	?>
	<div class="wrap actioneditor">
		<h1 class="wp-heading-inline"><?php esc_html_e( 'Action Editor', 'action-editor' ); ?></h1>
		<button type="button" class="page-title-action" data-actioneditor-open="0"><?php esc_html_e( 'New video', 'action-editor' ); ?></button>
		<hr class="wp-header-end">
		<p><?php esc_html_e( 'The editor opens in its own window. Projects are saved on this site, and what you export is saved to the Media Library.', 'action-editor' ); ?></p>
		<div id="actioneditor-status" class="notice inline" hidden><p></p></div>

		<h2><?php esc_html_e( 'Projects', 'action-editor' ); ?></h2>
		<table class="widefat striped">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Name', 'action-editor' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Owner', 'action-editor' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Your access', 'action-editor' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Saved', 'action-editor' ); ?></th>
					<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'action-editor' ); ?></span></th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( $projects as $project ) : ?>
				<?php $data = actioneditor_project_data( $project ); ?>
				<tr>
					<td><?php echo esc_html( $data['name'] ); ?></td>
					<td><?php echo esc_html( $data['owner']['name'] ); ?></td>
					<td><?php echo esc_html( actioneditor_access_label( $data['access'] ) ); ?></td>
					<td><?php echo esc_html( wp_date( $date_format, (int) floor( $data['modified'] / 1000 ) ) ); ?></td>
					<td class="actioneditor-actions">
						<button type="button" class="button" data-actioneditor-project="<?php echo esc_attr( $data['id'] ); ?>"><?php esc_html_e( 'Open', 'action-editor' ); ?></button>
						<?php if ( current_user_can( 'actioneditor_share_project', $data['id'] ) ) : ?>
							<button type="button" class="button" data-actioneditor-share="<?php echo esc_attr( $data['id'] ); ?>" data-actioneditor-name="<?php echo esc_attr( $data['name'] ); ?>"><?php esc_html_e( 'Share', 'action-editor' ); ?></button>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			<?php if ( ! $projects ) : ?>
				<tr><td colspan="5"><?php esc_html_e( 'No projects yet. Projects you save in the editor, and projects shared with you, appear here.', 'action-editor' ); ?></td></tr>
			<?php endif; ?>
			</tbody>
		</table>

		<h2><?php esc_html_e( 'Recent exports', 'action-editor' ); ?></h2>
		<table class="widefat striped">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'File', 'action-editor' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Saved', 'action-editor' ); ?></th>
				</tr>
			</thead>
			<tbody id="actioneditor-exports">
			<?php foreach ( $exports as $export ) : ?>
				<tr>
					<td><a href="<?php echo esc_url( get_edit_post_link( $export->ID ) ? get_edit_post_link( $export->ID ) : wp_get_attachment_url( $export->ID ) ); ?>"><?php echo esc_html( get_the_title( $export ) ); ?></a></td>
					<td><?php echo esc_html( get_the_date( $date_format, $export ) ); ?></td>
				</tr>
			<?php endforeach; ?>
			<?php if ( ! $exports ) : ?>
				<tr class="actioneditor-empty"><td colspan="2"><?php esc_html_e( 'Nothing exported yet.', 'action-editor' ); ?></td></tr>
			<?php endif; ?>
			</tbody>
		</table>

		<h2><?php esc_html_e( 'Media files', 'action-editor' ); ?></h2>
		<table class="widefat striped">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'File', 'action-editor' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Type', 'action-editor' ); ?></th>
					<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'action-editor' ); ?></span></th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( $files as $file ) : ?>
				<tr class="<?php echo $selected === $file->ID ? 'actioneditor-selected' : ''; ?>">
					<td><?php echo esc_html( get_the_title( $file ) ); ?></td>
					<td><?php echo esc_html( $file->post_mime_type ); ?></td>
					<td><button type="button" class="button" data-actioneditor-open="<?php echo esc_attr( $file->ID ); ?>"><?php esc_html_e( 'Edit in Action Editor', 'action-editor' ); ?></button></td>
				</tr>
			<?php endforeach; ?>
			<?php if ( ! $files ) : ?>
				<tr><td colspan="3"><?php esc_html_e( 'No video, image or audio files yet.', 'action-editor' ); ?></td></tr>
			<?php endif; ?>
			</tbody>
		</table>

		<dialog id="actioneditor-share-dialog" class="actioneditor-dialog" aria-labelledby="actioneditor-share-title">
			<form method="dialog" id="actioneditor-share-form">
				<h2 id="actioneditor-share-title"></h2>
				<h3><?php esc_html_e( 'People', 'action-editor' ); ?></h3>
				<ul id="actioneditor-share-users" class="actioneditor-share-list"></ul>
				<p>
					<label for="actioneditor-share-search"><?php esc_html_e( 'Add a person', 'action-editor' ); ?></label><br>
					<input type="search" id="actioneditor-share-search" class="regular-text" autocomplete="off" placeholder="<?php esc_attr_e( 'Search by name', 'action-editor' ); ?>">
				</p>
				<ul id="actioneditor-share-results" class="actioneditor-share-results"></ul>
				<h3><?php esc_html_e( 'Roles', 'action-editor' ); ?></h3>
				<table class="widefat striped" id="actioneditor-share-roles"><tbody></tbody></table>
				<p class="actioneditor-share-error" id="actioneditor-share-error" role="alert" hidden></p>
				<p class="actioneditor-dialog-buttons">
					<button type="button" class="button" value="cancel" id="actioneditor-share-cancel"><?php esc_html_e( 'Cancel', 'action-editor' ); ?></button>
					<button type="button" class="button button-primary" id="actioneditor-share-save"><?php esc_html_e( 'Save', 'action-editor' ); ?></button>
				</p>
			</form>
		</dialog>
	</div>
	<?php
}

/**
 * Readable access level.
 *
 * @param string $access owner|editor|viewer.
 */
function actioneditor_access_label( $access ) {
	switch ( $access ) {
		case 'owner':
			return __( 'Owner', 'action-editor' );
		case 'editor':
			return __( 'Can edit', 'action-editor' );
		case 'viewer':
			return __( 'Can view', 'action-editor' );
	}
	return '';
}
