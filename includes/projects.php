<?php
/**
 * Projects saved on the site (custom post type ae_project) and their shares.
 *
 * The editor's template JSON lives in post_content: core keeps revisions of
 * post_content with no extra code, it is a LONGTEXT like meta, and it is the
 * one field core already treats as a large document. It is stored with < > &
 * escaped as < > &, so no content filter has anything to change.
 *
 * @package ActionEditor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'init', 'actioneditor_register_project_type' );

/** Registers ae_project: private to the plugin, no screens of its own. */
function actioneditor_register_project_type() {
	register_post_type(
		ACTIONEDITOR_PROJECT_TYPE,
		array(
			'labels'              => array(
				'name'          => __( 'Action Editor projects', 'action-editor' ),
				'singular_name' => __( 'Action Editor project', 'action-editor' ),
			),
			'public'              => false,
			'publicly_queryable'  => false,
			'exclude_from_search' => true,
			'show_ui'             => false,
			'show_in_rest'        => false,
			'query_var'           => false,
			'rewrite'             => false,
			'can_export'          => true,
			// Like posts: a deleted user's projects go too, unless reassigned.
			'delete_with_user'    => true,
			'supports'            => array( 'title', 'editor', 'author', 'revisions' ),
			'capability_type'     => array( 'ae_project', 'ae_projects' ),
			'map_meta_cap'        => false,
			'capabilities'        => array(
				// Meta capabilities, answered per project by actioneditor_map_meta_cap().
				'edit_post'              => 'edit_ae_project',
				'read_post'              => 'read_ae_project',
				'delete_post'            => 'delete_ae_project',
				// Primitive capabilities.
				'create_posts'           => 'actioneditor_use',
				'edit_posts'             => 'actioneditor_use',
				'edit_published_posts'   => 'actioneditor_use',
				'edit_private_posts'     => 'actioneditor_use',
				'publish_posts'          => 'actioneditor_use',
				'delete_posts'           => 'actioneditor_use',
				'delete_published_posts' => 'actioneditor_use',
				'delete_private_posts'   => 'actioneditor_use',
				'edit_others_posts'      => 'actioneditor_manage_shared',
				'delete_others_posts'    => 'actioneditor_manage_shared',
				'read_private_posts'     => 'actioneditor_manage_shared',
				'read'                   => 'read',
			),
		)
	);
}

/**
 * Keeps a bounded number of revisions: each one is a full copy of the template.
 */
add_filter(
	'wp_' . ACTIONEDITOR_PROJECT_TYPE . '_revisions_to_keep',
	function () {
		/**
		 * Filters how many revisions each project keeps.
		 *
		 * @param int $keep Revisions to keep.
		 */
		return (int) apply_filters( 'actioneditor_project_revisions', 20 );
	}
);

/** Largest template the site accepts, in bytes. */
function actioneditor_project_max_bytes() {
	/**
	 * Filters the largest project JSON the site accepts.
	 *
	 * @param int $bytes Bytes.
	 */
	return (int) apply_filters( 'actioneditor_project_max_bytes', 8 * MB_IN_BYTES );
}

/** Access levels, lowest first. */
function actioneditor_access_rank( $access ) {
	$ranks = array(
		''       => 0,
		'viewer' => 1,
		'editor' => 2,
		'owner'  => 3,
	);
	return isset( $ranks[ $access ] ) ? $ranks[ $access ] : 0;
}

/**
 * Stored shares of a project.
 *
 * @param int $post_id Project.
 * @return array{users:array<int,string>,roles:array<string,string>}
 */
function actioneditor_project_shares( $post_id ) {
	$stored = get_post_meta( $post_id, '_actioneditor_shares', true );
	$out    = array(
		'users' => array(),
		'roles' => array(),
	);
	if ( ! is_array( $stored ) ) {
		return $out;
	}
	foreach ( array( 'users', 'roles' ) as $kind ) {
		if ( empty( $stored[ $kind ] ) || ! is_array( $stored[ $kind ] ) ) {
			continue;
		}
		foreach ( $stored[ $kind ] as $who => $access ) {
			if ( 'viewer' === $access || 'editor' === $access ) {
				$out[ $kind ][ 'users' === $kind ? (int) $who : (string) $who ] = $access;
			}
		}
	}
	return $out;
}

/**
 * Replaces a project's shares. Also writes one _actioneditor_shared_with row
 * per user and role ("user:5", "role:author") so "shared with me" is a plain
 * meta query.
 *
 * @param int                  $post_id Project.
 * @param array<int,string>    $users   User id => viewer|editor.
 * @param array<string,string> $roles   Role => viewer|editor.
 */
