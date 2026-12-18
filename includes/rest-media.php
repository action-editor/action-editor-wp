<?php
/**
 * REST: launch, session, Media Library browse/stream, chunked uploads, exports.
 *
 * @package ActionEditor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'rest_api_init', 'actioneditor_register_media_routes' );

/** Registers the media and session routes. */
function actioneditor_register_media_routes() {
	// wp-admin (cookie + nonce): start a session, and learn what the editor saved.
	register_rest_route(
		ACTIONEDITOR_REST_NS,
		'/launch',
		array(
			'methods'             => 'POST',
			'permission_callback' => 'actioneditor_permission_cookie',
			'callback'            => 'actioneditor_rest_launch',
			'args'                => array(
				'attachment' => array(
					'type'              => 'integer',
					'default'           => 0,
					'sanitize_callback' => 'absint',
				),
				'project'    => array(
					'type'              => 'integer',
					'default'           => 0,
					'sanitize_callback' => 'absint',
				),
			),
		)
	);
	register_rest_route(
		ACTIONEDITOR_REST_NS,
		'/exports',
		array(
			'methods'             => 'GET',
			'permission_callback' => 'actioneditor_permission_cookie',
			'callback'            => 'actioneditor_rest_exports',
			'args'                => array(
				'after' => array(
					'type'              => 'integer',
					'default'           => 0,
					'sanitize_callback' => 'absint',
				),
			),
		)
	);

	// The editor window (session token, another origin). Cookie callers work too.
	register_rest_route(
		ACTIONEDITOR_REST_NS,
		'/session',
		array(
			'methods'             => 'GET',
			'permission_callback' => 'actioneditor_permission_use',
			'callback'            => 'actioneditor_rest_session',
		)
	);
	register_rest_route(
		ACTIONEDITOR_REST_NS,
		'/media',
		array(
			'methods'             => 'GET',
			'permission_callback' => 'actioneditor_permission_use',
			'callback'            => 'actioneditor_rest_media',
			'args'                => array(
				'search'   => array(
					'type'              => 'string',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'type'     => array(
					'type'    => 'string',
					'default' => '',
					'enum'    => array( '', 'video', 'image', 'audio' ),
				),
				'page'     => array(
					'type'    => 'integer',
					'default' => 1,
					'minimum' => 1,
				),
				'per_page' => array(
					'type'    => 'integer',
					'default' => 60,
					'minimum' => 1,
					'maximum' => 100,
				),
			),
		)
	);
	register_rest_route(
		ACTIONEDITOR_REST_NS,
		'/media/(?P<id>\d+)/file',
		array(
			'methods'             => 'GET',
			'permission_callback' => 'actioneditor_permission_file',
			'callback'            => 'actioneditor_rest_media_file',
		)
	);
	register_rest_route(
		ACTIONEDITOR_REST_NS,
		'/media/(?P<id>\d+)/link',
		array(
			'methods'             => 'POST',
			'permission_callback' => 'actioneditor_permission_use',
			'callback'            => 'actioneditor_rest_media_link',
		)
	);
	register_rest_route(
		ACTIONEDITOR_REST_NS,
		'/uploads',
		array(
			'methods'             => 'POST',
			'permission_callback' => 'actioneditor_permission_upload',
			'callback'            => 'actioneditor_rest_upload_start',
		)
	);
	register_rest_route(
		ACTIONEDITOR_REST_NS,
		'/uploads/(?P<upload>[a-f0-9]{32})/chunk',
		array(
			'methods'             => 'POST',
			'permission_callback' => 'actioneditor_permission_upload',
			'callback'            => 'actioneditor_rest_upload_chunk',
		)
	);
	register_rest_route(
		ACTIONEDITOR_REST_NS,
		'/uploads/(?P<upload>[a-f0-9]{32})/finish',
		array(
			'methods'             => 'POST',
			'permission_callback' => 'actioneditor_permission_upload',
			'callback'            => 'actioneditor_rest_upload_finish',
		)
	);
}

/** The editor's token header, and Range for reading a file in parts, must pass the browser's preflight. */
add_filter(
	'rest_allowed_cors_headers',
	function ( $headers ) {
		$headers[] = ACTIONEDITOR_TOKEN_HEADER;
		$headers[] = 'Range';
		return $headers;
	}
);
add_filter(
	'rest_exposed_cors_headers',
	function ( $headers ) {
		$headers[] = 'Content-Range';
		$headers[] = 'Accept-Ranges';
		$headers[] = 'Content-Length';
		return $headers;
	}
);

/**
 * POST /launch.
 *
 * @param WP_REST_Request $request Request.
 */
function actioneditor_rest_launch( WP_REST_Request $request ) {
	$attachment = (int) $request['attachment'];
	$project    = (int) $request['project'];
	if ( $attachment && 'attachment' !== get_post_type( $attachment ) ) {
		return new WP_Error( 'actioneditor_not_found', __( 'That file is not in the Media Library.', 'action-editor' ), array( 'status' => 404 ) );
	}
	if ( $project && ! current_user_can( 'read_post', $project ) ) {
		return new WP_Error( 'actioneditor_not_found', __( 'That project does not exist or is not shared with you.', 'action-editor' ), array( 'status' => 404 ) );
	}
	return array(
		'url' => actioneditor_launch_url( $attachment, $project ),
		'now' => time(),
	);
}

/**
 * GET /exports: files the editor saved for this user since a time.
 *
 * @param WP_REST_Request $request Request.
 */
function actioneditor_rest_exports( WP_REST_Request $request ) {
	$posts = get_posts(
		array(
			'post_type'   => 'attachment',
			'post_status' => 'inherit',
			'author'      => get_current_user_id(),
			'numberposts' => 20,
			'meta_query'  => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- a short list of the user's own exports.
				array(
					'key'     => '_actioneditor_export',
					'value'   => (int) $request['after'],
					'compare' => '>=',
					'type'    => 'NUMERIC',
				),
			),
		)
	);
	return array(
		'now'     => time(),
		'exports' => array_map( 'actioneditor_attachment_data', $posts ),
	);
}

