<?php
/**
 * REST: projects, shares and the share picker's user search.
 *
 * @package ActionEditor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'rest_api_init', 'actioneditor_register_project_routes' );

/** Registers the project routes. */
function actioneditor_register_project_routes() {
	$id_arg = array(
		'id' => array(
			'type'              => 'integer',
			'sanitize_callback' => 'absint',
		),
	);

	register_rest_route(
		ACTIONEDITOR_REST_NS,
		'/projects',
		array(
			array(
				'methods'             => 'GET',
				'permission_callback' => 'actioneditor_permission_use',
				'callback'            => 'actioneditor_rest_list_projects',
				'args'                => array(
					'scope' => array(
						'type'    => 'string',
						'default' => 'both',
						'enum'    => array( 'both', 'mine', 'shared', 'all' ),
					),
				),
			),
			array(
				'methods'             => 'POST',
				'permission_callback' => 'actioneditor_permission_use',
				'callback'            => 'actioneditor_rest_create_project',
			),
		)
	);
	register_rest_route(
		ACTIONEDITOR_REST_NS,
		'/projects/(?P<id>\d+)',
		array(
			array(
				'methods'             => 'GET',
				'permission_callback' => 'actioneditor_permission_use',
				'callback'            => 'actioneditor_rest_get_project',
				'args'                => $id_arg,
			),
			array(
				'methods'             => 'PUT',
				'permission_callback' => 'actioneditor_permission_use',
				'callback'            => 'actioneditor_rest_update_project',
				'args'                => $id_arg,
			),
			array(
				'methods'             => 'DELETE',
				'permission_callback' => 'actioneditor_permission_use',
				'callback'            => 'actioneditor_rest_delete_project',
				'args'                => $id_arg,
			),
		)
	);
	register_rest_route(
		ACTIONEDITOR_REST_NS,
		'/projects/(?P<id>\d+)/shares',
		array(
			array(
				'methods'             => 'GET',
				'permission_callback' => 'actioneditor_permission_use',
				'callback'            => 'actioneditor_rest_get_shares',
				'args'                => $id_arg,
			),
			array(
				'methods'             => 'PUT',
				'permission_callback' => 'actioneditor_permission_use',
				'callback'            => 'actioneditor_rest_put_shares',
				'args'                => $id_arg,
			),
		)
	);
	register_rest_route(
		ACTIONEDITOR_REST_NS,
		'/users',
		array(
			'methods'             => 'GET',
			'permission_callback' => 'actioneditor_permission_share',
			'callback'            => 'actioneditor_rest_users',
			'args'                => array(
				'search' => array(
					'type'              => 'string',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
			),
		)
	);
}

/**
 * The request body as decoded JSON with objects kept as objects, so an empty
 * {} in the template is not turned into [] on the way back out.
 *
 * @param WP_REST_Request $request Request.
 * @return object|WP_Error
 */
function actioneditor_body( WP_REST_Request $request ) {
	$raw = $request->get_body();
	if ( '' === $raw ) {
		return (object) array();
	}
	$body = json_decode( $raw );
	if ( ! is_object( $body ) ) {
		return new WP_Error( 'actioneditor_bad_json', __( 'Send a JSON object.', 'action-editor' ), array( 'status' => 400 ) );
	}
	return $body;
}

/**
 * A project the current user can read, or a 404 that does not say whether it exists.
 *
 * @param int $id Project id.
 * @return WP_Post|WP_Error
 */
function actioneditor_readable_project( $id ) {
	$post = get_post( (int) $id );
	if ( ! $post || ACTIONEDITOR_PROJECT_TYPE !== $post->post_type || 'publish' !== $post->post_status || ! current_user_can( 'read_post', $post->ID ) ) {
		return new WP_Error( 'actioneditor_not_found', __( 'That project does not exist or is not shared with you.', 'action-editor' ), array( 'status' => 404 ) );
	}
	return $post;
}

/**
 * Cleans a project name.
 *
 * @param mixed $name Submitted name.
 */
function actioneditor_clean_name( $name ) {
	$name = sanitize_text_field( is_scalar( $name ) ? (string) $name : '' );
	return function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 200 ) : substr( $name, 0, 200 );
}

/**
 * Encodes and size-checks a submitted template.
 *
 * @param mixed $edit Decoded template.
 * @return string|WP_Error JSON to store ('' for null).
 */
function actioneditor_prepare_edit( $edit ) {
	if ( null === $edit ) {
		return '';
	}
	if ( ! is_object( $edit ) && ! is_array( $edit ) ) {
		return new WP_Error( 'actioneditor_bad_edit', __( 'The project must be a JSON object or array.', 'action-editor' ), array( 'status' => 400 ) );
	}
	$json = actioneditor_encode_edit( $edit );
	if ( false === $json ) {
		return new WP_Error( 'actioneditor_bad_edit', __( 'The project could not be stored.', 'action-editor' ), array( 'status' => 400 ) );
	}
	$max = actioneditor_project_max_bytes();
	if ( strlen( $json ) > $max ) {
		return new WP_Error(
			'actioneditor_too_large',
			/* translators: %s: size such as "8 MB". */
			sprintf( __( 'Projects can be up to %s on this site.', 'action-editor' ), size_format( $max ) ),
			array( 'status' => 413 )
		);
	}
	return $json;
}

