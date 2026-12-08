<?php
/**
 * Capability and permission checks.
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Central permission layer for boards and plugin administration.
 *
 * Board roles: admin, member, viewer, client.
 * Capability map:
 *   admin  => view, comment, edit, manage
 *   member => view, comment, edit
 *   viewer => view
 *   client => view, comment
 */
class KanbanWP_Capabilities {

	/**
	 * Whether a user is a plugin administrator (has kanbanwp_manage).
	 *
	 * @param int $user_id User ID. Defaults to the current user.
	 * @return bool
	 */
	public static function is_plugin_admin( $user_id = 0 ) {
		$user_id = $user_id ? absint( $user_id ) : get_current_user_id();
		if ( ! $user_id ) {
			return false;
		}
		return (bool) user_can( $user_id, 'kanbanwp_manage' );
	}

	/**
	 * Get a user's role on a board.
	 *
	 * Plugin administrators are always 'admin', whatever role their board
	 * membership row holds.
	 *
	 * @param int $user_id  User ID.
	 * @param int $board_id Board ID.
	 * @return string Role slug, or empty string when the user has no access.
	 */
	public static function board_role( $user_id, $board_id ) {
		$user_id  = absint( $user_id );
		$board_id = absint( $board_id );

		if ( ! $user_id || ! $board_id ) {
			return '';
		}

		// Plugin admins manage every board. A board admin can't demote them
		// by giving them a lower role on one board.
		if ( self::is_plugin_admin( $user_id ) ) {
			return 'admin';
		}

		// A user removed from the site (no role, or removed from this
		// multisite site) loses board access even if a board row is left.
		if ( ! self::belongs_to_site( $user_id ) ) {
			return '';
		}

		$role = KanbanWP_Member::role_of( $board_id, $user_id );
		return $role ? $role : '';
	}

	/**
	 * Whether a user still belongs to this site.
	 *
	 * True when the user has a role on the site that can at least read
	 * ("No role for this site" removes it) and, on multisite, is a member
	 * of the current site.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function belongs_to_site( $user_id ) {
		$user_id = absint( $user_id );
		if ( ! $user_id ) {
			return false;
		}
		if ( is_multisite() && ! is_user_member_of_blog( $user_id ) ) {
			return false;
		}
		return (bool) user_can( $user_id, 'read' );
	}

	/**
	 * Whether a user has a capability on a board.
	 *
	 * Goes through user_can() and the board meta capabilities, so a
	 * map_meta_cap filter that changes access applies here too.
	 *
	 * @param int    $user_id  User ID.
	 * @param int    $board_id Board ID.
	 * @param string $cap      Capability: view, comment, edit, manage.
	 * @return bool
	 */
	public static function user_can_board( $user_id, $board_id, $cap ) {
		$user_id  = absint( $user_id );
		$meta_cap = array_search( sanitize_key( $cap ), self::BOARD_META_CAPS, true );
		if ( ! $user_id || ! $meta_cap ) {
			return false;
		}
		return user_can( $user_id, $meta_cap, absint( $board_id ) );
	}

	/**
	 * Whether a user's board role grants a capability, before any
	 * map_meta_cap filter. Used by map_meta_cap() only.
	 *
	 * @param int    $user_id  User ID.
	 * @param int    $board_id Board ID.
	 * @param string $cap      Capability: view, comment, edit, manage.
	 * @return bool
	 */
	protected static function role_allows( $user_id, $board_id, $cap ) {
		$cap = sanitize_key( $cap );

		$map = array(
			'admin'  => array( 'view', 'comment', 'edit', 'manage' ),
			'member' => array( 'view', 'comment', 'edit' ),
			'viewer' => array( 'view' ),
			'client' => array( 'view', 'comment' ),
		);

		$role = self::board_role( $user_id, $board_id );
		if ( ! $role || ! isset( $map[ $role ] ) ) {
			return false;
		}

		return in_array( $cap, $map[ $role ], true );
	}

	/**
	 * Board meta capabilities and the board capability each one needs.
	 *
	 * Check them with current_user_can( 'kanbanwp_edit_board', $board_id ).
	 *
	 * @var array<string,string>
	 */
	const BOARD_META_CAPS = array(
		'kanbanwp_view_board'    => 'view',
		'kanbanwp_comment_board' => 'comment',
		'kanbanwp_edit_board'    => 'edit',
		'kanbanwp_manage_board'  => 'manage',
	);

	/**
	 * Meta capability for using KanbanWP at all: a logged-in user who
	 * belongs to this site (has a role here), or a plugin admin. It takes no
	 * argument. Routes that are not about one board check it, and routes
	 * that look an object up by ID check it before the lookup.
	 */
	const ACCESS_CAP = 'kanbanwp_access';