/**
 * GET /session.
 *
 * @param WP_REST_Request $request Request.
 */
function actioneditor_rest_session( WP_REST_Request $request ) {
	$session = actioneditor_request_session( $request );
	if ( ! $session ) {
		// A cookie caller (wp-admin) has no session of its own.
		$session = array(
			'attachment' => 0,
			'project'    => 0,
			'expires'    => 0,
		);
	}
	$user       = wp_get_current_user();
	$attachment = $session['attachment'] ? get_post( $session['attachment'] ) : null;
	$project    = $session['project'] && current_user_can( 'read_post', $session['project'] ) ? (int) $session['project'] : 0;
	$settings   = actioneditor_settings();
	return array(
		'site'           => get_bloginfo( 'name' ),
		'user'           => array(
			'id'   => $user->ID,
			'name' => $user->display_name,
		),
		'attachment'     => ( $attachment && 'attachment' === $attachment->post_type ) ? actioneditor_attachment_data( $attachment ) : null,
		'project'        => $project ? array( 'id' => $project ) : null,
		'can'            => actioneditor_capability_snapshot(),
		'chunkBytes'     => actioneditor_chunk_bytes(),
		'maxUploadBytes' => actioneditor_max_upload_bytes(),
		'accountMode'    => $settings['account_mode'],
		'expires'        => (int) $session['expires'],
		'wordpress'      => get_bloginfo( 'version' ),
		'plugin'         => ACTIONEDITOR_VERSION,
	);
}

/**
 * GET /media: one page of the Media Library's video, image and audio files.
 * Users who may not edit others' posts see only their own uploads.
 *
 * @param WP_REST_Request $request Request.
 */
