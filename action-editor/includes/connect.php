<?php
/**
 * Connecting the site to Action Editor (Settings → Action Editor).
 *
 * Nothing here contacts Action Editor until an administrator presses
 * "Connect to Action Editor". Then:
 *  1. the site registers itself as an OAuth client whose only redirect URI is
 *     this site's admin-post.php?action=actioneditor_oauth (that is what proves
 *     to Action Editor that the site is this site);
 *  2. the admin's browser goes to Action Editor to approve (PKCE S256, state);
 *  3. back here, the code becomes tokens, a fresh Ed25519 key pair is made and
 *     its public key is sent with the site's address, name, account mode and
 *     per-role monthly credits (POST /api/hosts/connections, host_app "wordpress");
 *  4. the site id, the secret key and the refresh token are stored with
 *     autoload off. The secret key is never sent anywhere or printed.
 *
 * @package ActionEditor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ACTIONEDITOR_OPT_SECRET', 'actioneditor_site_secret_key' );
define( 'ACTIONEDITOR_OPT_SITE_ID', 'actioneditor_site_id' );
define( 'ACTIONEDITOR_OPT_CONNECTION', 'actioneditor_connection' );
define( 'ACTIONEDITOR_OPT_TOKENS', 'actioneditor_oauth_tokens' );
define( 'ACTIONEDITOR_OPT_CREDITS', 'actioneditor_role_credits' );
/** A key pair being registered (connect or rotation), so the proof route can answer for it. */
define( 'ACTIONEDITOR_OPT_PENDING', 'actioneditor_pending_key' );
define( 'ACTIONEDITOR_OAUTH_SCOPE', 'host:connect' );

/** This plugin's host app id on Action Editor (docs/hosts/PROTOCOL.md in the Action Editor repository). */
define( 'ACTIONEDITOR_HOST_APP', 'wordpress' );
/** Largest monthly credit allowance Action Editor accepts for a role. */
define( 'ACTIONEDITOR_MAX_CREDITS', 10000000 );

/* ---------------------------------------------------------------------------
 * Stored state.
 * ------------------------------------------------------------------------- */

/** The site id Action Editor gave this site, or ''. */
function actioneditor_site_id() {
	return (string) get_option( ACTIONEDITOR_OPT_SITE_ID, '' );
}

/**
 * The 64-byte Ed25519 secret key, or '' when there is none. Callers wipe it after use.
 *
 * @return string
 */