	/**
	 * Map the board meta capabilities to primitive capabilities.
	 *
	 * Hooked to map_meta_cap. kanbanwp_access is granted to every logged-in
	 * user who belongs to the site. kanbanwp_{view,comment,edit,manage}_board and
	 * kanbanwp_view_internal take the board ID as their argument. A user with
	 * the board role gets 'exist' (granted to every user), anyone else gets
	 * 'do_not_allow'. A missing board ID or a deleted board is always denied.
	 *
	 * @param string[] $caps    Primitive capabilities.
	 * @param string   $cap     Capability being checked.
	 * @param int      $user_id User ID.
	 * @param array    $args    Extra arguments: the board ID first.
	 * @return string[]
	 */
	public static function map_meta_cap( $caps, $cap, $user_id, $args ) {
		if ( self::ACCESS_CAP === $cap ) {
			$allowed = $user_id && ( self::is_plugin_admin( $user_id ) || self::belongs_to_site( $user_id ) );
			return $allowed ? array( 'exist' ) : array( 'do_not_allow' );
		}

		$is_internal = 'kanbanwp_view_internal' === $cap;
		if ( ! $is_internal && ! isset( self::BOARD_META_CAPS[ $cap ] ) ) {
			return $caps;
		}

		$board_id = isset( $args[0] ) ? absint( $args[0] ) : 0;
		if ( ! $board_id || ! $user_id || ! self::board_exists( $board_id ) ) {
			return array( 'do_not_allow' );
		}

		$allowed = $is_internal
			? in_array( self::board_role( $user_id, $board_id ), array( 'admin', 'member' ), true )
			: self::role_allows( $user_id, $board_id, self::BOARD_META_CAPS[ $cap ] );

		return $allowed ? array( 'exist' ) : array( 'do_not_allow' );
	}

	/**
	 * Boards already found to exist in this request, keyed by site and board ID.
	 *
	 * @var array<string,bool>
	 */
	private static $existing_boards = array();

	/**
	 * Whether a board exists. A board that exists is remembered for the rest
	 * of the request, so a page that checks many capabilities runs one query
	 * per board. KanbanWP_Board::delete() calls forget_board().
	 *
	 * @param int $board_id Board ID.
	 * @return bool
	 */
	public static function board_exists( $board_id ) {
		$board_id = absint( $board_id );
		if ( ! $board_id ) {
			return false;
		}
		$key = get_current_blog_id() . ':' . $board_id;
		if ( isset( self::$existing_boards[ $key ] ) ) {
			return true;
		}
		if ( ! KanbanWP_Board::get( $board_id ) ) {
			return false;
		}
		self::$existing_boards[ $key ] = true;
		return true;
	}

	/**
	 * Forget that a board exists, after it is deleted.
	 *
	 * @param int $board_id Board ID.
	 */
	public static function forget_board( $board_id ) {
		unset( self::$existing_boards[ get_current_blog_id() . ':' . absint( $board_id ) ] );
	}

	/**
	 * The error a kanbanwp_access check returns when it is refused: 401 when
	 * logged out, 403 for a user who does not belong to this site.
	 *
	 * @return WP_Error
	 */
	public static function access_error() {
		if ( ! is_user_logged_in() ) {
			return new WP_Error(
				'kanbanwp_not_logged_in',
				__( 'You must be logged in.', 'kanbanwp' ),
				array( 'status' => 401 )
			);
		}
		return new WP_Error(
			'kanbanwp_forbidden',
			__( 'You do not have permission to perform this action.', 'kanbanwp' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * The error a board permission check returns when access is refused:
	 * 401 when logged out, 404 when the board does not exist, 403 otherwise.
	 *
	 * @param int $board_id Board ID.
	 * @return WP_Error
	 */
	public static function board_error( $board_id ) {
		if ( ! is_user_logged_in() ) {
			return new WP_Error(
				'kanbanwp_not_logged_in',
				__( 'You must be logged in to access this board.', 'kanbanwp' ),
				array( 'status' => 401 )
			);
		}

		if ( ! self::board_exists( $board_id ) ) {
			return new WP_Error(
				'kanbanwp_board_not_found',
				__( 'Board not found.', 'kanbanwp' ),
				array( 'status' => 404 )
			);
		}

		return new WP_Error(
			'kanbanwp_forbidden',
			__( 'You do not have permission to perform this action.', 'kanbanwp' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Require a board capability for the current user.
	 *
	 * @param int    $board_id Board ID.
	 * @param string $cap      Capability: view, comment, edit, manage.
	 * @return true|WP_Error True on success, WP_Error otherwise.
	 */
	public static function require_board( $board_id, $cap ) {
		$board_id = absint( $board_id );
		$meta_cap = array_search( sanitize_key( $cap ), self::BOARD_META_CAPS, true );

		if ( $meta_cap && current_user_can( $meta_cap, $board_id ) ) {
			return true;
		}

		return self::board_error( $board_id );
	}

	/**
	 * Whether a user may see internal tasks/comments on a board.
	 *
	 * Goes through user_can( $user_id, 'kanbanwp_view_internal', $board_id ).
	 *
	 * @param int $user_id  User ID.
	 * @param int $board_id Board ID.
	 * @return bool
	 */
	public static function can_view_internal( $user_id, $board_id ) {
		$user_id = absint( $user_id );
		return $user_id && user_can( $user_id, 'kanbanwp_view_internal', absint( $board_id ) );
	}
}