function actioneditor_rest_media( WP_REST_Request $request ) {
	$type     = (string) $request['type'];
	$per_page = min( 100, max( 1, (int) $request['per_page'] ) );
	$page     = max( 1, (int) $request['page'] );
	$args     = array(
		'post_type'              => 'attachment',
		'post_status'            => 'inherit',
		'post_mime_type'         => $type ? $type : array( 'video', 'image', 'audio' ),
		'posts_per_page'         => $per_page,
		'paged'                  => $page,
		'orderby'                => 'date',
		'order'                  => 'DESC',
		'update_post_term_cache' => false,
	);
	if ( '' !== $request['search'] ) {
		$args['s'] = $request['search'];
	}
	if ( ! current_user_can( 'edit_others_posts' ) ) {
		$args['author'] = get_current_user_id();
	}
	// VideoPress keeps a poster image per video as its own attachment; it is not a file to edit.
	$args['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one NOT EXISTS on an indexed key.
		array(
			'key'     => 'videopress_poster_image',
			'compare' => 'NOT EXISTS',
		),
	);
	$query = new WP_Query( $args );
	return array(
		'items'   => array_map( 'actioneditor_attachment_data', $query->posts ),
		'total'   => (int) $query->found_posts,
		'pages'   => (int) $query->max_num_pages,
		'page'    => $page,
		'perPage' => $per_page,
	);
}

/**
 * GET /media/{id}/file: the file's bytes, whole or one Range.
 *
 * @param WP_REST_Request $request Request.
 */
function actioneditor_rest_media_file( WP_REST_Request $request ) {
	$id     = (int) $request['id'];
	$signed = actioneditor_file_link_valid( $request );
	// A signed link stands for this one attachment, with no user behind it.
	$allowed = $signed ? 'attachment' === get_post_type( $id ) : actioneditor_can_read_attachment( $id );
	if ( $allowed && actioneditor_is_videopress( $id ) ) {
		return actioneditor_remote_file_response( $id );
	}
	$path = $allowed ? get_attached_file( $id ) : '';
	if ( ! $path || ! is_readable( $path ) ) {
		return new WP_Error( 'actioneditor_not_found', __( 'That file is not in the Media Library.', 'action-editor' ), array( 'status' => 404 ) );
	}
	$GLOBALS['actioneditor_stream'] = array(
		'path'  => $path,
		'mime'  => get_post_mime_type( $id ),
		'range' => $request->get_header( 'range' ),
	);
	return new WP_REST_Response( null, 200 );
}

/**
 * POST /uploads: starts an upload. Body {name, size, source?, project?}.
 *
 * @param WP_REST_Request $request Request.
 */
function actioneditor_rest_upload_start( WP_REST_Request $request ) {
	$name = sanitize_file_name( (string) $request['name'] );
	$size = (int) $request['size'];
	$type = wp_check_filetype( $name );
	if ( ! $name || ! $type['type'] ) {
		return new WP_Error( 'actioneditor_type', __( 'This site does not allow that file type.', 'action-editor' ), array( 'status' => 400 ) );
	}
	if ( $size <= 0 ) {
		return new WP_Error( 'actioneditor_size', __( 'The file is empty.', 'action-editor' ), array( 'status' => 400 ) );
	}
	$limit = actioneditor_max_upload_bytes();
	if ( $limit && $size > $limit ) {
		return new WP_Error(
			'actioneditor_too_large',
			/* translators: %s: size such as "2 GB". */
			sprintf( __( 'This site accepts files up to %s from the editor.', 'action-editor' ), size_format( $limit ) ),
			array(
				'status'         => 413,
				'maxUploadBytes' => $limit,
			)
		);
	}
	$network = actioneditor_network_upload_check( $size );
	if ( is_wp_error( $network ) ) {
		return $network;
	}
	$project = absint( $request['project'] );
	if ( $project && ! current_user_can( 'edit_post', $project ) ) {
		$project = 0;
	}
	$id = bin2hex( random_bytes( 16 ) );
	set_transient(
		actioneditor_upload_key( $id ),
		array(
			'user'    => get_current_user_id(),
			'name'    => $name,
			'size'    => $size,
			'source'  => absint( $request['source'] ),
			'project' => $project,
		),
		DAY_IN_SECONDS
	);
	return array(
		'upload'     => $id,
		'chunkBytes' => actioneditor_chunk_bytes(),
	);
}

/**
 * The upload this request names, if the current user started it.
 *
 * @param WP_REST_Request $request Request.
 * @return array|WP_Error
 */