function actioneditor_secret_key() {
	$stored = get_option( ACTIONEDITOR_OPT_SECRET, '' );
	if ( ! is_string( $stored ) || '' === $stored ) {
		return '';
	}
	$secret = base64_decode( $stored, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- stored key bytes, not obfuscation.
	return ( is_string( $secret ) && 64 === strlen( $secret ) ) ? $secret : '';
}

/** Whether the site is connected (a site id and a key to sign with). */
function actioneditor_is_connected() {
	return '' !== actioneditor_site_id() && '' !== (string) get_option( ACTIONEDITOR_OPT_SECRET, '' );
}

/**
 * What the status panel shows: public key, OAuth client, who connected and when, last check.
 *
 * @return array
 */
function actioneditor_connection() {
	$stored = get_option( ACTIONEDITOR_OPT_CONNECTION, array() );
	return array_merge(
		array(
			'public_key'    => '',
			'client_id'     => '',
			'site_url'      => '',
			'connected_url' => '',
			'verified'      => false,
			'proof_error'   => '',
			'name'          => '',
			'account_mode'  => '',
			'connected_by'  => 0,
			'connected_at'  => 0,
			'last_check'    => 0,
			'last_ok'       => false,
			'last_error'    => '',
			'needs_sync'    => false,
			'grant_lost'    => false,
		),
		is_array( $stored ) ? $stored : array()
	);
}

/**
 * Merges fields into the connection record.
 *
 * @param array $fields Fields.
 */
function actioneditor_update_connection( array $fields ) {
	update_option( ACTIONEDITOR_OPT_CONNECTION, array_merge( actioneditor_connection(), $fields ), false );
}

/** Forgets the connection: keys, tokens, site id. Settings and role credits stay. */
function actioneditor_forget_connection() {
	foreach ( array( ACTIONEDITOR_OPT_SECRET, ACTIONEDITOR_OPT_SITE_ID, ACTIONEDITOR_OPT_CONNECTION, ACTIONEDITOR_OPT_TOKENS, ACTIONEDITOR_OPT_PENDING, 'actioneditor_refresh_lock' ) as $option ) {
		delete_option( $option );
	}
}

/**
 * Per-role monthly cloud credits: role => non-negative integer. Roles not set have no site limit.
 *
 * @return array<string,int>
 */
function actioneditor_role_credits() {
	$stored = get_option( ACTIONEDITOR_OPT_CREDITS, array() );
	$out    = array();
	foreach ( is_array( $stored ) ? $stored : array() as $role => $credits ) {
		$out[ (string) $role ] = min( ACTIONEDITOR_MAX_CREDITS, absint( $credits ) );
	}
	return $out;
}

/** The address Action Editor sends the admin back to. Registered as the client's only redirect URI. */
function actioneditor_redirect_uri() {
	return admin_url( 'admin-post.php?action=actioneditor_oauth' );
}

/**
 * The site address as Action Editor spells it: lower-case scheme and host, no
 * default port, no trailing slash, the path kept. Sent when connecting, signed
 * into every token as `url`, and answered by the proof route.
 */
function actioneditor_site_url() {
	$parts  = wp_parse_url( home_url() );
	$scheme = isset( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : 'https';
	$host   = isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';
	$port   = isset( $parts['port'] ) ? (int) $parts['port'] : 0;
	if ( ( 'https' === $scheme && 443 === $port ) || ( 'http' === $scheme && 80 === $port ) ) {
		$port = 0;
	}
	$path = isset( $parts['path'] ) ? rtrim( $parts['path'], '/' ) : '';
	return $scheme . '://' . $host . ( $port ? ':' . $port : '' ) . $path;
}

/**
 * Whether the site's address is no longer the one it connected with: a copy of
 * the database on another address (staging), or a site that moved. Nothing is
 * signed and the Action Editor sign-in is not used until an administrator says which.
 */
function actioneditor_site_moved() {
	if ( ! actioneditor_is_connected() ) {
		return false;
	}
	$connection = actioneditor_connection();
	return '' !== $connection['connected_url'] && actioneditor_site_url() !== $connection['connected_url'];
}

/**
 * Account mode as Action Editor names it.
 *
 * @param string $mode site|site_optional|own.
 */
function actioneditor_server_account_mode( $mode ) {
	return 'site_optional' === $mode ? 'site_plus_own' : ( 'own' === $mode ? 'own' : 'site' );
}

/**
 * Role policy for Action Editor: role slug => { monthlyCredits }. Only roles
 * with a number set are sent; every other role has no site limit (the account's plan decides).
 *
 * @return array<string,array{monthlyCredits:int}>
 */
function actioneditor_role_policy() {
	$known  = wp_roles()->get_names();
	$policy = array();
	foreach ( actioneditor_role_credits() as $role => $credits ) {
		if ( isset( $known[ $role ] ) && preg_match( '/^[a-z0-9_-]{1,64}$/', $role ) && count( $policy ) < 50 ) {
			$policy[ $role ] = array( 'monthlyCredits' => $credits );
		}
	}
	return $policy;
}

/** Why the site cannot connect from here, or '' when it can. */
function actioneditor_connect_blocker() {
	$parts = wp_parse_url( actioneditor_site_url() );
	$local = isset( $parts['host'] ) && in_array( $parts['host'], array( 'localhost', '127.0.0.1', '[::1]' ), true );
	if ( 'https' !== ( isset( $parts['scheme'] ) ? $parts['scheme'] : '' ) && ! $local ) {
		return __( 'The site must use https to connect to Action Editor.', 'action-editor' );
	}
	return '';
}

/* ---------------------------------------------------------------------------
 * Talking to Action Editor (only after an administrator chose to connect).
 * ------------------------------------------------------------------------- */

/**
 * One request to Action Editor.
 *
 * @param string $method GET|POST|DELETE.
 * @param string $path   Path on the editor origin.
 * @param array  $args   form (array, form-encoded) | json (array) | bearer (string).
 * @return array{status:int,body:array}|WP_Error
 */
function actioneditor_api( $method, $path, array $args = array() ) {
	$request = array(
		'method'  => $method,
		'timeout' => 20,
		'headers' => array( 'Accept' => 'application/json' ),
	);
	if ( isset( $args['form'] ) ) {
		$request['body'] = $args['form'];
	} elseif ( isset( $args['json'] ) ) {
		$request['headers']['Content-Type'] = 'application/json';
		$request['body']                    = wp_json_encode( $args['json'], JSON_UNESCAPED_SLASHES );
	}
	if ( ! empty( $args['bearer'] ) ) {
		$request['headers']['Authorization'] = 'Bearer ' . $args['bearer'];
	}
	// The origin is the plugin's own constant (or wp-config's), never user input. wp_safe_remote_request
	// refuses loopback hosts, which a local test site pointed at a local editor needs.
	$response = wp_remote_request( actioneditor_origin() . $path, $request );
	if ( is_wp_error( $response ) ) {
		return $response;
	}
	$body = json_decode( wp_remote_retrieve_body( $response ), true );
	return array(
		'status' => (int) wp_remote_retrieve_response_code( $response ),
		'body'   => is_array( $body ) ? $body : array(),
	);
}

/**
 * A readable error from an Action Editor answer.
 *
 * @param array|WP_Error $result   Result of actioneditor_api().
 * @param string         $fallback Message when the answer says nothing.
 */
function actioneditor_api_error( $result, $fallback ) {
	if ( is_wp_error( $result ) ) {
		return new WP_Error( 'actioneditor_network', $fallback . ' ' . $result->get_error_message() );
	}
	$body = $result['body'];
	$code = isset( $body['error'] ) && is_string( $body['error'] ) ? $body['error'] : 'http_' . $result['status'];
	$text = '';
	foreach ( array( 'message', 'error_description' ) as $key ) {
		if ( isset( $body[ $key ] ) && is_string( $body[ $key ] ) ) {
			$text = $body[ $key ];
			break;
		}
	}
	/* translators: 1: what failed, 2: error code, 3: HTTP status. */
	$message = sprintf( __( '%1$s (%2$s, HTTP %3$d)', 'action-editor' ), $fallback, $code, $result['status'] );
	if ( '' !== $text ) {
		$message .= ' ' . sanitize_text_field( $text );
	}
	return new WP_Error( 'actioneditor_' . sanitize_key( $code ), $message, array( 'status' => $result['status'] ) );
}

/**
 * Stores tokens from a token answer.
 *
 * @param array $body Token answer.
 */
function actioneditor_store_tokens( array $body ) {
	update_option(
		ACTIONEDITOR_OPT_TOKENS,
		array(
			'refresh'        => (string) $body['refresh_token'],
			'access'         => (string) $body['access_token'],
			'access_expires' => time() + max( 60, isset( $body['expires_in'] ) ? (int) $body['expires_in'] : 3600 ),
		),
		false
	);
}

/**
 * A usable access token: the stored one while it has a minute left, else a
 * refreshed one. Refresh tokens rotate on use and a reused one revokes the
 * whole grant, so only one refresh runs at a time.
 *
 * @return string|WP_Error
 */
function actioneditor_access_token() {
	if ( actioneditor_site_moved() ) {
		// The sign-in belongs to the address the site connected with; renewing it from a copy would end it there.
		return new WP_Error( 'actioneditor_site_moved', __( 'This site\'s address changed since it connected. Choose what happened under Settings → Action Editor.', 'action-editor' ) );
	}
	$tokens = get_option( ACTIONEDITOR_OPT_TOKENS, array() );
	if ( ! is_array( $tokens ) || empty( $tokens['refresh'] ) ) {
		return new WP_Error( 'actioneditor_no_grant', __( 'This site has no Action Editor sign-in. Connect again.', 'action-editor' ) );
	}
	if ( ! empty( $tokens['access'] ) && (int) $tokens['access_expires'] > time() + 60 ) {
		return (string) $tokens['access'];
	}
	$lock = get_option( 'actioneditor_refresh_lock' );
	if ( $lock && (int) $lock > time() - 30 ) {
		return new WP_Error( 'actioneditor_busy', __( 'Another request is renewing the Action Editor sign-in. Try again in a moment.', 'action-editor' ) );
	}
	update_option( 'actioneditor_refresh_lock', time(), false );
	$connection = actioneditor_connection();
	$result     = actioneditor_api(
		'POST',
		'/api/oauth/token',
		array(
			'form' => array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => $tokens['refresh'],
				'client_id'     => $connection['client_id'],
			),
		)
	);
	if ( ! is_wp_error( $result ) && 200 === $result['status'] && ! empty( $result['body']['access_token'] ) && ! empty( $result['body']['refresh_token'] ) ) {
		actioneditor_store_tokens( $result['body'] );
		delete_option( 'actioneditor_refresh_lock' );
		return (string) $result['body']['access_token'];
	}
	delete_option( 'actioneditor_refresh_lock' );
	$error = actioneditor_api_error( $result, __( 'Action Editor did not renew the sign-in.', 'action-editor' ) );
	if ( ! is_wp_error( $result ) && in_array( $result['status'], array( 400, 401 ), true ) ) {
		// The grant was revoked or expired: only connecting again helps. Launch tokens still work.
		actioneditor_update_connection( array( 'grant_lost' => true ) );
		delete_option( ACTIONEDITOR_OPT_TOKENS );
	}
	return $error;
}

/**
 * POST /api/hosts/connections: connect or update this site. While the request is
 * in flight, the key pair being registered waits under a fresh proof_nonce,
 * so the proof route can answer Action Editor's pull proof for it (and only it).
 *
 * @param string $access     Access token.
 * @param string $secret     Secret key of the pair being registered (the caller wipes it).
 * @param string $public_key Its public key, base64.
 * @param array  $extra      More body fields (rotation_signature).
 * @return array|WP_Error The answer's body.
 */
function actioneditor_post_site( $access, $secret, $public_key, array $extra = array() ) {
	$settings = actioneditor_settings();
	$body     = array(
		'host_app'     => ACTIONEDITOR_HOST_APP,
		'site_url'     => actioneditor_site_url(),
		'public_key'   => $public_key,
		'name'         => wp_strip_all_tags( get_bloginfo( 'name' ) ),
		'account_mode' => actioneditor_server_account_mode( $settings['account_mode'] ),
		// Off unless the admin turns it on: then nobody's cloud work runs on the site owner's plan.
		'site_billing' => ! empty( $settings['site_billing'] ),
	);
	$policy   = actioneditor_role_policy();
	// An empty object, not [], when no role has credits.
	$body['role_policy'] = $policy ? $policy : new stdClass();
	$body['proof_nonce'] = actioneditor_b64url( random_bytes( 24 ) );
	$body                = array_merge( $body, $extra );
	actioneditor_set_pending_key( $secret, $public_key, $body['proof_nonce'] );
	$result = actioneditor_api(
		'POST',
		'/api/hosts/connections',
		array(
			'json'   => $body,
			'bearer' => $access,
		)
	);
	delete_option( ACTIONEDITOR_OPT_PENDING );
	if ( is_wp_error( $result ) || ! in_array( $result['status'], array( 200, 201 ), true ) || empty( $result['body']['connectionId'] ) || ! is_string( $result['body']['connectionId'] ) ) {
		return actioneditor_api_error( $result, __( 'Action Editor did not accept the site.', 'action-editor' ) );
	}
	return $result['body'];
}

/**
 * Records a check's outcome.
 *
 * @param true|WP_Error $outcome Outcome.
 */
function actioneditor_record_check( $outcome ) {
	actioneditor_update_connection(
		array(
			'last_check' => time(),
			'last_ok'    => ! is_wp_error( $outcome ),
			'last_error' => is_wp_error( $outcome ) ? $outcome->get_error_message() : '',
		)
	);
}

/**
 * Sends the current account mode and role credits to Action Editor (after a settings change).
 *
 * @return true|WP_Error
 */
function actioneditor_sync_site() {
	if ( ! actioneditor_is_connected() ) {
		return true;
	}
	$connection = actioneditor_connection();
	$access     = actioneditor_access_token();
	$secret     = actioneditor_secret_key();
	$result     = is_wp_error( $access ) ? $access : actioneditor_post_site( $access, $secret, $connection['public_key'] );
	actioneditor_wipe( $secret );
	if ( is_wp_error( $result ) ) {
		actioneditor_update_connection( array( 'needs_sync' => true ) );
		actioneditor_record_check( $result );
		return $result;
	}
	actioneditor_update_connection(
		array(
			'needs_sync'   => false,
			'account_mode' => isset( $result['accountMode'] ) ? sanitize_key( $result['accountMode'] ) : '',
			'verified'     => ! empty( $result['verified'] ),
			'proof_error'  => actioneditor_proof_error( $result ),
		)
	);
	actioneditor_record_check( true );
	return true;
}

/* ---------------------------------------------------------------------------
 * Notices carried across the redirect back to the settings page.
 * ------------------------------------------------------------------------- */

/**
 * Keeps a notice for the current user's next view of the settings page.
 *
 * @param string $type    success|error|warning.
 * @param string $message Text.
 */
function actioneditor_add_notice( $type, $message ) {
	$key     = 'actioneditor_notice_' . get_current_user_id();
	$notices = get_transient( $key );
	$notices = is_array( $notices ) ? $notices : array();
	$notices[] = array(
		'type'    => $type,
		'message' => $message,
	);
	set_transient( $key, $notices, 5 * MINUTE_IN_SECONDS );
}

/** Prints and clears the current user's notices. */
function actioneditor_print_notices() {
	$key     = 'actioneditor_notice_' . get_current_user_id();
	$notices = get_transient( $key );
	if ( ! is_array( $notices ) ) {
		return;
	}
	delete_transient( $key );
	foreach ( $notices as $notice ) {
		$type = in_array( $notice['type'], array( 'success', 'error', 'warning' ), true ) ? $notice['type'] : 'info';
		printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $type ), esc_html( $notice['message'] ) );
	}
}

