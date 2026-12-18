<?php
/**
 * Editor sessions: a random token the editor window presents on every call.
 * Only its hash is stored, in a transient that expires with the session.
 *
 * @package ActionEditor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Where the editor lives. wp-config.php may point a local site at a dev server. */
function actioneditor_origin() {
	$origin = defined( 'ACTIONEDITOR_ORIGIN' ) ? ACTIONEDITOR_ORIGIN : 'https://www.actioneditor.com';
	return untrailingslashit( $origin );
}

/**
 * Transient key for a token. The token itself is never stored.
 *
 * @param string $token Session token.
 */
function actioneditor_session_key( $token ) {
	return 'actioneditor_s_' . substr( hash( 'sha256', $token ), 0, 40 );
}

/**
 * Starts a session for a user.
 *
 * @param int $user_id       User the editor acts as.
 * @param int $attachment_id File to open, or 0.
 * @param int $project_id    Project to open, or 0.
 * @return string The token.
 */
function actioneditor_create_session( $user_id, $attachment_id, $project_id = 0 ) {
	$token = bin2hex( random_bytes( 32 ) );
	set_transient(
		actioneditor_session_key( $token ),
		array(
			'user'       => (int) $user_id,
			'attachment' => (int) $attachment_id,
			'project'    => (int) $project_id,
			'expires'    => time() + ACTIONEDITOR_SESSION_TTL,
		),
		ACTIONEDITOR_SESSION_TTL
	);
	return $token;
}

/**
 * Whether the request is the ranged file read, the one route a media element
 * loads by itself and so carries the token in the query.
 *
 * @param WP_REST_Request $request Request.
 */
function actioneditor_is_file_route( WP_REST_Request $request ) {
	return (bool) preg_match( '#^/' . preg_quote( ACTIONEDITOR_REST_NS, '#' ) . '/media/\d+/file$#', $request->get_route() );
}

/**
 * The session for this request, or null. Signs the session's user in for the rest of the request.
 *
 * @param WP_REST_Request $request Request.
 * @return array|null
 */
function actioneditor_request_session( WP_REST_Request $request ) {
	$token = $request->get_header( ACTIONEDITOR_TOKEN_HEADER );
	if ( ! $token && actioneditor_is_file_route( $request ) ) {
		// <video src> cannot send a header.
		$token = $request->get_param( 't' );
	}
	if ( ! is_string( $token ) || ! preg_match( '/^[a-f0-9]{64}$/', $token ) ) {
		return null;
	}
	$session = get_transient( actioneditor_session_key( $token ) );
	if ( ! is_array( $session ) || $session['expires'] < time() ) {
		return null;
	}
	if ( ! get_userdata( $session['user'] ) ) {
		return null;
	}
	if ( get_current_user_id() !== (int) $session['user'] ) {
		wp_set_current_user( $session['user'] );
	}
	$session += array(
		'attachment' => 0,
		'project'    => 0,
	);
	return $session;
}

/**
 * Whether the request carries an editor token at all (valid or not).
 *
 * @param WP_REST_Request $request Request.
 */
function actioneditor_request_has_token( WP_REST_Request $request ) {
	return (bool) $request->get_header( ACTIONEDITOR_TOKEN_HEADER ) || ( actioneditor_is_file_route( $request ) && $request->get_param( 't' ) );
}

/**
 * Identifies the caller: an editor token, or (for wp-admin screens) the
 * signed-in user whose cookie the REST server verified with its nonce.
 *
 * @param WP_REST_Request $request Request.
 * @return true|WP_Error
 */
function actioneditor_authenticate( WP_REST_Request $request ) {
	if ( actioneditor_request_has_token( $request ) ) {
		if ( ! actioneditor_request_session( $request ) ) {
			return new WP_Error( 'actioneditor_no_session', __( 'This editor session has ended. Open the editor again from WordPress.', 'action-editor' ), array( 'status' => 401 ) );
		}
		return true;
	}
	if ( is_user_logged_in() ) {
		return true;
	}
	return new WP_Error( 'actioneditor_no_session', __( 'This editor session has ended. Open the editor again from WordPress.', 'action-editor' ), array( 'status' => 401 ) );
}

/**
 * Permission: any caller who may use the editor.
 *
 * @param WP_REST_Request $request Request.
 * @return true|WP_Error
 */
function actioneditor_permission_use( WP_REST_Request $request ) {
	$auth = actioneditor_authenticate( $request );
	if ( is_wp_error( $auth ) ) {
		return $auth;
	}
	if ( ! current_user_can( 'actioneditor_use' ) ) {
		return new WP_Error( 'actioneditor_forbidden', __( 'You are not allowed to use Action Editor on this site.', 'action-editor' ), array( 'status' => 403 ) );
	}
	return true;
}

/**
 * Permission: callers who may save files to the Media Library.
 *
 * @param WP_REST_Request $request Request.
 * @return true|WP_Error
 */
function actioneditor_permission_upload( WP_REST_Request $request ) {
	$allowed = actioneditor_permission_use( $request );
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}
	if ( ! current_user_can( 'actioneditor_upload' ) || ! current_user_can( 'upload_files' ) ) {
		return new WP_Error( 'actioneditor_forbidden', __( 'You are not allowed to save files to the Media Library.', 'action-editor' ), array( 'status' => 403 ) );
	}
	return true;
}

/**
 * Permission: callers who may share projects (the share picker's user search).
 *
 * @param WP_REST_Request $request Request.
 * @return true|WP_Error
 */
function actioneditor_permission_share( WP_REST_Request $request ) {
	$allowed = actioneditor_permission_use( $request );
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}
	if ( ! current_user_can( 'actioneditor_share' ) && ! current_user_can( 'actioneditor_manage_shared' ) ) {
		return new WP_Error( 'actioneditor_forbidden', __( 'You are not allowed to share projects.', 'action-editor' ), array( 'status' => 403 ) );
	}
	return true;
}

/**
 * Permission for wp-admin-only routes (cookie + REST nonce, never a token).
 *
 * @param WP_REST_Request $request Request.
 * @return bool|WP_Error
 */
function actioneditor_permission_cookie( WP_REST_Request $request ) {
	if ( actioneditor_request_has_token( $request ) ) {
		return new WP_Error( 'actioneditor_forbidden', __( 'This route is for WordPress screens only.', 'action-editor' ), array( 'status' => 403 ) );
	}
	return is_user_logged_in() && current_user_can( 'actioneditor_use' );
}

/**
 * The address the editor opens at. The token rides in the fragment, which is never sent to a server.
 *
 * @param int $attachment_id File to open, or 0.
 * @param int $project_id    Project to open, or 0.
 */
function actioneditor_launch_url( $attachment_id, $project_id = 0 ) {
	$token = actioneditor_create_session( get_current_user_id(), $attachment_id, $project_id );
	$args  = array(
		'rest'       => rest_url( ACTIONEDITOR_REST_NS ),
		'token'      => $token,
		'attachment' => (int) $attachment_id,
		'project'    => (int) $project_id,
		'site'       => get_bloginfo( 'name' ),
	);
	// Connected sites also say who the user is, signed, so the editor can do cloud work.
	// Not connected: no launch token, and the editor runs free in the browser.
	if ( actioneditor_is_connected() ) {
		$launch = actioneditor_sign_launch_token( wp_get_current_user() );
		if ( is_string( $launch ) ) {
			$args['launch'] = $launch;
		}
	}
	return actioneditor_origin() . '/host/editor#' . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );
}
