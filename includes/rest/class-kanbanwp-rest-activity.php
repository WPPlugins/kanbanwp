<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * KanbanWP REST API — Board activity controller.
 *
 * @package KanbanWP
 */

class KanbanWP_REST_Activity {

	public static function register_routes() {
		register_rest_route(
			KanbanWP_Rest::NS,
			'/boards/(?P<board_id>\d+)/activity',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( 'KanbanWP_REST_Activity', 'list_activity' ),
					'permission_callback' => array( 'KanbanWP_REST_Activity', 'can_view' ),
					'args'                => array(
						'limit'   => array( 'type' => 'integer' ),
						'offset'  => array( 'type' => 'integer' ),
						'task_id' => array( 'type' => 'integer' ),
					),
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

	public static function list_activity( $request ) {
		$board_id = absint( $request['board_id'] );
		$limit    = absint( $request->get_param( 'limit' ) );
		$limit    = $limit ? min( $limit, 200 ) : 50;
		$offset   = absint( $request->get_param( 'offset' ) );

		// The model filters and pages in SQL, so a page is full whenever
		// enough entries exist and the total counts only what this user sees.
		$args  = array(
			'limit'         => $limit,
			'offset'        => $offset,
			// Optional: only the entries about one task of this board.
			'task_id'       => absint( $request->get_param( 'task_id' ) ),
			'internal'      => current_user_can( 'kanbanwp_view_internal', $board_id ),
			'webhooks'      => current_user_can( 'kanbanwp_manage_board', $board_id ),
			// Site-wide webhooks belong to the plugin admins.
			'site_webhooks' => current_user_can( 'kanbanwp_manage' ),
		);
		$items = KanbanWP_Activity::feed( $board_id, $args );
		$total = KanbanWP_Activity::feed_count( $board_id, $args );

		$out = array();
		foreach ( $items as $a ) {
			$out[] = KanbanWP_Rest::prepare_activity( $a );
		}
		$response = new WP_REST_Response( $out, 200 );
		$response->header( 'X-WP-Total', (string) $total );
		return $response;
	}
}

add_action( 'rest_api_init', array( 'KanbanWP_REST_Activity', 'register_routes' ) );