/** Back to Settings → Action Editor. */
function actioneditor_back_to_settings() {
	wp_safe_redirect( admin_url( 'options-general.php?page=actioneditor-settings' ) );
	exit;
}

/**
 * Lets wp_safe_redirect() send the admin to the Action Editor origin.
 *
 * @param string[] $hosts Allowed hosts.
 */
function actioneditor_allow_editor_host( $hosts ) {
	$host = wp_parse_url( actioneditor_origin(), PHP_URL_HOST );
	if ( $host ) {
		$hosts[] = $host;
	}
	return $hosts;
}

/** Stops the request unless the user may manage the plugin and the form's nonce is good. */
function actioneditor_require_manage( $nonce_action ) {
	if ( ! current_user_can( 'actioneditor_manage' ) ) {
		wp_die( esc_html__( 'You are not allowed to change Action Editor settings.', 'action-editor' ), 403 );
	}
	check_admin_referer( $nonce_action );
}

/* ---------------------------------------------------------------------------
 * Connect: register, authorize, callback.
 * ------------------------------------------------------------------------- */

add_action( 'admin_post_actioneditor_connect', 'actioneditor_handle_connect' );

/** "Connect to Action Editor": registers the OAuth client and sends the admin to approve. */
function actioneditor_handle_connect() {
	actioneditor_require_manage( 'actioneditor_connect' );
	actioneditor_start_connect( false );
}