function actioneditor_set_project_shares( $post_id, array $users, array $roles ) {
	update_post_meta(
		$post_id,
		'_actioneditor_shares',
		array(
			'users' => $users,
			'roles' => $roles,
		)
	);
	delete_post_meta( $post_id, '_actioneditor_shared_with' );
	foreach ( array_keys( $users ) as $user_id ) {
		add_post_meta( $post_id, '_actioneditor_shared_with', 'user:' . (int) $user_id );
	}
	foreach ( array_keys( $roles ) as $role ) {
		add_post_meta( $post_id, '_actioneditor_shared_with', 'role:' . $role );
	}
}

/**
 * What a user may do with a project: owner, editor, viewer, or '' (nothing).
 * Holders of actioneditor_manage_shared get editor access to every project.
 *
 * @param WP_Post|int $post    Project.
 * @param int         $user_id User.
 * @return string
 */
function actioneditor_project_access( $post, $user_id ) {
	$post = get_post( $post );
	if ( ! $post || ACTIONEDITOR_PROJECT_TYPE !== $post->post_type || 'trash' === $post->post_status ) {
		return '';
	}
	$user = $user_id ? get_userdata( $user_id ) : false;
	if ( ! $user ) {
		return '';
	}
	$best = '';
	if ( user_can( $user, 'actioneditor_use' ) ) {
		if ( (int) $post->post_author === (int) $user->ID ) {
			return 'owner';
		}
		$shares = actioneditor_project_shares( $post->ID );
		if ( isset( $shares['users'][ $user->ID ] ) ) {
			$best = $shares['users'][ $user->ID ];
		}
		foreach ( (array) $user->roles as $role ) {
			if ( isset( $shares['roles'][ $role ] ) && actioneditor_access_rank( $shares['roles'][ $role ] ) > actioneditor_access_rank( $best ) ) {
				$best = $shares['roles'][ $role ];
			}
		}
	}
	if ( actioneditor_access_rank( $best ) < actioneditor_access_rank( 'editor' ) && user_can( $user, 'actioneditor_manage_shared' ) ) {
		$best = 'editor';
	}
	return $best;
}

add_filter( 'map_meta_cap', 'actioneditor_map_meta_cap', 10, 4 );

/**
 * Answers read/edit/delete_post (and actioneditor_share_project) for projects,
 * so core functions and other plugins get the same answer as the REST routes.
 *
 * @param string[] $caps    Primitive caps core decided on.
 * @param string   $cap     Capability asked for.
 * @param int      $user_id User.
 * @param array    $args    Arguments; the first is the post id.
 * @return string[]
 */
function actioneditor_map_meta_cap( $caps, $cap, $user_id, $args ) {
	$ops = array(
		'read_post'                  => 'read',
		'read_ae_project'            => 'read',
		'edit_post'                  => 'edit',
		'edit_ae_project'            => 'edit',
		'delete_post'                => 'delete',
		'delete_ae_project'          => 'delete',
		'actioneditor_share_project' => 'share',
	);
	if ( ! isset( $ops[ $cap ] ) || empty( $args[0] ) ) {
		return $caps;
	}
	$post = get_post( $args[0] );
	if ( $post && 'revision' === $post->post_type ) {
		$post = get_post( $post->post_parent );
	}
	if ( ! $post || ACTIONEDITOR_PROJECT_TYPE !== $post->post_type ) {
		return 'actioneditor_share_project' === $cap ? array( 'do_not_allow' ) : $caps;
	}
	$access = actioneditor_project_access( $post, $user_id );
	switch ( $ops[ $cap ] ) {
		case 'read':
			$allowed = '' !== $access;
			break;
		case 'edit':
			$allowed = actioneditor_access_rank( $access ) >= actioneditor_access_rank( 'editor' );
			break;
		case 'delete':
			$allowed = 'owner' === $access || user_can( $user_id, 'actioneditor_manage_shared' );
			break;
		default: // share.
			$allowed = ( 'owner' === $access && user_can( $user_id, 'actioneditor_share' ) ) || user_can( $user_id, 'actioneditor_manage_shared' );
	}
	return $allowed ? array( 'exist' ) : array( 'do_not_allow' );
}

/**
 * When the project was last saved, in milliseconds since 1970. Saves in the
 * same second still get different values, so a client can tell them apart.
 *
 * @param WP_Post $post Project.
 * @return int
 */
function actioneditor_project_modified( $post ) {
	$ms = (int) get_post_meta( $post->ID, '_actioneditor_modified', true );
	return $ms ? $ms : (int) strtotime( $post->post_modified_gmt . ' UTC' ) * 1000;
}

/**
 * The template, decoded with JSON objects kept as objects ({} stays {}).
 *
 * @param WP_Post $post Project.
 * @return mixed|null
 */
function actioneditor_project_edit( $post ) {
	if ( '' === $post->post_content ) {
		return null;
	}
	return json_decode( $post->post_content );
}

/**
 * A project as the REST routes send it.
 *
 * @param WP_Post $post      Project.
 * @param bool    $with_edit Include the template.
 * @return array
 */
