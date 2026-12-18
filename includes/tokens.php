<?php
/**
 * Site-signed tokens: launch tokens (which user opens the editor, at what
 * tier) and link tokens (a user asks to use their own Action Editor account).
 *
 * Format: base64url(JSON payload) "." base64url(Ed25519 signature over the
 * first segment). The secret key never leaves this site; Action Editor holds
 * only the public key sent when the site connected.
 *
 * @package ActionEditor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Seconds a launch or link token lives (Action Editor accepts at most 300). */
define( 'ACTIONEDITOR_TOKEN_TTL', 120 );

/**
 * Base64url without padding.
 *
 * @param string $bytes Raw bytes.
 */
function actioneditor_b64url( $bytes ) {
	return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- token encoding, not obfuscation.
}

/**
 * Wipes a secret from memory where PHP can (ext/sodium). sodium_compat cannot
 * wipe memory and throws, so there it is only dropped.
 *
 * @param string $secret Secret, by reference.
 */
function actioneditor_wipe( &$secret ) {
	if ( extension_loaded( 'sodium' ) && is_string( $secret ) ) {
		try {
			sodium_memzero( $secret );
		} catch ( Exception $e ) {
			unset( $e );
		}
	}
	$secret = null;
}

/** The plugin capabilities a user has, as sent in a token. */
function actioneditor_token_caps( WP_User $user ) {
	$caps = array();
	foreach ( actioneditor_capability_names() as $cap ) {
		if ( $user->has_cap( $cap ) ) {
			$caps[] = $cap;
		}
	}
	return $caps;
}

/**
 * A user's primary role as sent in a token.
 *
 * @param WP_User|null $user User, or null for a visitor.
 */
function actioneditor_token_role( $user ) {
	if ( ! $user ) {
		return 'visitor';
	}
	$roles = array_values( (array) $user->roles );
	$role  = $roles ? (string) $roles[0] : '';
	return '' !== $role ? substr( $role, 0, 64 ) : 'none';
}

/**
 * The tier a user may launch at, whatever was asked for. A request can only
 * lower the tier the settings allow, never raise it:
 *  - "site" mode: "site" when the user may do cloud work and the site pays
 *    (site billing on), else "free";
 *  - "own" mode: "own" (the user's own account pays, when linked);
 *  - "site_optional": "own" when asked for, else as "site" mode.
 * Visitors are always "free".
 *
 * @param WP_User|null $user      User, or null for a visitor.
 * @param string       $requested '' (no preference), free, site or own.
 * @return string free|site|own
 */
function actioneditor_allowed_tier( $user, $requested = '' ) {
	if ( ! $user || ! $user->ID || 'free' === $requested ) {
		return 'free';
	}
	$settings = actioneditor_settings();
	$cloud    = $user->has_cap( 'actioneditor_use_cloud' );
	$site     = $cloud && ! empty( $settings['site_billing'] ) ? 'site' : 'free';
	switch ( $settings['account_mode'] ) {
		case 'own':
			return 'own';
		case 'site_optional':
			return 'own' === $requested ? 'own' : $site;
		default:
			return $site;
	}
}

/**
 * Signs a payload with the site's secret key.
 *
 * @param array $payload Claims.
 * @return string|WP_Error
 */