add_action( 'admin_post_actioneditor_site_copy', 'actioneditor_handle_site_copy' );

/** "This is a copy": forget the connection here (without telling Action Editor, it is the original's) and connect as a new site. */
function actioneditor_handle_site_copy() {
	actioneditor_require_manage( 'actioneditor_site_copy' );
	actioneditor_forget_connection();
	actioneditor_start_connect( false );
}

add_action( 'admin_post_actioneditor_site_moved', 'actioneditor_handle_site_moved' );

/** "The site moved": connect again with the same key, so Action Editor checks the new address. */
function actioneditor_handle_site_moved() {
	actioneditor_require_manage( 'actioneditor_site_moved' );
	actioneditor_start_connect( true );
}

/**
 * Registers the OAuth client and sends the admin to approve.
 *
 * @param bool $keep_key Keep the current key pair (the site moved) instead of making a new one.
 */
function actioneditor_start_connect( $keep_key ) {
	$blocker = actioneditor_connect_blocker();
	if ( '' !== $blocker ) {
		actioneditor_add_notice( 'error', $blocker );
		actioneditor_back_to_settings();
	}

	$redirect_uri = actioneditor_redirect_uri();
	$result       = actioneditor_api(
		'POST',
		'/api/oauth/register',
		array(
			'json' => array(
				'redirect_uris'              => array( $redirect_uri ),
				/* translators: %s: site name. */
				'client_name'                => substr( sprintf( __( 'WordPress: %s', 'action-editor' ), wp_strip_all_tags( get_bloginfo( 'name' ) ) ), 0, 100 ),
				'client_uri'                 => actioneditor_site_url(),
				'scope'                      => ACTIONEDITOR_OAUTH_SCOPE,
				'grant_types'                => array( 'authorization_code', 'refresh_token' ),
				'response_types'             => array( 'code' ),
				'token_endpoint_auth_method' => 'none',
			),
		)
	);
	if ( is_wp_error( $result ) || 201 !== $result['status'] || empty( $result['body']['client_id'] ) ) {
		actioneditor_add_notice( 'error', actioneditor_api_error( $result, __( 'Action Editor did not register this site.', 'action-editor' ) )->get_error_message() );
		actioneditor_back_to_settings();
	}

	$verifier = actioneditor_b64url( random_bytes( 32 ) );
	$state    = actioneditor_b64url( random_bytes( 24 ) );
	set_transient(
		'actioneditor_oauth_' . get_current_user_id(),
		array(
			'state'        => $state,
			'verifier'     => $verifier,
			'client_id'    => (string) $result['body']['client_id'],
			'redirect_uri' => $redirect_uri,
			'origin'       => actioneditor_origin(),
			'keep_key'     => $keep_key && actioneditor_is_connected(),
		),
		10 * MINUTE_IN_SECONDS
	);
	$url = add_query_arg(
		rawurlencode_deep(
			array(
				'response_type'         => 'code',
				'client_id'             => (string) $result['body']['client_id'],
				'redirect_uri'          => $redirect_uri,
				'scope'                 => ACTIONEDITOR_OAUTH_SCOPE,
				'state'                 => $state,
				'code_challenge'        => actioneditor_b64url( hash( 'sha256', $verifier, true ) ),
				'code_challenge_method' => 'S256',
			)
		),
		actioneditor_origin() . '/api/oauth/authorize'
	);
	add_filter( 'allowed_redirect_hosts', 'actioneditor_allow_editor_host' );
	wp_safe_redirect( $url );
	exit;
}

add_action( 'admin_post_actioneditor_oauth', 'actioneditor_handle_oauth_callback' );
add_action( 'admin_post_nopriv_actioneditor_oauth', 'actioneditor_handle_oauth_signed_out' );

/** The callback reached without a WordPress sign-in. */
function actioneditor_handle_oauth_signed_out() {
	wp_die( esc_html__( 'Sign in to WordPress, then connect to Action Editor again from Settings → Action Editor.', 'action-editor' ), 401 );
}

/**
 * Makes a key pair: array( secret 64 bytes, public base64 ).
 *
 * @return array{0:string,1:string}|WP_Error
 */