function actioneditor_project_data( $post, $with_edit = false ) {
	$owner = get_userdata( (int) $post->post_author );
	$data  = array(
		'id'       => $post->ID,
		'name'     => $post->post_title,
		'modified' => actioneditor_project_modified( $post ),
		'created'  => (int) strtotime( $post->post_date_gmt . ' UTC' ) * 1000,
		'owner'    => array(
			'id'   => (int) $post->post_author,
			'name' => $owner ? $owner->display_name : '',
		),
		'access'   => actioneditor_project_access( $post, get_current_user_id() ),
	);
	if ( $with_edit ) {
		$data['edit'] = actioneditor_project_edit( $post );
	}
	return $data;
}

/**
 * Inserts or updates a project. Content filters (kses) are suspended for this
 * one write because the content is JSON, not HTML, and is never rendered.
 *
 * @param array $fields id (update), name, edit_json, author.
 * @return int|WP_Error Post id.
 */
function actioneditor_save_project( array $fields ) {
	$postarr = array(
		'post_type'   => ACTIONEDITOR_PROJECT_TYPE,
		'post_status' => 'publish',
	);
	if ( ! empty( $fields['id'] ) ) {
		$postarr['ID'] = (int) $fields['id'];
	}
	if ( isset( $fields['name'] ) ) {
		$postarr['post_title'] = $fields['name'];
	}
	if ( isset( $fields['edit_json'] ) ) {
		$postarr['post_content'] = $fields['edit_json'];
	}
	if ( isset( $fields['author'] ) ) {
		$postarr['post_author'] = (int) $fields['author'];
	}

	$kses = false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
	if ( $kses ) {
		kses_remove_filters();
	}
	if ( isset( $postarr['ID'] ) ) {
		$result = wp_update_post( wp_slash( $postarr ), true );
	} else {
		$result = wp_insert_post( wp_slash( $postarr ), true );
	}
	if ( $kses ) {
		kses_init_filters();
	}
	if ( is_wp_error( $result ) ) {
		return $result;
	}

	$before = (int) get_post_meta( $result, '_actioneditor_modified', true );
	update_post_meta( $result, '_actioneditor_modified', max( (int) floor( microtime( true ) * 1000 ), $before + 1 ) );
	clean_post_cache( $result );
	return (int) $result;
}

/**
 * JSON for storage: < > & escaped so no content filter has anything to change.
 *
 * @param mixed $edit Decoded template (objects kept as stdClass).
 * @return string|false
 */
function actioneditor_encode_edit( $edit ) {
	return wp_json_encode( $edit, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
}

/**
 * Projects a user can open.
 *
 * @param int    $user_id User.
 * @param string $scope   mine, shared, both, or all (all needs actioneditor_manage_shared).
 * @return WP_Post[] Newest save first.
 */
function actioneditor_list_projects( $user_id, $scope = 'both' ) {
	$base  = array(
		'post_type'              => ACTIONEDITOR_PROJECT_TYPE,
		'post_status'            => 'publish',
		'posts_per_page'         => 500,
		'orderby'                => 'modified',
		'order'                  => 'DESC',
		'no_found_rows'          => true,
		'update_post_term_cache' => false,
	);
	$found = array();

	if ( 'all' === $scope ) {
		foreach ( get_posts( $base ) as $post ) {
			$found[ $post->ID ] = $post;
		}
	}
	if ( 'mine' === $scope || 'both' === $scope ) {
		foreach ( get_posts( $base + array( 'author' => $user_id ) ) as $post ) {
			$found[ $post->ID ] = $post;
		}
	}
	if ( 'shared' === $scope || 'both' === $scope ) {
		$user = get_userdata( $user_id );
		$keys = array( 'user:' . (int) $user_id );
		foreach ( $user ? (array) $user->roles : array() as $role ) {
			$keys[] = 'role:' . $role;
		}
		$shared = get_posts(
			$base + array(
				'author__not_in' => array( $user_id ),
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- indexed meta_key, a handful of values.
					array(
						'key'     => '_actioneditor_shared_with',
						'value'   => $keys,
						'compare' => 'IN',
					),
				),
			)
		);
		foreach ( $shared as $post ) {
			$found[ $post->ID ] = $post;
		}
	}

	$posts = array_filter(
		array_values( $found ),
		function ( $post ) use ( $user_id ) {
			return '' !== actioneditor_project_access( $post, $user_id );
		}
	);
	usort(
		$posts,
		function ( $a, $b ) {
			return actioneditor_project_modified( $b ) <=> actioneditor_project_modified( $a );
		}
	);
	return $posts;
}

add_action( 'before_delete_post', 'actioneditor_forget_project_exports' );

/**
 * When a project is deleted, exports keep their file but lose the link to it.
 *
 * @param int $post_id Post being deleted.
 */
function actioneditor_forget_project_exports( $post_id ) {
	if ( ACTIONEDITOR_PROJECT_TYPE !== get_post_type( $post_id ) ) {
		return;
	}
	delete_metadata( 'post', 0, '_actioneditor_project', $post_id, true );
}