function actioneditor_sign_token( array $payload ) {
	if ( actioneditor_site_moved() ) {
		return new WP_Error( 'actioneditor_site_moved', __( 'This site\'s address changed since it connected to Action Editor. An administrator must confirm the new address under Settings → Action Editor.', 'action-editor' ), array( 'status' => 409 ) );
	}
	$secret = actioneditor_secret_key();
	if ( ! $secret ) {
		return new WP_Error( 'actioneditor_not_connected', __( 'This site is not connected to Action Editor.', 'action-editor' ), array( 'status' => 404 ) );
	}
	$body = actioneditor_b64url( wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	try {
		$sig = sodium_crypto_sign_detached( $body, $secret );
	} catch ( Exception $e ) {
		actioneditor_wipe( $secret );
		return new WP_Error( 'actioneditor_sign_failed', __( 'The site could not sign a token.', 'action-editor' ), array( 'status' => 500 ) );
	}
	actioneditor_wipe( $secret );
	return $body . '.' . actioneditor_b64url( $sig );
}

/**
 * The claims every site token carries.
 *
 * @param WP_User|null $user User, or null for a visitor.
 * @param string       $tier free|site|own.
 */
function actioneditor_token_claims( $user, $tier ) {
	$now = time();
	return array(
		'app'  => ACTIONEDITOR_HOST_APP,
		'iss'  => (string) actioneditor_site_id(),
		'url'  => actioneditor_site_url(),
		'sub'  => $user ? (string) $user->ID : '0',
		'role' => actioneditor_token_role( $user ),
		'caps' => $user ? actioneditor_token_caps( $user ) : array(),
		'tier' => $tier,
		'aud'  => actioneditor_origin(),
		'iat'  => $now,
		'exp'  => $now + ACTIONEDITOR_TOKEN_TTL,
		'jti'  => actioneditor_b64url( random_bytes( 18 ) ),
	);
}

/**
 * A launch token for a user (or 0 for a visitor).
 *
 * @param WP_User|int $user      User, or 0 for a visitor.
 * @param string      $requested Tier asked for ('' = no preference); lowered to what the settings allow.
 * @return string|WP_Error
 */
function actioneditor_sign_launch_token( $user, $requested = '' ) {
	$user = ( $user instanceof WP_User && $user->exists() ) ? $user : null;
	if ( ! actioneditor_is_connected() ) {
		return new WP_Error( 'actioneditor_not_connected', __( 'This site is not connected to Action Editor.', 'action-editor' ), array( 'status' => 404 ) );
	}
	return actioneditor_sign_token( actioneditor_token_claims( $user, actioneditor_allowed_tier( $user, $requested ) ) );
}

/**
 * A link token (purpose "link") for a signed-in user.
 *
 * @param WP_User $user User.
 * @return string|WP_Error
 */
function actioneditor_sign_link_token( WP_User $user ) {
	if ( ! actioneditor_is_connected() ) {
		return new WP_Error( 'actioneditor_not_connected', __( 'This site is not connected to Action Editor.', 'action-editor' ), array( 'status' => 404 ) );
	}
	if ( ! $user->exists() ) {
		return new WP_Error( 'actioneditor_forbidden', __( 'Sign in to link an Action Editor account.', 'action-editor' ), array( 'status' => 403 ) );
	}
	$settings = actioneditor_settings();
	if ( 'site' === $settings['account_mode'] ) {
		return new WP_Error( 'actioneditor_linking_disabled', __( 'This site uses its own Action Editor account for everyone, so personal accounts cannot be linked.', 'action-editor' ), array( 'status' => 403 ) );
	}
	$connection = actioneditor_connection();
	if ( ! $connection['verified'] ) {
		return new WP_Error( 'actioneditor_site_unverified', __( 'Action Editor has not verified this site\'s address yet, so personal accounts cannot be linked. An administrator can press Re-check under Settings → Action Editor once the site is reachable.', 'action-editor' ), array( 'status' => 409 ) );
	}
	$claims            = actioneditor_token_claims( $user, 'own' );
	$claims['purpose'] = 'link';
	$name              = trim( wp_strip_all_tags( $user->display_name ) );
	if ( '' !== $name ) {
		$claims['name'] = function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 100 ) : substr( $name, 0, 100 );
	}
	return actioneditor_sign_token( $claims );
}

add_action( 'rest_api_init', 'actioneditor_register_token_routes' );

/** POST /launch-token and POST /link-token, for the editor (session token) and wp-admin (cookie). */
function actioneditor_register_token_routes() {
	register_rest_route(
		ACTIONEDITOR_REST_NS,
		'/launch-token',
		array(
			'methods'             => 'POST',
			'permission_callback' => 'actioneditor_permission_use',
			'callback'            => 'actioneditor_rest_launch_token',
			'args'                => array(
				'tier' => array(
					'type'    => 'string',
					'default' => '',
					'enum'    => array( '', 'free', 'site', 'own' ),
				),
			),
		)
	);
	register_rest_route(
		ACTIONEDITOR_REST_NS,
		'/link-token',
		array(
			'methods'             => 'POST',
			'permission_callback' => 'actioneditor_permission_use',
			'callback'            => 'actioneditor_rest_link_token',
		)
	);
}

/**
 * A token answer that no cache keeps.
 *
 * @param string|WP_Error $token Token or error.
 * @return WP_REST_Response|WP_Error
 */
function actioneditor_token_response( $token ) {
	if ( is_wp_error( $token ) ) {
		return $token;
	}
	$response = new WP_REST_Response( array( 'token' => $token ) );
	$response->header( 'Cache-Control', 'no-store' );
	return $response;
}

/**
 * POST /launch-token. Body {} or { tier }.
 *
 * @param WP_REST_Request $request Request.
 */
function actioneditor_rest_launch_token( WP_REST_Request $request ) {
	return actioneditor_token_response( actioneditor_sign_launch_token( wp_get_current_user(), (string) $request['tier'] ) );
}

/**
 * POST /link-token.
 *
 * @param WP_REST_Request $request Request.
 */
function actioneditor_rest_link_token( WP_REST_Request $request ) {
	unset( $request );
	return actioneditor_token_response( actioneditor_sign_link_token( wp_get_current_user() ) );
}