function actioneditor_new_key_pair() {
	try {
		$pair   = sodium_crypto_sign_keypair();
		$secret = sodium_crypto_sign_secretkey( $pair );
		$public = sodium_crypto_sign_publickey( $pair );
		actioneditor_wipe( $pair );
	} catch ( Exception $e ) {
		return new WP_Error( 'actioneditor_keys', __( 'The site could not make a signing key.', 'action-editor' ) );
	}
	return array( $secret, base64_encode( $public ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the public key's wire format.
}

/**
 * Stores a secret key (base64, autoload off).
 *
 * @param string $secret 64-byte secret key; wiped afterwards.
 */
function actioneditor_store_secret( &$secret ) {
	update_option( ACTIONEDITOR_OPT_SECRET, base64_encode( $secret ), false ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- key storage.
	actioneditor_wipe( $secret );
}

/** Action Editor sent the admin back: code → tokens → key pair → site. */
function actioneditor_handle_oauth_callback() {
	if ( ! current_user_can( 'actioneditor_manage' ) ) {
		wp_die( esc_html__( 'You are not allowed to change Action Editor settings.', 'action-editor' ), 403 );
	}
	$key     = 'actioneditor_oauth_' . get_current_user_id();
	$pending = get_transient( $key );
	delete_transient( $key );
	// The state parameter is this flow's CSRF check (a nonce cannot survive the trip to Action Editor and back).
	// phpcs:disable WordPress.Security.NonceVerification.Recommended
	$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
	$code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
	$error = isset( $_GET['error'] ) ? sanitize_key( wp_unslash( $_GET['error'] ) ) : '';
	$iss   = isset( $_GET['iss'] ) ? esc_url_raw( wp_unslash( $_GET['iss'] ) ) : '';
	// phpcs:enable
	if ( ! is_array( $pending ) || '' === $state || ! hash_equals( $pending['state'], $state ) ) {
		// The same answer loaded a second time (a browser or proxy repeating the redirect; WordPress
		// Playground's auto-login does): the first visit already handled it and left its own notice.
		$seen = get_transient( $key . '_seen' );
		if ( '' !== $state && is_string( $seen ) && hash_equals( $seen, $state ) ) {
			actioneditor_back_to_settings();
		}
		actioneditor_add_notice( 'error', __( 'That connection attempt expired or did not start here. Press Connect again.', 'action-editor' ) );
		actioneditor_back_to_settings();
	}
	// Set before the slow exchange below, so a repeat arriving meanwhile is recognised too.
	set_transient( $key . '_seen', $state, 10 * MINUTE_IN_SECONDS );
	if ( $pending['origin'] !== actioneditor_origin() || ( '' !== $iss && untrailingslashit( $iss ) !== $pending['origin'] ) ) {
		actioneditor_add_notice( 'error', __( 'The answer did not come from the Action Editor this site connects to.', 'action-editor' ) );
		actioneditor_back_to_settings();
	}
	if ( '' !== $error || '' === $code ) {
		$message = 'access_denied' === $error ? __( 'The connection was not approved.', 'action-editor' ) : __( 'Action Editor did not approve the connection.', 'action-editor' ) . ( $error ? ' (' . $error . ')' : '' );
		actioneditor_add_notice( 'error', $message );
		actioneditor_back_to_settings();
	}

	$result = actioneditor_api(
		'POST',
		'/api/oauth/token',
		array(
			'form' => array(
				'grant_type'    => 'authorization_code',
				'code'          => $code,
				'client_id'     => $pending['client_id'],
				'redirect_uri'  => $pending['redirect_uri'],
				'code_verifier' => $pending['verifier'],
			),
		)
	);
	if ( is_wp_error( $result ) || 200 !== $result['status'] || empty( $result['body']['access_token'] ) || empty( $result['body']['refresh_token'] ) ) {
		actioneditor_add_notice( 'error', actioneditor_api_error( $result, __( 'Action Editor did not hand over the sign-in.', 'action-editor' ) )->get_error_message() );
		actioneditor_back_to_settings();
	}
	$access  = (string) $result['body']['access_token'];
	$refresh = (string) $result['body']['refresh_token'];

	if ( ! empty( $pending['keep_key'] ) && actioneditor_is_connected() ) {
		// The site moved: the same key, proved again at the new address.
		$old    = actioneditor_connection();
		$secret = actioneditor_secret_key();
		$public = $old['public_key'];
	} else {
		$pair = actioneditor_new_key_pair();
		if ( is_wp_error( $pair ) ) {
			actioneditor_revoke( $refresh, $pending['client_id'] );
			actioneditor_add_notice( 'error', $pair->get_error_message() );
			actioneditor_back_to_settings();
		}
		list( $secret, $public ) = $pair;
		// Connecting again over an existing connection replaces its key: the old key vouches for the new one.
		$extra = actioneditor_is_connected() ? array( 'rotation_signature' => actioneditor_rotation_sig( $public ) ) : array();
	}
	$site = actioneditor_post_site( $access, $secret, $public, isset( $extra ) ? $extra : array() );
	if ( is_wp_error( $site ) ) {
		actioneditor_wipe( $secret );
		actioneditor_revoke( $refresh, $pending['client_id'] );
		actioneditor_add_notice( 'error', $site->get_error_message() );
		actioneditor_back_to_settings();
	}

	actioneditor_store_secret( $secret );
	update_option( ACTIONEDITOR_OPT_SITE_ID, sanitize_text_field( $site['connectionId'] ), false );
	actioneditor_store_tokens( $result['body'] );
	update_option(
		ACTIONEDITOR_OPT_CONNECTION,
		array(
			'public_key'   => $public,
			'client_id'    => $pending['client_id'],
			'site_url'      => isset( $site['externalId'] ) ? esc_url_raw( $site['externalId'] ) : actioneditor_site_url(),
			'connected_url' => actioneditor_site_url(),
			'verified'      => ! empty( $site['verified'] ),
			'proof_error'   => actioneditor_proof_error( $site ),
			'name'         => isset( $site['name'] ) ? sanitize_text_field( (string) $site['name'] ) : '',
			'account_mode' => isset( $site['accountMode'] ) ? sanitize_key( $site['accountMode'] ) : '',
			'connected_by' => get_current_user_id(),
			'connected_at' => time(),
			'last_check'   => time(),
			'last_ok'      => true,
			'last_error'   => '',
			'needs_sync'   => false,
			'grant_lost'   => false,
		),
		false
	);
	$message = __( 'Connected to Action Editor.', 'action-editor' );
	if ( ! empty( $site['ownerChanged'] ) ) {
		$message .= ' ' . __( 'This site was connected to another Action Editor account before; it now belongs to the account that approved this connection.', 'action-editor' );
	}
	actioneditor_add_notice( 'success', $message );
	actioneditor_back_to_settings();
}

/**
 * Revokes a refresh token (and with it the grant). Best effort.
 *
 * @param string $refresh   Refresh token.
 * @param string $client_id OAuth client.
 * @return true|WP_Error
 */
function actioneditor_revoke( $refresh, $client_id ) {
	$result = actioneditor_api(
		'POST',
		'/api/oauth/revoke',
		array(
			'form' => array(
				'token'           => $refresh,
				'token_type_hint' => 'refresh_token',
				'client_id'       => $client_id,
			),
		)
	);
	return ( ! is_wp_error( $result ) && 200 === $result['status'] ) ? true : actioneditor_api_error( $result, __( 'Action Editor did not revoke the sign-in.', 'action-editor' ) );
}

/* ---------------------------------------------------------------------------
 * Disconnect, rotate key, check.
 * ------------------------------------------------------------------------- */

add_action( 'admin_post_actioneditor_disconnect', 'actioneditor_handle_disconnect' );

/** Disconnect: tell Action Editor, revoke the sign-in, delete the key and tokens here. */
function actioneditor_handle_disconnect() {
	actioneditor_require_manage( 'actioneditor_disconnect' );
	$connection = actioneditor_connection();
	$site_id    = actioneditor_site_id();
	$problems   = array();
	$access     = actioneditor_access_token();
	if ( is_wp_error( $access ) ) {
		$problems[] = $access->get_error_message();
	} elseif ( '' !== $site_id ) {
		$result = actioneditor_api( 'DELETE', '/api/hosts/connections?connectionId=' . rawurlencode( $site_id ), array( 'bearer' => $access ) );
		if ( is_wp_error( $result ) || 200 !== $result['status'] ) {
			$problems[] = actioneditor_api_error( $result, __( 'Action Editor did not disconnect the site.', 'action-editor' ) )->get_error_message();
		}
	}
	$tokens = get_option( ACTIONEDITOR_OPT_TOKENS, array() );
	if ( is_array( $tokens ) && ! empty( $tokens['refresh'] ) ) {
		$revoked = actioneditor_revoke( $tokens['refresh'], $connection['client_id'] );
		if ( is_wp_error( $revoked ) ) {
			$problems[] = $revoked->get_error_message();
		}
	}
	actioneditor_forget_connection();
	if ( $problems ) {
		actioneditor_add_notice( 'warning', __( 'Disconnected on this site, and its signing key is deleted, so it can no longer sign anyone in. Action Editor could not be told:', 'action-editor' ) . ' ' . implode( ' ', $problems ) );
	} else {
		actioneditor_add_notice( 'success', __( 'Disconnected from Action Editor. The signing key and sign-in are deleted from this site.', 'action-editor' ) );
	}
	actioneditor_back_to_settings();
}

add_action( 'admin_post_actioneditor_rotate', 'actioneditor_handle_rotate' );

/** Rotate key: a new key pair, registered with Action Editor before the old one is replaced. */
function actioneditor_handle_rotate() {
	actioneditor_require_manage( 'actioneditor_rotate' );
	if ( ! actioneditor_is_connected() ) {
		actioneditor_back_to_settings();
	}
	$access = actioneditor_access_token();
	$pair   = is_wp_error( $access ) ? $access : actioneditor_new_key_pair();
	if ( is_wp_error( $pair ) ) {
		actioneditor_record_check( $pair );
		actioneditor_add_notice( 'error', $pair->get_error_message() );
		actioneditor_back_to_settings();
	}
	list( $secret, $public ) = $pair;
	$site                    = actioneditor_post_site( $access, $secret, $public, array( 'rotation_signature' => actioneditor_rotation_sig( $public ) ) );
	if ( is_wp_error( $site ) ) {
		actioneditor_wipe( $secret );
		actioneditor_record_check( $site );
		actioneditor_add_notice( 'error', __( 'The key was not changed.', 'action-editor' ) . ' ' . $site->get_error_message() );
		actioneditor_back_to_settings();
	}
	actioneditor_store_secret( $secret );
	actioneditor_update_connection(
		array(
			'public_key'  => $public,
			'needs_sync'  => false,
			'verified'    => ! empty( $site['verified'] ),
			'proof_error' => actioneditor_proof_error( $site ),
		)
	);
	actioneditor_record_check( true );
	actioneditor_add_notice( 'success', __( 'New signing key in use. Editor windows opened before now keep working until their session ends.', 'action-editor' ) );
	actioneditor_back_to_settings();
}

add_action( 'admin_post_actioneditor_check', 'actioneditor_handle_check' );

/** Check connection: renews the sign-in (and sends settings Action Editor has not received yet). */
function actioneditor_handle_check() {
	actioneditor_require_manage( 'actioneditor_check' );
	$connection = actioneditor_connection();
	if ( $connection['needs_sync'] || ! $connection['verified'] ) {
		// Sending the site again also has Action Editor check the address again.
		$outcome = actioneditor_sync_site();
	} else {
		$tokens = get_option( ACTIONEDITOR_OPT_TOKENS, array() );
		if ( is_array( $tokens ) ) {
			// Ask for a new access token even if the stored one is fresh: that is the check.
			$tokens['access_expires'] = 0;
			update_option( ACTIONEDITOR_OPT_TOKENS, $tokens, false );
		}
		$access  = actioneditor_access_token();
		$outcome = is_wp_error( $access ) ? $access : true;
		actioneditor_record_check( $outcome );
	}
	if ( is_wp_error( $outcome ) ) {
		actioneditor_add_notice( 'error', $outcome->get_error_message() );
	} elseif ( ! actioneditor_connection()['verified'] ) {
		actioneditor_add_notice( 'warning', __( 'The connection works, but Action Editor still could not reach this site to check its address.', 'action-editor' ) );
	} else {
		actioneditor_add_notice( 'success', __( 'The connection to Action Editor works.', 'action-editor' ) );
	}
	actioneditor_back_to_settings();
}

/* ---------------------------------------------------------------------------
 * Settings changes reach Action Editor.
 * ------------------------------------------------------------------------- */

add_action( 'update_option_' . ACTIONEDITOR_OPTION, 'actioneditor_settings_changed', 10, 2 );
add_action( 'add_option_' . ACTIONEDITOR_OPTION, 'actioneditor_settings_added', 10, 2 );

/**
 * The first save of the settings adds the option instead of updating it; before it the mode was the default.
 *
 * @param string $option Option name.
 * @param mixed  $value  Saved value.
 */
function actioneditor_settings_added( $option, $value ) {
	unset( $option );
	actioneditor_settings_changed( array( 'account_mode' => 'site' ), $value );
}

/**
 * A changed account mode or site billing is sent to Action Editor while connected.
 *
 * @param mixed $old_value Before.
 * @param mixed $new_value After.
 */
function actioneditor_settings_changed( $old_value, $new_value ) {
	$old = is_array( $old_value ) && isset( $old_value['account_mode'] ) ? $old_value['account_mode'] : 'site';
	$new = is_array( $new_value ) && isset( $new_value['account_mode'] ) ? $new_value['account_mode'] : 'site';
	$old_billing = is_array( $old_value ) && ! empty( $old_value['site_billing'] );
	$new_billing = is_array( $new_value ) && ! empty( $new_value['site_billing'] );
	if ( ( $old === $new && $old_billing === $new_billing ) || ! actioneditor_is_connected() ) {
		return;
	}
	$outcome = actioneditor_sync_site();
	if ( is_wp_error( $outcome ) ) {
		actioneditor_add_notice( 'error', __( 'Saved here, but Action Editor has not received the new account mode yet:', 'action-editor' ) . ' ' . $outcome->get_error_message() );
	} else {
		actioneditor_add_notice( 'success', __( 'Action Editor received the new account mode.', 'action-editor' ) );
	}
}

/* ---------------------------------------------------------------------------
 * Status panel.
 * ------------------------------------------------------------------------- */

/** The Connection section of Settings → Action Editor. Makes no request to Action Editor. */
function actioneditor_render_connection_panel() {
	$connection  = actioneditor_connection();
	$date_format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
	$post_url    = admin_url( 'admin-post.php' );
	echo '<h2>' . esc_html__( 'Connection', 'action-editor' ) . '</h2>';

	if ( ! actioneditor_is_connected() ) {
		$blocker = actioneditor_connect_blocker();
		echo '<p>' . esc_html__( 'Not connected. Editing in the browser works without a connection. Connecting lets users with the Cloud work capability run cloud work on your Action Editor plan (or on their own account, if the account mode allows it).', 'action-editor' ) . '</p>';
		echo '<p class="description">' . esc_html__( 'Until you press Connect, this plugin makes no request to Action Editor. Pressing it is your consent: the site registers itself with Action Editor and you approve the connection there. Action Editor then receives this site\'s address and name, a public signing key, the account mode, and the role names with their monthly credit numbers. When a user opens the editor afterwards, the editor receives a signed note with their WordPress user id, role and Action Editor capability names (and their display name, only when they link their own account).', 'action-editor' ) . '</p>';
		if ( '' !== $blocker ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $blocker ) . '</p></div>';
			return;
		}
		echo '<form method="post" action="' . esc_url( $post_url ) . '">';
		echo '<input type="hidden" name="action" value="actioneditor_connect">';
		wp_nonce_field( 'actioneditor_connect' );
		submit_button( __( 'Connect to Action Editor', 'action-editor' ), 'primary', 'submit', false );
		echo '</form>';
		return;
	}

	$by   = $connection['connected_by'] ? get_userdata( (int) $connection['connected_by'] ) : false;
	$mode = actioneditor_account_modes();
	echo '<table class="form-table" role="presentation"><tbody>';
	printf(
		'<tr><th scope="row">%s</th><td>%s</td></tr>',
		esc_html__( 'Status', 'action-editor' ),
		esc_html( actioneditor_connection_status_text( $connection ) )
	);
	printf(
		'<tr><th scope="row">%s</th><td>%s</td></tr>',
		esc_html__( 'Connected by', 'action-editor' ),
		esc_html(
			sprintf(
				/* translators: 1: WordPress user, 2: date. */
				__( '%1$s on %2$s, approving with their Action Editor account', 'action-editor' ),
				$by ? $by->display_name : __( 'a former user', 'action-editor' ),
				wp_date( $date_format, (int) $connection['connected_at'] )
			)
		)
	);
	printf( '<tr><th scope="row">%s</th><td><code>%s</code></td></tr>', esc_html__( 'Site id', 'action-editor' ), esc_html( actioneditor_site_id() ) );
	printf( '<tr><th scope="row">%s</th><td>%s</td></tr>', esc_html__( 'Site address', 'action-editor' ), esc_html( $connection['site_url'] ) );
	printf( '<tr><th scope="row">%s</th><td><code>%s</code></td></tr>', esc_html__( 'Public key', 'action-editor' ), esc_html( $connection['public_key'] ) );
	$settings = actioneditor_settings();
	printf(
		'<tr><th scope="row">%s</th><td>%s%s</td></tr>',
		esc_html__( 'Account mode', 'action-editor' ),
		esc_html( isset( $mode[ $settings['account_mode'] ] ) ? $mode[ $settings['account_mode'] ] : $settings['account_mode'] ),
		$connection['needs_sync'] ? ' <strong>' . esc_html__( '(not yet received by Action Editor: press Check connection)', 'action-editor' ) . '</strong>' : ''
	);
	$last = $connection['last_check']
		? sprintf(
			/* translators: 1: date, 2: outcome. */
			__( '%1$s: %2$s', 'action-editor' ),
			wp_date( $date_format, (int) $connection['last_check'] ),
			$connection['last_ok'] ? __( 'working', 'action-editor' ) : $connection['last_error']
		)
		: __( 'Never', 'action-editor' );
	printf( '<tr><th scope="row">%s</th><td>%s</td></tr>', esc_html__( 'Last check', 'action-editor' ), esc_html( $last ) );
	echo '</tbody></table>';

	echo '<p class="actioneditor-connection-actions">';
	foreach (
		array(
			'actioneditor_check'      => __( 'Check connection', 'action-editor' ),
			'actioneditor_rotate'     => __( 'Rotate key', 'action-editor' ),
			'actioneditor_disconnect' => __( 'Disconnect', 'action-editor' ),
		) as $action => $label
	) {
		if ( ( $connection['grant_lost'] || actioneditor_site_moved() ) && 'actioneditor_disconnect' !== $action ) {
			continue;
		}
		if ( 'actioneditor_disconnect' === $action && actioneditor_site_moved() ) {
			continue; // Disconnecting from a copy would disconnect the original.
		}
		if ( 'actioneditor_check' === $action && ! $connection['verified'] ) {
			$label = __( 'Re-check', 'action-editor' );
		}
		echo '<form method="post" action="' . esc_url( $post_url ) . '" style="display:inline-block;margin-right:8px">';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		wp_nonce_field( $action );
		submit_button( $label, 'actioneditor_disconnect' === $action ? 'delete' : 'secondary', 'submit', false );
		echo '</form>';
	}
	if ( actioneditor_site_moved() ) {
		actioneditor_render_moved_choices();
	} elseif ( $connection['grant_lost'] ) {
		echo '<form method="post" action="' . esc_url( $post_url ) . '" style="display:inline-block">';
		echo '<input type="hidden" name="action" value="actioneditor_connect">';
		wp_nonce_field( 'actioneditor_connect' );
		submit_button( __( 'Connect again', 'action-editor' ), 'primary', 'submit', false );
		echo '</form>';
	}
	echo '</p>';
}

/**
 * The status line of the connection panel.
 *
 * @param array $connection Connection record.
 */
function actioneditor_connection_status_text( array $connection ) {
	if ( actioneditor_site_moved() ) {
		/* translators: 1: address the site connected with, 2: current address. */
		return sprintf( __( 'Paused: this site connected as %1$s but its address is now %2$s. Nothing is signed until you choose below.', 'action-editor' ), $connection['connected_url'], actioneditor_site_url() );
	}
	if ( $connection['grant_lost'] ) {
		return __( 'Connected, but the Action Editor sign-in has ended (revoked or expired). Users still open the editor with this site\'s key; connect again to change settings or the key.', 'action-editor' );
	}
	if ( ! $connection['verified'] ) {
		$text = __( 'Connected, not verified: Action Editor could not reach this site to check its address (for example a local or private site). Free and site-account work runs; users cannot link their own Action Editor accounts until the address is verified. Press Re-check once the site is reachable.', 'action-editor' );
		if ( '' !== $connection['proof_error'] ) {
			/* translators: %s: reason Action Editor gave. */
			$text .= ' ' . sprintf( __( 'Action Editor said: %s', 'action-editor' ), $connection['proof_error'] );
		}
		return $text;
	}
	return __( 'Connected and verified', 'action-editor' );
}

/** The two choices when the site's address changed since it connected. */
function actioneditor_render_moved_choices() {
	$post_url = admin_url( 'admin-post.php' );
	foreach (
		array(
			'actioneditor_site_copy'  => __( 'This is a copy: connect as a new site', 'action-editor' ),
			'actioneditor_site_moved' => __( 'The site moved: prove the new address', 'action-editor' ),
		) as $action => $label
	) {
		echo '<form method="post" action="' . esc_url( $post_url ) . '" style="display:inline-block;margin-right:8px">';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		wp_nonce_field( $action );
		submit_button( $label, 'actioneditor_site_moved' === $action ? 'primary' : 'secondary', 'submit', false );
		echo '</form>';
	}
}

add_action( 'admin_notices', 'actioneditor_site_moved_notice' );

/** Tells managers on every wp-admin screen that signing is paused because the address changed. */
function actioneditor_site_moved_notice() {
	if ( ! current_user_can( 'actioneditor_manage' ) || ! actioneditor_site_moved() ) {
		return;
	}
	$connection = actioneditor_connection();
	echo '<div class="notice notice-warning"><p>';
	echo esc_html(
		sprintf(
			/* translators: 1: address the site connected with, 2: current address. */
			__( 'Action Editor: this site connected as %1$s, but its address is now %2$s. Cloud work is paused until you choose: is this a copy of that site (for example staging), or did the site move?', 'action-editor' ),
			$connection['connected_url'],
			actioneditor_site_url()
		)
	);
	echo '</p><p>';
	actioneditor_render_moved_choices();
	echo '</p></div>';
}

/**
 * The string the CURRENT key signs when the key changes:
 * "ae-host-rotate-v1\n{connection id}\n{site url}\n{new public key}".
 *
 * @param string $site_id        Site id.
 * @param string $site_url       actioneditor_site_url().
 * @param string $new_public_key New public key, base64.
 */
function actioneditor_rotation_message( $site_id, $site_url, $new_public_key ) {
	return "ae-host-rotate-v1\n" . $site_id . "\n" . $site_url . "\n" . $new_public_key;
}

/**
 * Why Action Editor could not verify the site, from a connect answer.
 *
 * @param array $answer Answer body.
 */
function actioneditor_proof_error( array $answer ) {
	return ( empty( $answer['verified'] ) && isset( $answer['proofError'] ) && is_string( $answer['proofError'] ) ) ? sanitize_text_field( $answer['proofError'] ) : '';
}

/**
 * Keeps the key pair being registered, under the proof_nonce sent with it, for
 * the proof route (autoload off, per site, five minutes at most; deleted when
 * the registering request returns).
 *
 * @param string $secret Secret key (not wiped here).
 * @param string $public Public key, base64.
 * @param string $nonce  proof_nonce.
 */
function actioneditor_set_pending_key( $secret, $public, $nonce ) {
	update_option(
		ACTIONEDITOR_OPT_PENDING,
		array(
			'secret'  => base64_encode( $secret ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- key storage.
			'public'  => $public,
			'nonce'   => $nonce,
			'expires' => time() + 5 * MINUTE_IN_SECONDS,
		),
		false
	);
}

/**
 * The key the proof route answers with: only a key being registered right now,
 * and only for the proof_nonce it was sent with. Never the connected key on its
 * own, or anyone could make the site sign a proof for its key.
 *
 * @param string $nonce The n parameter.
 * @return array{0:string,1:string}|null Secret (caller wipes) and public key.
 */
function actioneditor_proof_key( $nonce ) {
	$pending = get_option( ACTIONEDITOR_OPT_PENDING );
	if ( ! is_array( $pending ) || empty( $pending['nonce'] ) || (int) $pending['expires'] <= time() || ! hash_equals( (string) $pending['nonce'], (string) $nonce ) ) {
		return null;
	}
	$secret = base64_decode( (string) $pending['secret'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- stored key bytes.
	return ( is_string( $secret ) && 64 === strlen( $secret ) ) ? array( $secret, (string) $pending['public'] ) : null;
}

/**
 * The string the proof signs: "ae-host-proof-v1\n{c}\n{site url}\n{public key}".
 *
 * @param string $challenge  The challenge Action Editor sent.
 * @param string $site_url   actioneditor_site_url().
 * @param string $public_key Base64 public key.
 */
function actioneditor_proof_message( $challenge, $site_url, $public_key ) {
	return "ae-host-proof-v1\n" . $challenge . "\n" . $site_url . "\n" . $public_key;
}

add_action( 'rest_api_init', 'actioneditor_register_proof_route' );

/** GET /proof?c=&n=: public, so Action Editor can check that this address holds the key being registered. */
function actioneditor_register_proof_route() {
	register_rest_route(
		ACTIONEDITOR_REST_NS,
		'/proof',
		array(
			'methods'             => 'GET',
			// Public on purpose: it only signs a fixed-format statement about this site's address and public key.
			'permission_callback' => '__return_true',
			'callback'            => 'actioneditor_rest_proof',
			'args'                => array(
				'c' => array(
					'type'     => 'string',
					'required' => true,
					'pattern'  => '^[A-Za-z0-9_-]{16,128}$',
				),
				'n' => array(
					'type'     => 'string',
					'required' => true,
					'pattern'  => '^[A-Za-z0-9_-]{22,128}$',
				),
			),
		)
	);
}

/**
 * GET /proof.
 *
 * @param WP_REST_Request $request Request.
 */
function actioneditor_rest_proof( WP_REST_Request $request ) {
	$challenge = (string) $request['c'];
	$key       = actioneditor_proof_key( (string) $request['n'] );
	if ( ! $key || ! preg_match( '/^[A-Za-z0-9_-]{16,128}$/', $challenge ) ) {
		return new WP_Error( 'actioneditor_not_connected', __( 'This site is not connected to Action Editor.', 'action-editor' ), array( 'status' => 404 ) );
	}
	list( $secret, $public ) = $key;
	$site_url                = actioneditor_site_url();
	try {
		$sig = sodium_crypto_sign_detached( actioneditor_proof_message( $challenge, $site_url, $public ), $secret );
	} catch ( Exception $e ) {
		actioneditor_wipe( $secret );
		return new WP_Error( 'actioneditor_sign_failed', __( 'The site could not sign.', 'action-editor' ), array( 'status' => 500 ) );
	}
	actioneditor_wipe( $secret );
	$response = new WP_REST_Response(
		array(
			'sig'        => actioneditor_b64url( $sig ),
			'public_key' => $public,
			'site_url'   => $site_url,
			'blog_id'    => get_current_blog_id(),
		)
	);
	$response->header( 'Cache-Control', 'no-store' );
	return $response;
}

/**
 * The current (old) key's signature over a new public key, for a key change.
 *
 * @param string $new_public_key New public key, base64.
 * @return string base64url signature, or '' when there is no old key.
 */
function actioneditor_rotation_sig( $new_public_key ) {
	$old_secret = actioneditor_secret_key();
	if ( ! $old_secret ) {
		return '';
	}
	try {
		$sig = actioneditor_b64url( sodium_crypto_sign_detached( actioneditor_rotation_message( actioneditor_site_id(), actioneditor_site_url(), $new_public_key ), $old_secret ) );
	} catch ( Exception $e ) {
		$sig = '';
	}
	actioneditor_wipe( $old_secret );
	return $sig;
}
