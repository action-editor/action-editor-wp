<?php
/**
 * Media Library helpers: item shape, the ranged file stream and chunk storage.
 *
 * @package ActionEditor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One Media Library item as the editor sees it.
 *
 * @param WP_Post $post Attachment.
 * @return array
 */
function actioneditor_attachment_data( $post ) {
	$meta = wp_get_attachment_metadata( $post->ID );
	$meta = is_array( $meta ) ? $meta : array();
	$size = isset( $meta['filesize'] ) ? (int) $meta['filesize'] : 0;
	if ( ! $size ) {
		$path = get_attached_file( $post->ID );
		$size = ( $path && file_exists( $path ) ) ? (int) filesize( $path ) : 0;
	}

	$thumb = null;
	if ( wp_attachment_is_image( $post ) ) {
		$src = wp_get_attachment_image_src( $post->ID, 'thumbnail' );
	} else {
		// Video and audio files get a poster when WordPress found cover art in them.
		$poster = get_post_thumbnail_id( $post->ID );
		$src    = $poster ? wp_get_attachment_image_src( $poster, 'thumbnail' ) : false;
	}
	if ( $src ) {
		$thumb = $src[0];
	}

	$project = (int) get_post_meta( $post->ID, '_actioneditor_project', true );
	$mime    = $post->post_mime_type;
	$remote  = null;
	if ( 'video/videopress' === $mime ) {
		// Jetpack answers the attachment's URL with the original on VideoPress's servers.
		$url    = wp_get_attachment_url( $post->ID );
		$remote = ( is_string( $url ) && 0 === strpos( $url, 'https://' ) ) ? $url : null;
		$type   = $remote ? wp_check_filetype( (string) wp_parse_url( $remote, PHP_URL_PATH ) ) : array( 'type' => false );
		$mime   = ( $type['type'] && 0 === strpos( $type['type'], 'video/' ) ) ? $type['type'] : 'video/mp4';
		$size   = 0;
	}

	$data = array(
		'id'       => $post->ID,
		'title'    => get_the_title( $post ),
		'mime'     => $mime,
		'url'      => wp_get_attachment_url( $post->ID ),
		'size'     => $size,
		'date'     => (int) get_post_time( 'U', true, $post ),
		'thumb'    => $thumb,
		'width'    => isset( $meta['width'] ) ? (int) $meta['width'] : null,
		'height'   => isset( $meta['height'] ) ? (int) $meta['height'] : null,
		'duration' => isset( $meta['length'] ) ? (float) $meta['length'] : null,
		'project'  => $project ? $project : null,
	);
	if ( 'video/videopress' === $post->post_mime_type ) {
		$data['remote'] = $remote;
	}
	return $data;
}

/**
 * Whether an attachment is a VideoPress video (Jetpack): its file lives on VideoPress's servers.
 *
 * @param int $attachment_id Attachment.
 */
function actioneditor_is_videopress( $attachment_id ) {
	return 'video/videopress' === get_post_mime_type( $attachment_id );
}

/**
 * Whether a VideoPress video is private (its file needs a VideoPress token, which the plugin does not use).
 * Read from the VideoPress data Jetpack keeps in the attachment metadata.
 *
 * @param int $attachment_id Attachment.
 */
function actioneditor_videopress_is_private( $attachment_id ) {
	$meta    = wp_get_attachment_metadata( $attachment_id );
	$vp      = is_array( $meta ) && isset( $meta['videopress'] ) && is_array( $meta['videopress'] ) ? $meta['videopress'] : array();
	$private = ! empty( $vp['is_private'] ) || ( isset( $vp['privacy_setting'] ) && 1 === (int) $vp['privacy_setting'] );
	/**
	 * Filters whether a VideoPress video is private.
	 *
	 * @param bool $private       Default decision.
	 * @param int  $attachment_id Attachment ID.
	 */
	return (bool) apply_filters( 'actioneditor_videopress_is_private', $private, $attachment_id );
}

/** Longest a signed file link lives, in seconds. */
define( 'ACTIONEDITOR_FILE_LINK_TTL', 30 * MINUTE_IN_SECONDS );

