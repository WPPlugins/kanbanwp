<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * KanbanWP REST API — Saved views controller.
 *
 * @package KanbanWP
 */

class KanbanWP_REST_Views {

	public static function register_routes() {
		$ns = KanbanWP_Rest::NS;

		register_rest_route(
			$ns,
			'/boards/(?P<board_id>\d+)/views',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( 'KanbanWP_REST_Views', 'list_views' ),
					'permission_callback' => array( 'KanbanWP_REST_Views', 'can_view' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( 'KanbanWP_REST_Views', 'create_view' ),
					'permission_callback' => array( 'KanbanWP_REST_Views', 'can_view' ),
					'args'                => array(
						'name'    => array(
							'required' => true,
							'type'     => 'string',
						),
						'shared'  => array( 'type' => 'boolean' ),
						// The board app sends an object; a JSON string also works.
						'filters' => array( 'type' => array( 'object', 'string' ) ),
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/views/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( 'KanbanWP_REST_Views', 'get_view' ),
					'permission_callback' => array( 'KanbanWP_REST_Views', 'can_view_view' ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( 'KanbanWP_REST_Views', 'update_view' ),
					'permission_callback' => array( 'KanbanWP_REST_Views', 'can_modify_view' ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( 'KanbanWP_REST_Views', 'delete_view' ),
					'permission_callback' => array( 'KanbanWP_REST_Views', 'can_modify_view' ),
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

	protected static function view_board_id( $request ) {
		$view = KanbanWP_View::get( absint( $request['id'] ) );
		if ( ! $view ) {
			return 0;
		}
		return (int) $view->board_id;
	}

	public static function can_view_view( $request ) {
		if ( ! current_user_can( 'kanbanwp_access' ) ) {
			return KanbanWP_Capabilities::access_error();
		}
		$view = KanbanWP_View::get( absint( $request['id'] ) );
		if ( ! $view ) {
			return KanbanWP_Rest::error( 'kanbanwp_not_found', __( 'View not found.', 'kanbanwp' ), 404 );
		}
		if ( ! current_user_can( 'kanbanwp_view_board', (int) $view->board_id ) ) {
			return KanbanWP_Capabilities::board_error( (int) $view->board_id );
		}
		// Private views are only visible to their owner (or board managers).
		if ( empty( $view->shared ) && (int) $view->user_id !== KanbanWP_Rest::me() ) {
			if ( ! current_user_can( 'kanbanwp_manage_board', (int) $view->board_id ) ) {
				return KanbanWP_Rest::error( 'kanbanwp_forbidden', __( 'You do not have permission to view this saved view.', 'kanbanwp' ), 403 );
			}
		}
		return true;
	}

	/**
	 * Owner of the view (while still able to view its board), or anyone with
	 * manage on the board. A user removed from the board loses access to
	 * the views they created there.
	 */
	public static function can_modify_view( $request ) {
		if ( ! current_user_can( 'kanbanwp_access' ) ) {
			return KanbanWP_Capabilities::access_error();
		}
		$view = KanbanWP_View::get( absint( $request['id'] ) );
		if ( ! $view ) {
			return KanbanWP_Rest::error( 'kanbanwp_not_found', __( 'View not found.', 'kanbanwp' ), 404 );
		}
		$board_id = (int) $view->board_id;
		if ( ! current_user_can( 'kanbanwp_view_board', $board_id ) ) {
			return KanbanWP_Capabilities::board_error( $board_id );
		}
		if ( (int) $view->user_id === KanbanWP_Rest::me() ) {
			return true;
		}
		if ( current_user_can( 'kanbanwp_manage_board', $board_id ) ) {
			return true;
		}
		return KanbanWP_Capabilities::board_error( $board_id );
	}

	/**
	 * Saved filter values, as the board app sends them: an object (or its JSON
	 * string) with the toolbar's filter keys. Other keys are dropped.
	 *
	 * @param mixed $filters Raw value.
	 * @return array
	 */
	public static function clean_filters( $filters ) {
		if ( is_string( $filters ) ) {
			$filters = json_decode( $filters, true );
		}
		$clean = array();
		if ( ! is_array( $filters ) ) {
			return $clean;
		}
		foreach ( array( 'search', 'assignee', 'label', 'priority', 'due' ) as $key ) {
			if ( isset( $filters[ $key ] ) && is_scalar( $filters[ $key ] ) ) {
				$clean[ $key ] = substr( sanitize_text_field( (string) $filters[ $key ] ), 0, 200 );
			}
		}
		return $clean;
	}

	public static function list_views( $request ) {
		$board_id = absint( $request['board_id'] );
		$me       = KanbanWP_Rest::me();
		$views    = KanbanWP_View::for_board_user( $board_id, $me );
		$out      = array();
		foreach ( (array) $views as $v ) {
			$is_owner  = ( (int) $v->user_id === $me );
			$is_shared = ! empty( $v->shared );
			if ( ! $is_owner && ! $is_shared ) {
				continue;
			}
			$prepared               = KanbanWP_Rest::prepare_view( $v );
			$prepared['is_owner']   = $is_owner;
			$prepared['can_modify'] = $is_owner || current_user_can( 'kanbanwp_manage_board', $board_id );
			$out[]                  = $prepared;
		}
		return new WP_REST_Response( $out, 200 );
	}

	public static function create_view( $request ) {
		$board_id = absint( $request['board_id'] );
		$name     = sanitize_text_field( $request->get_param( 'name' ) );
		if ( '' === $name ) {
			return KanbanWP_Rest::error( 'kanbanwp_bad_request', __( 'View name is required.', 'kanbanwp' ), 400 );
		}
		$shared = $request->get_param( 'shared' ) ? 1 : 0;
		// Only users with edit rights may publish shared views.
		if ( $shared && ! current_user_can( 'kanbanwp_edit_board', $board_id ) ) {
			$shared = 0;
		}
		$result = KanbanWP_View::create(
			array(
				'board_id' => $board_id,
				'user_id'  => KanbanWP_Rest::me(),
				'name'     => $name,
				'shared'   => $shared,
				'filters'  => self::clean_filters( $request->get_param( 'filters' ) ),
			)
		);
		if ( is_wp_error( $result ) ) {
			return KanbanWP_Rest::error( 'kanbanwp_create_failed', $result->get_error_message(), 500 );
		}
		$view = KanbanWP_View::get( (int) $result );
		if ( ! $view ) {
			return KanbanWP_Rest::error( 'kanbanwp_create_failed', __( 'Could not save view.', 'kanbanwp' ), 500 );
		}
		return new WP_REST_Response( KanbanWP_Rest::prepare_view( $view ), 201 );
	}

	public static function get_view( $request ) {
		$view = KanbanWP_View::get( absint( $request['id'] ) );
		if ( ! $view ) {
			return KanbanWP_Rest::error( 'kanbanwp_not_found', __( 'View not found.', 'kanbanwp' ), 404 );
		}
		return new WP_REST_Response( KanbanWP_Rest::prepare_view( $view ), 200 );
	}

	public static function update_view( $request ) {
		$view_id = absint( $request['id'] );
		$view    = KanbanWP_View::get( $view_id );
		if ( ! $view ) {
			return KanbanWP_Rest::error( 'kanbanwp_not_found', __( 'View not found.', 'kanbanwp' ), 404 );
		}
		$data = array();
		if ( null !== $request->get_param( 'name' ) ) {
			$data['name'] = sanitize_text_field( $request->get_param( 'name' ) );
		}
		if ( null !== $request->get_param( 'filters' ) ) {
			$data['filters'] = self::clean_filters( $request->get_param( 'filters' ) );
		}
		if ( null !== $request->get_param( 'shared' ) ) {
			// Sharing/unsharing needs manage; owner may keep it personal.
			$want_shared = $request->get_param( 'shared' ) ? 1 : 0;
			if ( $want_shared && ! current_user_can( 'kanbanwp_manage_board', (int) $view->board_id ) ) {
				return KanbanWP_Rest::error( 'kanbanwp_forbidden', __( 'Only board managers can share views.', 'kanbanwp' ), 403 );
			}
			$data['shared'] = $want_shared;
		}
		if ( empty( $data ) ) {
			return KanbanWP_Rest::error( 'kanbanwp_bad_request', __( 'Nothing to update.', 'kanbanwp' ), 400 );
		}
		KanbanWP_View::update( $view_id, $data );
		$view = KanbanWP_View::get( $view_id );
		return new WP_REST_Response( KanbanWP_Rest::prepare_view( $view ), 200 );
	}

	public static function delete_view( $request ) {
		$view_id = absint( $request['id'] );
		$view    = KanbanWP_View::get( $view_id );
		if ( ! $view ) {
			return KanbanWP_Rest::error( 'kanbanwp_not_found', __( 'View not found.', 'kanbanwp' ), 404 );
		}
		KanbanWP_View::delete( $view_id );
		return new WP_REST_Response(
			array(
				'deleted' => true,
				'id'      => $view_id,
			),
			200
		);
	}
}

add_action( 'rest_api_init', array( 'KanbanWP_REST_Views', 'register_routes' ) );
