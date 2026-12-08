<?php
/**
 * Board member model.
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manage board memberships and roles.
 *
 * Roles: admin, member, viewer, client.
 */
class KanbanWP_Member {

	/**
	 * Valid board roles.
	 *
	 * @var array
	 */
	protected static $roles = array( 'admin', 'member', 'viewer', 'client' );

	/**
	 * Add a user to a board (or update their role if already a member).
	 *
	 * @param int    $board_id Board ID.
	 * @param int    $user_id  User ID.
	 * @param string $role     Role slug. Defaults to 'member'.
	 * @return bool|WP_Error
	 */
	public static function add( $board_id, $user_id, $role = 'member' ) {
		global $wpdb;

		$board_id = absint( $board_id );
		$user_id  = absint( $user_id );
		$role     = sanitize_key( $role );

		if ( ! $board_id || ! KanbanWP_Board::get( $board_id ) ) {
			return new WP_Error( 'kanbanwp_member_no_board', __( 'A valid board is required.', 'kanbanwp' ) );
		}
		$user = get_user_by( 'id', $user_id );
		if ( ! $user ) {
			return new WP_Error( 'kanbanwp_member_no_user', __( 'A valid user is required.', 'kanbanwp' ) );
		}
		if ( ! in_array( $role, self::$roles, true ) ) {
			$role = 'member';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$replaced = $wpdb->replace(
			KanbanWP_DB::table( 'board_members' ),
			array(
				'board_id' => $board_id,
				'user_id'  => $user_id,
				'role'     => $role,
			),
			array( '%d', '%d', '%s' )
		);

		return false !== $replaced;
	}

	/**
	 * Remove a user from a board.
	 *
	 * @param int $board_id Board ID.
	 * @param int $user_id  User ID.
	 * @return bool
	 */
	public static function remove( $board_id, $user_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$deleted = $wpdb->delete(
			KanbanWP_DB::table( 'board_members' ),
			array(
				'board_id' => absint( $board_id ),
				'user_id'  => absint( $user_id ),
			),
			array( '%d', '%d' )
		);

		return false !== $deleted;
	}

	/**
	 * Remove a deleted user from every board on the current site, and turn
	 * off the board webhooks they added.
	 *
	 * Runs on deleted_user (single site).
	 *
	 * @param int $user_id User ID.
	 */
	public static function forget_user( $user_id ) {
		global $wpdb;

		$user_id = absint( $user_id );
		$table   = KanbanWP_DB::table( 'board_members' );
		// The plugin may not be set up on this site (multisite).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Table check.
		if ( ! $user_id || $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$wpdb->delete( $table, array( 'user_id' => $user_id ), array( '%d' ) );
		KanbanWP_Webhook::deactivate_for_user( $user_id );
	}

	/**
	 * Remove a user from the boards of a multisite site they were removed from.
	 *
	 * Runs on remove_user_from_blog, which also fires for every site when a
	 * network user is deleted.
	 *
	 * @param int $user_id User ID.
	 * @param int $blog_id Site ID.
	 */
	public static function forget_user_on_site( $user_id, $blog_id ) {
		$switched = is_multisite() && absint( $blog_id ) && get_current_blog_id() !== absint( $blog_id );
		if ( $switched ) {
			switch_to_blog( absint( $blog_id ) );
		}
		self::forget_user( $user_id );
		if ( $switched ) {
			restore_current_blog();
		}
	}

	/**
	 * Update a member's role.
	 *
	 * @param int    $board_id Board ID.
	 * @param int    $user_id  User ID.
	 * @param string $role     New role slug.
	 * @return bool|WP_Error
	 */
	public static function update_role( $board_id, $user_id, $role ) {
		$role = sanitize_key( $role );
		if ( ! in_array( $role, self::$roles, true ) ) {
			return new WP_Error( 'kanbanwp_member_bad_role', __( 'Invalid board role.', 'kanbanwp' ) );
		}
		return self::add( $board_id, $user_id, $role );
	}

	/**
	 * Get all members of a board with display names.
	 *
	 * @param int $board_id Board ID.
	 * @return array
	 */
	public static function for_board( $board_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT m.board_id, m.user_id, m.role, u.display_name, u.user_email
				FROM %i m
				LEFT JOIN %i u ON u.ID = m.user_id
				WHERE m.board_id = %d
				ORDER BY u.display_name ASC',
				KanbanWP_DB::table( 'board_members' ),
				$wpdb->users,
				absint( $board_id )
			)
		);
	}

	/**
	 * Get a user's role on a board.
	 *
	 * @param int $board_id Board ID.
	 * @param int $user_id  User ID.
	 * @return string Role slug, or empty string when not a member.
	 */
	public static function role_of( $board_id, $user_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$role = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT role FROM %i WHERE board_id = %d AND user_id = %d',
				KanbanWP_DB::table( 'board_members' ),
				absint( $board_id ),
				absint( $user_id )
			)
		);

		return $role ? sanitize_key( $role ) : '';
	}
}