/**
 * The bytes a file link's signature covers: "media-file\n{site id}\n{attachment id}\n{exp}".
 *
 * @param int $attachment_id Attachment.
 * @param int $exp           Expiry, Unix seconds.
 */
function actioneditor_file_link_message( $attachment_id, $exp ) {
	return "media-file\n" . actioneditor_site_id() . "\n" . (int) $attachment_id . "\n" . (int) $exp;
}

/**
 * A signed, read-only address for one attachment's bytes.
 *
 * @param int $attachment_id Attachment.
 * @return array{url:string,expires:int}|WP_Error
 */
function actioneditor_file_link( $attachment_id ) {
	if ( actioneditor_site_moved() ) {
		return new WP_Error( 'actioneditor_site_moved', __( 'This site\'s address changed since it connected to Action Editor. An administrator must confirm the new address under Settings → Action Editor.', 'action-editor' ), array( 'status' => 409 ) );
	}
	if ( ! actioneditor_is_connected() ) {
		return new WP_Error( 'actioneditor_not_connected', __( 'This site is not connected to Action Editor.', 'action-editor' ), array( 'status' => 404 ) );
	}
	$secret = actioneditor_secret_key();
	if ( ! $secret ) {
		return new WP_Error( 'actioneditor_not_connected', __( 'This site is not connected to Action Editor.', 'action-editor' ), array( 'status' => 404 ) );
	}
	$exp = time() + ACTIONEDITOR_FILE_LINK_TTL;
	try {
		$sig = sodium_crypto_sign_detached( actioneditor_file_link_message( $attachment_id, $exp ), $secret );
	} catch ( Exception $e ) {
		actioneditor_wipe( $secret );
		return new WP_Error( 'actioneditor_sign_failed', __( 'The site could not sign a link.', 'action-editor' ), array( 'status' => 500 ) );
	}
	actioneditor_wipe( $secret );
	return array(
		'url'     => add_query_arg(
			array(
				'exp' => $exp,
				'sig' => actioneditor_b64url( $sig ),
			),
			rest_url( ACTIONEDITOR_REST_NS . '/media/' . (int) $attachment_id . '/file' )
		),
		'expires' => $exp,
	);
}

/**
 * Whether the request carries a good signed link for the attachment it names.
 *
 * @param WP_REST_Request $request Request.
 */