/**
 * GET /projects.
 *
 * @param WP_REST_Request $request Request.
 */
function actioneditor_rest_list_projects( WP_REST_Request $request ) {
	$scope = (string) $request['scope'];
	if ( 'all' === $scope && ! current_user_can( 'actioneditor_manage_shared' ) ) {
		return new WP_Error( 'actioneditor_forbidden', __( 'You are not allowed to list every project.', 'action-editor' ), array( 'status' => 403 ) );
	}
	$items = array();
	foreach ( actioneditor_list_projects( get_current_user_id(), $scope ) as $post ) {
		$items[] = actioneditor_project_data( $post );
	}
	return array(
		'items' => $items,
		'total' => count( $items ),
	);
}

/**
 * GET /projects/{id}.
 *
 * @param WP_REST_Request $request Request.
 */
function actioneditor_rest_get_project( WP_REST_Request $request ) {
	$post = actioneditor_readable_project( $request['id'] );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	return actioneditor_project_data( $post, true );
}

/**
 * POST /projects. Body {name, edit}.
 *
 * @param WP_REST_Request $request Request.
 */
function actioneditor_rest_create_project( WP_REST_Request $request ) {
	if ( ! current_user_can( 'actioneditor_use' ) ) {
		return new WP_Error( 'actioneditor_forbidden', __( 'You are not allowed to create projects.', 'action-editor' ), array( 'status' => 403 ) );
	}
	$body = actioneditor_body( $request );
	if ( is_wp_error( $body ) ) {
		return $body;
	}
	$name = actioneditor_clean_name( isset( $body->name ) ? $body->name : '' );
	$json = actioneditor_prepare_edit( isset( $body->edit ) ? $body->edit : null );
	if ( is_wp_error( $json ) ) {
		return $json;
	}
	$id = actioneditor_save_project(
		array(
			'name'      => '' !== $name ? $name : __( 'Untitled project', 'action-editor' ),
			'edit_json' => $json,
			'author'    => get_current_user_id(),
		)
	);
	if ( is_wp_error( $id ) ) {
		$id->add_data( array( 'status' => 500 ) );
		return $id;
	}
	$response = new WP_REST_Response( actioneditor_project_data( get_post( $id ) ), 201 );
	return $response;
}

/**
 * PUT /projects/{id}. Body {name?, edit?, ifModified?}.
 *
 * @param WP_REST_Request $request Request.
 */
function actioneditor_rest_update_project( WP_REST_Request $request ) {
	$post = actioneditor_readable_project( $request['id'] );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	if ( ! current_user_can( 'edit_post', $post->ID ) ) {
		return new WP_Error( 'actioneditor_forbidden', __( 'This project is shared with you to view only.', 'action-editor' ), array( 'status' => 403 ) );
	}
	$body = actioneditor_body( $request );
	if ( is_wp_error( $body ) ) {
		return $body;
	}
	$current = actioneditor_project_modified( $post );
	if ( isset( $body->ifModified ) && (int) $body->ifModified !== $current ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- JSON field name.
		return new WP_REST_Response(
			array(
				'code'     => 'actioneditor_conflict',
				'message'  => __( 'Someone saved this project after you opened it.', 'action-editor' ),
				'modified' => $current,
				'data'     => array(
					'status'   => 409,
					'modified' => $current,
				),
			),
			409
		);
	}

	$fields = array( 'id' => $post->ID );
	if ( property_exists( $body, 'name' ) ) {
		$name = actioneditor_clean_name( $body->name );
		if ( '' === $name ) {
			return new WP_Error( 'actioneditor_bad_name', __( 'A project needs a name.', 'action-editor' ), array( 'status' => 400 ) );
		}
		$fields['name'] = $name;
	}
	if ( property_exists( $body, 'edit' ) ) {
		$json = actioneditor_prepare_edit( $body->edit );
		if ( is_wp_error( $json ) ) {
			return $json;
		}
		$fields['edit_json'] = $json;
	}
	$id = actioneditor_save_project( $fields );
	if ( is_wp_error( $id ) ) {
		$id->add_data( array( 'status' => 500 ) );
		return $id;
	}
	return actioneditor_project_data( get_post( $id ) );
}

/**
 * DELETE /projects/{id}. Owner, or a holder of actioneditor_manage_shared.
 *
 * @param WP_REST_Request $request Request.
 */
function actioneditor_rest_delete_project( WP_REST_Request $request ) {
	$post = actioneditor_readable_project( $request['id'] );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	if ( ! current_user_can( 'delete_post', $post->ID ) ) {
		return new WP_Error( 'actioneditor_forbidden', __( 'Only the owner can delete this project.', 'action-editor' ), array( 'status' => 403 ) );
	}
	if ( ! wp_delete_post( $post->ID, true ) ) {
		return new WP_Error( 'actioneditor_delete', __( 'The project could not be deleted.', 'action-editor' ), array( 'status' => 500 ) );
	}
	return array(
		'deleted' => true,
		'id'      => $post->ID,
	);
}

