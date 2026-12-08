<?php
/**
 * KanbanWP — REST notifications.
 *
 * Routes (namespace kanbanwp/v1), all requiring a logged-in user and scoped
 * to the current user's own notifications:
 *  - GET  /notifications?seen=0|1&limit=20&offset=0
 *  - POST /notifications/{id}/read
 *  - POST /notifications/read-all
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class KanbanWP_REST_Notifications {

	/**
	 * Register routes.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Register REST routes.
	 */
	public static function register_routes() {
		register_rest_route(
			'kanbanwp/v1',
			'/notifications',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'list_notifications' ),
				'permission_callback' => array( __CLASS__, 'check_access' ),
				'args'                => array(
					'seen'   => array(
						'type'              => 'integer',
						'default'           => 0,
						'sanitize_callback' => 'absint',
					),
					'limit'  => array(
						'type'              => 'integer',
						'default'           => 20,
						'minimum'           => 1,
						'maximum'           => 100,
						'sanitize_callback' => 'absint',
					),
					'offset' => array(
						'type'              => 'integer',
						'default'           => 0,
						'minimum'           => 0,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
		register_rest_route(
			'kanbanwp/v1',
			'/notifications/(?P<id>\d+)/read',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'mark_read' ),
				'permission_callback' => array( __CLASS__, 'check_access' ),
			)
		);
		register_rest_route(
			'kanbanwp/v1',
			'/notifications/read-all',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'mark_all_read' ),
				'permission_callback' => array( __CLASS__, 'check_access' ),
			)
		);
	}

	/**
	 * Permission: a logged-in user of this site. Every handler reads and
	 * changes only the current user's own notifications.
	 *
	 * @return true|WP_Error
	 */
	public static function check_access() {
		if ( current_user_can( 'kanbanwp_access' ) ) {
			return true;
		}
		return KanbanWP_Capabilities::access_error();
	}

	/**
	 * GET /notifications
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function list_notifications( $request ) {
		if ( ! class_exists( 'KanbanWP_Notification' ) || ! is_callable( array( 'KanbanWP_Notification', 'for_user' ) ) ) {
			return new WP_Error( 'kanbanwp_unavailable', __( 'Notifications are unavailable.', 'kanbanwp' ), array( 'status' => 500 ) );
		}
		$user_id = get_current_user_id();
		$args    = array(
			'seen'   => absint( $request->get_param( 'seen' ) ),
			'limit'  => absint( $request->get_param( 'limit' ) ),
			'offset' => absint( $request->get_param( 'offset' ) ),
		);
		$list    = array();
		foreach ( (array) KanbanWP_Notification::for_user( $user_id, $args ) as $n ) {
			$list[] = (array) $n;
		}
		$unread = 0;
		if ( is_callable( array( 'KanbanWP_Notification', 'unread_count' ) ) ) {
			$unread = (int) KanbanWP_Notification::unread_count( $user_id );
		}
		return rest_ensure_response(
			array(
				'notifications' => $list,
				'unread'        => $unread,
			)
		);
	}

	/**
	 * POST /notifications/{id}/read — marks one of the current user's own
	 * notifications as read. The model enforces ownership (id + user_id).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function mark_read( $request ) {
		if ( ! class_exists( 'KanbanWP_Notification' ) || ! is_callable( array( 'KanbanWP_Notification', 'mark_read' ) ) ) {
			return new WP_Error( 'kanbanwp_unavailable', __( 'Notifications are unavailable.', 'kanbanwp' ), array( 'status' => 500 ) );
		}
		$user_id = get_current_user_id();
		$id      = absint( $request['id'] );
		$ok      = KanbanWP_Notification::mark_read( $id, $user_id );
		if ( ! $ok ) {
			return new WP_Error( 'kanbanwp_not_found', __( 'Notification not found.', 'kanbanwp' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response(
			array(
				'id'   => $id,
				'read' => true,
			)
		);
	}

	/**
	 * POST /notifications/read-all
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function mark_all_read( $request ) {
		if ( ! class_exists( 'KanbanWP_Notification' ) || ! is_callable( array( 'KanbanWP_Notification', 'mark_all_read' ) ) ) {
			return new WP_Error( 'kanbanwp_unavailable', __( 'Notifications are unavailable.', 'kanbanwp' ), array( 'status' => 500 ) );
		}
		KanbanWP_Notification::mark_all_read( get_current_user_id() );
		return rest_ensure_response( array( 'read_all' => true ) );
	}
}

KanbanWP_REST_Notifications::init();