function actioneditor_file_link_valid( WP_REST_Request $request ) {
	$exp = $request->get_param( 'exp' );
	$sig = $request->get_param( 'sig' );
	if ( ! is_string( $exp ) || ! is_string( $sig ) || ! preg_match( '/^\d{1,12}$/', $exp ) || ! preg_match( '/^[A-Za-z0-9_-]{86}$/', $sig ) ) {
		return false;
	}
	$exp = (int) $exp;
	if ( $exp <= time() || $exp > time() + ACTIONEDITOR_FILE_LINK_TTL + 60 || ! actioneditor_is_connected() ) {
		return false;
	}
	$connection = actioneditor_connection();
	$public     = base64_decode( (string) $connection['public_key'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- stored key bytes.
	$raw        = base64_decode( strtr( $sig, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- signature bytes.
	if ( ! is_string( $public ) || 32 !== strlen( $public ) || ! is_string( $raw ) || 64 !== strlen( $raw ) ) {
		return false;
	}
	try {
		return sodium_crypto_sign_verify_detached( $raw, actioneditor_file_link_message( (int) $request['id'], $exp ), $public );
	} catch ( Exception $e ) {
		return false;
	}
}

/**
 * Whether the current user may read a Media Library file's bytes through the
 * plugin. Files under uploads/ are public by address anyway; this route only
 * adds the CORS headers the editor needs, so every attachment is readable by
 * anyone who may use the editor. Sites can narrow it with the filter.
 *
 * @param int $attachment_id Attachment.
 */
function actioneditor_can_read_attachment( $attachment_id ) {
	$allowed = 'attachment' === get_post_type( $attachment_id ) && current_user_can( 'actioneditor_use' );
	/**
	 * Filters whether the current user may stream an attachment into the editor.
	 *
	 * @param bool $allowed       Default decision.
	 * @param int  $attachment_id Attachment ID.
	 */
	return (bool) apply_filters( 'actioneditor_can_read_attachment', $allowed, $attachment_id );
}

/** Largest body one request can carry, with room for PHP's own overhead. */
function actioneditor_chunk_bytes() {
	$limit = wp_max_upload_size();
	if ( $limit <= 0 ) {
		$limit = 2 * MB_IN_BYTES;
	}
	return (int) max( 256 * KB_IN_BYTES, min( 4 * MB_IN_BYTES, $limit - 64 * KB_IN_BYTES ) );
}

/** Largest file the editor may save, in bytes; 0 = no limit set here. */
function actioneditor_max_upload_bytes() {
	$settings = actioneditor_settings();
	return (int) $settings['max_upload_mb'] * MB_IN_BYTES;
}

/** Folder for upload parts. Nothing in it is meant to be fetched. */
function actioneditor_tmp_dir() {
	$uploads = wp_upload_dir();
	$dir     = trailingslashit( $uploads['basedir'] ) . 'actioneditor-tmp';
	if ( ! is_dir( $dir ) ) {
		wp_mkdir_p( $dir );
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- two fixed guard files in our own folder.
		file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" );
		file_put_contents( $dir . '/.htaccess', "Deny from all\n" );
		// phpcs:enable
	}
	return $dir;
}

/**
 * Upload transient key.
 *
 * @param string $id Upload id.
 */
function actioneditor_upload_key( $id ) {
	return 'actioneditor_u_' . $id;
}

add_filter( 'rest_pre_serve_request', 'actioneditor_serve_stream', 20 );

/**
 * Sends the file chosen by the file route, after the REST server has written
 * its CORS headers. Files under wp-content/uploads are served by the web
 * server with no CORS headers, so the editor (another origin) cannot read
 * their bytes from there.
 *
 * @param bool $served Whether the request was already served.
 */
function actioneditor_serve_stream( $served ) {
	if ( $served || empty( $GLOBALS['actioneditor_stream'] ) ) {
		return $served;
	}
	$stream = $GLOBALS['actioneditor_stream'];
	$size   = filesize( $stream['path'] );
	$start  = 0;
	$end    = $size - 1;
	$status = 200;
	if ( $stream['range'] && preg_match( '/^bytes=(\d*)-(\d*)$/', trim( $stream['range'] ), $m ) && ( '' !== $m[1] || '' !== $m[2] ) ) {
		if ( '' === $m[1] ) {
			$start = max( 0, $size - (int) $m[2] );
		} else {
			$start = (int) $m[1];
			if ( '' !== $m[2] ) {
				$end = min( $end, (int) $m[2] );
			}
		}
		if ( $start > $end || $start >= $size ) {
			status_header( 416 );
			header( 'Content-Range: bytes */' . $size );
			return true;
		}
		$status = 206;
	}
	$length = $end - $start + 1;

	status_header( $status );
	header( 'Content-Type: ' . ( $stream['mime'] ? $stream['mime'] : 'application/octet-stream' ) );
	header( 'Accept-Ranges: bytes' );
	header( 'Content-Length: ' . $length );
	header( 'Cache-Control: private, max-age=0, no-store' );
	if ( 206 === $status ) {
		header( 'Content-Range: bytes ' . $start . '-' . $end . '/' . $size );
	}
	while ( ob_get_level() ) {
		ob_end_clean();
	}
	// phpcs:disable WordPress.WP.AlternativeFunctions -- a ranged read of a local file; WP_Filesystem has no partial read.
	$handle = fopen( $stream['path'], 'rb' );
	if ( $handle ) {
		fseek( $handle, $start );
		$left = $length;
		while ( $left > 0 && ! feof( $handle ) ) {
			$data = fread( $handle, (int) min( MB_IN_BYTES, $left ) );
			if ( false === $data ) {
				break;
			}
			echo $data; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- file bytes.
			$left -= strlen( $data );
			flush();
		}
		fclose( $handle );
	}
	// phpcs:enable
	return true;
}
