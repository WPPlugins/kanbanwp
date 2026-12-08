<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * KanbanWP REST API — Board members controller.
 *
 * @package KanbanWP
 */

class KanbanWP_REST_Members {

	protected static $roles = array( 'admin', 'member', 'client', 'viewer' );

	// Older role names still accepted from API callers.
	protected static $aliases = array(
		'editor'    => 'member',
		'commenter' => 'client',
	);

	protected static function normalize_role( $role ) {
		$role = sanitize_key( $role );
		return isset( self::$aliases[ $role ] ) ? self::$aliases[ $role ] : $role;
	}

	public static function register_routes() {
		$ns = KanbanWP_Rest::NS;

		register_rest_route(
			$ns,
			'/boards/(?P<board_id>\d+)/members',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( 'KanbanWP_REST_Members', 'list_members' ),
					'permission_callback' => array( 'KanbanWP_REST_Members', 'can_view' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( 'KanbanWP_REST_Members', 'add_member' ),
					'permission_callback' => array( 'KanbanWP_REST_Members', 'can_manage' ),
					'args'                => array(
						'user_id'    => array( 'type' => 'integer' ),
						'user_email' => array( 'type' => 'string' ),
						'role'       => array( 'type' => 'string' ),
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/boards/(?P<board_id>\d+)/members/(?P<user_id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( 'KanbanWP_REST_Members', 'update_member' ),
					'permission_callback' => array( 'KanbanWP_REST_Members', 'can_manage' ),
					'args'                => array(
						'role' => array(
							'required' => true,
							'type'     => 'string',
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( 'KanbanWP_REST_Members', 'remove_member' ),
					'permission_callback' => array( 'KanbanWP_REST_Members', 'can_manage' ),
				),
			)
		);
	}

	public static function can_view( $request ) {
		$board_id = absint( $request['board_id'] );
		if ( current_user_can( 'kanbanwp_view_board', $board_id ) ) {
			return true;
		}
		return KanbanWP_Capabilities::board_error( $board_id );
	}

	public static function can_manage( $request ) {
		$board_id = absint( $request['board_id'] );
		if ( current_user_can( 'kanbanwp_manage_board', $board_id ) ) {
			return true;
		}
		return KanbanWP_Capabilities::board_error( $board_id );
	}

	public static function list_members( $request ) {
		$board_id = absint( $request['board_id'] );
		$out      = array();
		foreach ( (array) KanbanWP_Member::for_board( $board_id ) as $m ) {
			$out[] = KanbanWP_Rest::prepare_member( $m );
		}
		return new WP_REST_Response( $out, 200 );
	}

	public static function add_member( $request ) {
		$board_id = absint( $request['board_id'] );
		$user_id  = absint( $request->get_param( 'user_id' ) );
		if ( ! $user_id ) {
			$email = sanitize_email( $request->get_param( 'user_email' ) );
			// Looking users up by email would let any board admin test which
			// emails have accounts and read their names, so it needs a
			// site-level capability.
			if ( $email && ! current_user_can( 'list_users' ) && ! KanbanWP_Capabilities::is_plugin_admin() ) {
				return KanbanWP_Rest::error( 'kanbanwp_forbidden', __( 'Only site administrators can add members by email. Add the person by user ID, or ask a site administrator.', 'kanbanwp' ), 403 );
			}
			if ( $email ) {
				$user = get_user_by( 'email', $email );
				if ( $user ) {
					$user_id = (int) $user->ID;
				}
			}
		}
		$site_admin = current_user_can( 'list_users' ) || KanbanWP_Capabilities::is_plugin_admin();
		// The response names the user, so a board admin who can't list users
		// may only add people they already share a board with. Otherwise any
		// board admin could read the name of every account by trying IDs.
		if ( $user_id && ! $site_admin && ! self::shares_a_board( KanbanWP_Rest::me(), $user_id ) ) {
			return KanbanWP_Rest::error( 'kanbanwp_forbidden', __( 'You can add people who are already on one of your boards. Ask a site administrator to add anyone else.', 'kanbanwp' ), 403 );
		}
		if ( ! $user_id || ! get_userdata( $user_id ) ) {
			return KanbanWP_Rest::error( 'kanbanwp_bad_request', __( 'A valid user_id or user_email is required.', 'kanbanwp' ), 400 );
		}
		$role = self::normalize_role( $request->get_param( 'role' ) );
		if ( ! in_array( $role, self::$roles, true ) ) {
			$role = 'viewer';
		}

		$existing = KanbanWP_Member::role_of( $board_id, $user_id );
		// Re-adding an existing member changes their role: never demote the last admin.
		if ( 'admin' === $existing && 'admin' !== $role && self::admin_count( $board_id ) <= 1 ) {
			return KanbanWP_Rest::error( 'kanbanwp_last_admin', __( 'A board must keep at least one admin.', 'kanbanwp' ), 400 );
		}
		if ( $existing ) {
			KanbanWP_Member::update_role( $board_id, $user_id, $role );
		} else {
			KanbanWP_Member::add( $board_id, $user_id, $role );
		}

		KanbanWP_Rest::log_activity(
			$board_id,
			'member.added',
			0,
			array(
				'user_id' => $user_id,
				'role'    => $role,
			)
		);
		do_action( 'kanbanwp_member_added', $board_id, $user_id, $role );

		return new WP_REST_Response(
			KanbanWP_Rest::prepare_member(
				array(
					'user_id' => $user_id,
					'role'    => $role,
				)
			),
			$existing ? 200 : 201
		);
	}

	public static function update_member( $request ) {
		$board_id = absint( $request['board_id'] );
		$user_id  = absint( $request['user_id'] );
		$role     = self::normalize_role( $request->get_param( 'role' ) );
		if ( ! in_array( $role, self::$roles, true ) ) {
			return KanbanWP_Rest::error( 'kanbanwp_bad_request', __( 'Invalid role.', 'kanbanwp' ), 400 );
		}
		$existing = KanbanWP_Member::role_of( $board_id, $user_id );
		if ( ! $existing ) {
			return KanbanWP_Rest::error( 'kanbanwp_not_found', __( 'Member not found.', 'kanbanwp' ), 404 );
		}
		// Never demote/remove the last admin.
		if ( 'admin' === $existing && 'admin' !== $role && self::admin_count( $board_id ) <= 1 ) {
			return KanbanWP_Rest::error( 'kanbanwp_last_admin', __( 'A board must keep at least one admin.', 'kanbanwp' ), 400 );
		}
		$updated = KanbanWP_Member::update_role( $board_id, $user_id, $role );
		if ( is_wp_error( $updated ) ) {
			return KanbanWP_Rest::error( 'kanbanwp_bad_request', $updated->get_error_message(), 400 );
		}
		// A board admin who loses the admin role can no longer manage the
		// board's webhooks, so the ones they added stop.
		if ( 'admin' !== $role ) {
			KanbanWP_Webhook::deactivate_for_user( $user_id, $board_id );
		}
		KanbanWP_Rest::log_activity(
			$board_id,
			'member.role_changed',
			0,
			array(
				'user_id' => $user_id,
				'role'    => $role,
			)
		);
		return new WP_REST_Response(
			KanbanWP_Rest::prepare_member(
				array(
					'user_id' => $user_id,
					'role'    => $role,
				)
			),
			200
		);
	}

	public static function remove_member( $request ) {
		$board_id = absint( $request['board_id'] );
		$user_id  = absint( $request['user_id'] );
		$existing = KanbanWP_Member::role_of( $board_id, $user_id );
		if ( ! $existing ) {
			return KanbanWP_Rest::error( 'kanbanwp_not_found', __( 'Member not found.', 'kanbanwp' ), 404 );
		}
		if ( 'admin' === $existing && self::admin_count( $board_id ) <= 1 ) {
			return KanbanWP_Rest::error( 'kanbanwp_last_admin', __( 'A board must keep at least one admin.', 'kanbanwp' ), 400 );
		}
		KanbanWP_Member::remove( $board_id, $user_id );
		KanbanWP_Webhook::deactivate_for_user( $user_id, $board_id );
		KanbanWP_Rest::log_activity( $board_id, 'member.removed', 0, array( 'user_id' => $user_id ) );
		do_action( 'kanbanwp_member_removed', $board_id, $user_id );
		return new WP_REST_Response(
			array(
				'deleted' => true,
				'user_id' => $user_id,
			),
			200
		);
	}

	/**
	 * Whether two users are members of at least one common board.
	 *
	 * @param int $user_a User ID.
	 * @param int $user_b User ID.
	 * @return bool
	 */
	protected static function shares_a_board( $user_a, $user_b ) {
		global $wpdb;
		$table = KanbanWP_DB::table( 'board_members' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$count = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i a INNER JOIN %i b ON a.board_id = b.board_id WHERE a.user_id = %d AND b.user_id = %d',
				$table,
				$table,
				absint( $user_a ),
				absint( $user_b )
			)
		);
		return (int) $count > 0;
	}

	protected static function admin_count( $board_id ) {
		$n = 0;
		foreach ( (array) KanbanWP_Member::for_board( $board_id ) as $m ) {
			if ( isset( $m->role ) && 'admin' === $m->role ) {
				++$n;
			}
		}
		return $n;
	}
}

add_action( 'rest_api_init', array( 'KanbanWP_REST_Members', 'register_routes' ) );