function actioneditor_upload_for_request( WP_REST_Request $request ) {
	$id     = (string) $request['upload'];
	$upload = get_transient( actioneditor_upload_key( $id ) );
	if ( ! is_array( $upload ) || (int) $upload['user'] !== get_current_user_id() ) {
		return new WP_Error( 'actioneditor_no_upload', __( 'That upload was not started here, or has expired.', 'action-editor' ), array( 'status' => 404 ) );
	}
	$upload['path'] = actioneditor_tmp_dir() . '/' . $id . '.part';
	return $upload;
}

/**
 * POST /uploads/{id}/chunk?offset=N: appends one part (raw body).
 *
 * @param WP_REST_Request $request Request.
 */
function actioneditor_rest_upload_chunk( WP_REST_Request $request ) {
	$upload = actioneditor_upload_for_request( $request );
	if ( is_wp_error( $upload ) ) {
		return $upload;
	}
	$offset = absint( $request->get_param( 'offset' ) );
	$have   = file_exists( $upload['path'] ) ? filesize( $upload['path'] ) : 0;
	// A part sent twice (a retry after a lost answer) is not written twice.
	if ( $offset !== $have ) {
		return new WP_REST_Response( array( 'received' => $have ), 409 );
	}
	$body = $request->get_body();
	if ( '' === $body || $have + strlen( $body ) > $upload['size'] ) {
		return new WP_Error( 'actioneditor_chunk', __( 'That part does not fit the file being uploaded.', 'action-editor' ), array( 'status' => 400 ) );
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- appending to a temp file; WP_Filesystem cannot append.
	if ( false === file_put_contents( $upload['path'], $body, FILE_APPEND | LOCK_EX ) ) {
		return new WP_Error( 'actioneditor_write', __( 'The site could not store that part.', 'action-editor' ), array( 'status' => 500 ) );
	}
	clearstatcache( true, $upload['path'] );
	return array( 'received' => filesize( $upload['path'] ) );
}

/**
 * POST /uploads/{id}/finish: the whole file becomes a Media Library item.
 *
 * @param WP_REST_Request $request Request.
 */
function actioneditor_rest_upload_finish( WP_REST_Request $request ) {
	$upload = actioneditor_upload_for_request( $request );
	if ( is_wp_error( $upload ) ) {
		return $upload;
	}
	clearstatcache( true, $upload['path'] );
	if ( ! file_exists( $upload['path'] ) || filesize( $upload['path'] ) !== $upload['size'] ) {
		return new WP_Error( 'actioneditor_incomplete', __( 'The upload is not complete.', 'action-editor' ), array( 'status' => 400 ) );
	}

	// The quota may have filled up while the parts arrived.
	$network = actioneditor_network_upload_check( (int) $upload['size'] );
	if ( is_wp_error( $network ) ) {
		wp_delete_file( $upload['path'] );
		delete_transient( actioneditor_upload_key( (string) $request['upload'] ) );
		return $network;
	}

	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';

	$file       = array(
		'name'     => $upload['name'],
		'tmp_name' => $upload['path'],
	);
	$attachment = media_handle_sideload( $file, 0 );
	delete_transient( actioneditor_upload_key( (string) $request['upload'] ) );
	if ( is_wp_error( $attachment ) ) {
		wp_delete_file( $upload['path'] );
		$attachment->add_data( array( 'status' => 400 ) );
		return $attachment;
	}
	update_post_meta( $attachment, '_actioneditor_export', time() );
	if ( $upload['source'] ) {
		update_post_meta( $attachment, '_actioneditor_source', $upload['source'] );
	}
	if ( ! empty( $upload['project'] ) ) {
		update_post_meta( $attachment, '_actioneditor_project', (int) $upload['project'] );
	}
	return actioneditor_attachment_data( get_post( $attachment ) );
}

/**
 * Permission for GET /media/{id}/file: the editor's session token (or a
 * wp-admin cookie), or a signed link from POST /media/{id}/link.
 *
 * @param WP_REST_Request $request Request.
 * @return true|WP_Error
 */
function actioneditor_permission_file( WP_REST_Request $request ) {
	if ( ! actioneditor_request_has_token( $request ) && null !== $request->get_param( 'sig' ) ) {
		if ( actioneditor_file_link_valid( $request ) ) {
			return true;
		}
		return new WP_Error( 'actioneditor_bad_link', __( 'This file link has expired or was changed. Ask the site for a new one.', 'action-editor' ), array( 'status' => 403 ) );
	}
	return actioneditor_permission_use( $request );
}

/**
 * POST /media/{id}/link: a read-only address for one attachment that a cloud
 * worker can fetch without the session token. Needs cloud work and a connected site.
 *
 * @param WP_REST_Request $request Request.
 */
function actioneditor_rest_media_link( WP_REST_Request $request ) {
	$id = (int) $request['id'];
	if ( ! current_user_can( 'actioneditor_use_cloud' ) ) {
		return new WP_Error( 'actioneditor_forbidden', __( 'You are not allowed to use cloud work on this site.', 'action-editor' ), array( 'status' => 403 ) );
	}
	if ( ! actioneditor_can_read_attachment( $id ) ) {
		return new WP_Error( 'actioneditor_not_found', __( 'That file is not in the Media Library.', 'action-editor' ), array( 'status' => 404 ) );
	}
	if ( actioneditor_is_videopress( $id ) ) {
		$data = actioneditor_attachment_data( get_post( $id ) );
		return new WP_Error(
			'actioneditor_remote',
			__( 'This video is stored by VideoPress, not on this site; use its own address.', 'action-editor' ),
			array(
				'status' => 409,
				'remote' => $data['remote'],
			)
		);
	}
	$link = actioneditor_file_link( $id );
	if ( is_wp_error( $link ) ) {
		return $link;
	}
	$response = new WP_REST_Response( $link );
	$response->header( 'Cache-Control', 'no-store' );
	return $response;
}

/**
 * Answers the file route for a VideoPress video: a redirect to its public
 * address on VideoPress's servers, which allow other origins and ranges.
 *
 * @param int $id Attachment.
 * @return WP_REST_Response|WP_Error
 */
function actioneditor_remote_file_response( $id ) {
	$data = actioneditor_attachment_data( get_post( $id ) );
	if ( actioneditor_videopress_is_private( $id ) ) {
		return new WP_Error( 'actioneditor_private_remote', __( 'This VideoPress video is private, so the editor cannot read it. Make it public in VideoPress, or upload the file to the Media Library.', 'action-editor' ), array( 'status' => 403 ) );
	}
	if ( empty( $data['remote'] ) ) {
		return new WP_Error( 'actioneditor_not_found', __( 'That file is not in the Media Library.', 'action-editor' ), array( 'status' => 404 ) );
	}
	$response = new WP_REST_Response( null, 302 );
	$response->header( 'Location', $data['remote'] );
	$response->header( 'Cache-Control', 'private, max-age=0, no-store' );
	return $response;
}

/**
 * Multisite's per-file limit and the site's upload space. Core checks these
 * only for uploads through wp_handle_upload() in wp-admin; the editor's uploads
 * go through media_handle_sideload(), so they are checked here.
 *
 * @param int $size File size in bytes.
 * @return true|WP_Error
 */
function actioneditor_network_upload_check( $size ) {
	if ( ! is_multisite() || get_site_option( 'upload_space_check_disabled' ) ) {
		return true;
	}
	$max = (int) get_site_option( 'fileupload_maxk', 1500 ) * KB_IN_BYTES;
	if ( $max > 0 && $size > $max ) {
		return new WP_Error(
			'actioneditor_too_large',
			/* translators: %s: size such as "1.5 MB". */
			sprintf( __( 'This network accepts files up to %s. A network administrator can change the limit under Network Admin → Settings → Max upload file size.', 'action-editor' ), size_format( $max ) ),
			array(
				'status'         => 413,
				'maxUploadBytes' => $max,
			)
		);
	}
	if ( ! function_exists( 'upload_is_user_over_quota' ) ) {
		require_once ABSPATH . 'wp-admin/includes/ms.php';
	}
	if ( upload_is_user_over_quota( false ) || $size > get_upload_space_available() ) {
		return new WP_Error(
			'actioneditor_over_quota',
			__( 'This site has no upload space left for that file. A network administrator can change the space under Network Admin → Settings → Site upload space.', 'action-editor' ),
			array( 'status' => 413 )
		);
	}
	return true;
}