/**
 * The shares as the routes send them.
 *
 * @param WP_Post $post Project.
 */
function actioneditor_shares_data( $post ) {
	$shares = actioneditor_project_shares( $post->ID );
	$users  = array();
	foreach ( $shares['users'] as $user_id => $access ) {
		$user = get_userdata( $user_id );
		if ( $user ) {
			$users[] = array(
				'id'     => (int) $user_id,
				'name'   => $user->display_name,
				'access' => $access,
			);
		}
	}
	$roles = array();
	foreach ( $shares['roles'] as $role => $access ) {
		$roles[] = array(
			'role'   => (string) $role,
			'access' => $access,
		);
	}
	return array(
		'users'     => $users,
		'roles'     => $roles,
		'canChange' => current_user_can( 'actioneditor_share_project', $post->ID ),
	);
}

/**
 * GET /projects/{id}/shares.
 *
 * @param WP_REST_Request $request Request.
 */
function actioneditor_rest_get_shares( WP_REST_Request $request ) {
	$post = actioneditor_readable_project( $request['id'] );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	return actioneditor_shares_data( $post );
}

/**
 * PUT /projects/{id}/shares. Body {users:[{id,access}], roles:[{role,access}]}
 * replaces every share. Owner with actioneditor_share, or actioneditor_manage_shared.
 *
 * @param WP_REST_Request $request Request.
 */
function actioneditor_rest_put_shares( WP_REST_Request $request ) {
	$post = actioneditor_readable_project( $request['id'] );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	if ( ! current_user_can( 'actioneditor_share_project', $post->ID ) ) {
		return new WP_Error( 'actioneditor_forbidden', __( 'Only the owner can change who this project is shared with.', 'action-editor' ), array( 'status' => 403 ) );
	}
	$body = actioneditor_body( $request );
	if ( is_wp_error( $body ) ) {
		return $body;
	}

	$valid_access = array( 'viewer', 'editor' );
	$users        = array();
	foreach ( isset( $body->users ) && is_array( $body->users ) ? $body->users : array() as $entry ) {
		$user_id = is_object( $entry ) && isset( $entry->id ) ? absint( $entry->id ) : 0;
		$access  = is_object( $entry ) && isset( $entry->access ) ? (string) $entry->access : '';
		$user    = $user_id ? get_userdata( $user_id ) : false;
		if ( ! $user || ! in_array( $access, $valid_access, true ) ) {
			return new WP_Error( 'actioneditor_bad_share', __( 'Each user share needs an existing user id and access "viewer" or "editor".', 'action-editor' ), array( 'status' => 400 ) );
		}
		if ( ! user_can( $user, 'actioneditor_use' ) ) {
			/* translators: %s: user's display name. */
			return new WP_Error( 'actioneditor_bad_share', sprintf( __( '%s is not allowed to use Action Editor.', 'action-editor' ), $user->display_name ), array( 'status' => 400 ) );
		}
		if ( (int) $post->post_author === $user_id ) {
			continue; // The owner needs no share.
		}
		$users[ $user_id ] = $access;
	}

	$known = wp_roles()->get_names();
	$roles = array();
	foreach ( isset( $body->roles ) && is_array( $body->roles ) ? $body->roles : array() as $entry ) {
		$role   = is_object( $entry ) && isset( $entry->role ) ? sanitize_key( $entry->role ) : '';
		$access = is_object( $entry ) && isset( $entry->access ) ? (string) $entry->access : '';
		if ( ! isset( $known[ $role ] ) || ! in_array( $access, $valid_access, true ) ) {
			return new WP_Error( 'actioneditor_bad_share', __( 'Each role share needs an existing role and access "viewer" or "editor".', 'action-editor' ), array( 'status' => 400 ) );
		}
		$roles[ $role ] = $access;
	}

	actioneditor_set_project_shares( $post->ID, $users, $roles );
	return actioneditor_shares_data( $post );
}

/**
 * GET /users?search=: people a project can be shared with (id + display name).
 *
 * @param WP_REST_Request $request Request.
 */
function actioneditor_rest_users( WP_REST_Request $request ) {
	$args   = array(
		'capability' => 'actioneditor_use',
		// One extra, since the caller is left out below.
		'number'     => 21,
		'orderby'    => 'display_name',
		'fields'     => array( 'ID', 'display_name' ),
	);
	$search = trim( (string) $request['search'] );
	if ( '' !== $search ) {
		$args['search']         = '*' . $search . '*';
		$args['search_columns'] = array( 'display_name', 'user_login', 'user_nicename' );
	}
	$users = array();
	foreach ( get_users( $args ) as $user ) {
		if ( (int) $user->ID === get_current_user_id() || count( $users ) >= 20 ) {
			continue;
		}
		$users[] = array(
			'id'   => (int) $user->ID,
			'name' => $user->display_name,
		);
	}
	return array( 'users' => $users );
}
