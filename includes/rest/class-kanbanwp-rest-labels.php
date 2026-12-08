<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * KanbanWP REST API — Labels controller.
 *
 * @package KanbanWP
 */

class KanbanWP_REST_Labels {

	public static function register_routes() {
		$ns = KanbanWP_Rest::NS;

		register_rest_route(
			$ns,
			'/boards/(?P<board_id>\d+)/labels',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( 'KanbanWP_REST_Labels', 'list_labels' ),
					'permission_callback' => array( 'KanbanWP_REST_Labels', 'can_view' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( 'KanbanWP_REST_Labels', 'create_label' ),
					'permission_callback' => array( 'KanbanWP_REST_Labels', 'can_edit' ),
					'args'                => array(
						'name'  => array(
							'required' => true,
							'type'     => 'string',
						),
						'color' => array( 'type' => 'string' ),
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/labels/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( 'KanbanWP_REST_Labels', 'get_label' ),
					'permission_callback' => array( 'KanbanWP_REST_Labels', 'can_view_label' ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( 'KanbanWP_REST_Labels', 'update_label' ),
					'permission_callback' => array( 'KanbanWP_REST_Labels', 'can_edit_label' ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( 'KanbanWP_REST_Labels', 'delete_label' ),
					'permission_callback' => array( 'KanbanWP_REST_Labels', 'can_edit_label' ),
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

	public static function can_edit( $request ) {
		$board_id = absint( $request['board_id'] );
		if ( current_user_can( 'kanbanwp_edit_board', $board_id ) ) {
			return true;
		}
		return KanbanWP_Capabilities::board_error( $board_id );
	}

	protected static function label_board_id( $request ) {
		$label = KanbanWP_Label::get( absint( $request['id'] ) );
		if ( ! $label ) {
			return 0;
		}
		return (int) $label->board_id;
	}

	public static function can_view_label( $request ) {
		if ( ! current_user_can( 'kanbanwp_access' ) ) {
			return KanbanWP_Capabilities::access_error();
		}
		$board_id = self::label_board_id( $request );
		if ( ! $board_id ) {
			return KanbanWP_Rest::error( 'kanbanwp_not_found', __( 'Label not found.', 'kanbanwp' ), 404 );
		}
		if ( current_user_can( 'kanbanwp_view_board', $board_id ) ) {
			return true;
		}
		return KanbanWP_Capabilities::board_error( $board_id );
	}

	public static function can_edit_label( $request ) {
		if ( ! current_user_can( 'kanbanwp_access' ) ) {
			return KanbanWP_Capabilities::access_error();
		}
		$board_id = self::label_board_id( $request );
		if ( ! $board_id ) {
			return KanbanWP_Rest::error( 'kanbanwp_not_found', __( 'Label not found.', 'kanbanwp' ), 404 );
		}
		if ( current_user_can( 'kanbanwp_edit_board', $board_id ) ) {
			return true;
		}
		return KanbanWP_Capabilities::board_error( $board_id );
	}

	public static function list_labels( $request ) {
		$board_id = absint( $request['board_id'] );
		$out      = array();
		foreach ( (array) KanbanWP_Label::for_board( $board_id ) as $l ) {
			$out[] = KanbanWP_Rest::prepare_label( $l );
		}
		return new WP_REST_Response( $out, 200 );
	}

	public static function create_label( $request ) {
		$board_id = absint( $request['board_id'] );
		$name     = sanitize_text_field( $request->get_param( 'name' ) );
		if ( '' === $name ) {
			return KanbanWP_Rest::error( 'kanbanwp_bad_request', __( 'Label name is required.', 'kanbanwp' ), 400 );
		}
		$color = sanitize_hex_color( (string) $request->get_param( 'color' ) );
		if ( ! $color ) {
			$color = '#64748b';
		}
		$result = KanbanWP_Label::create(
			array(
				'board_id' => $board_id,
				'name'     => $name,
				'color'    => $color,
			)
		);
		if ( is_wp_error( $result ) ) {
			return KanbanWP_Rest::error( 'kanbanwp_create_failed', $result->get_error_message(), 500 );
		}
		$label = KanbanWP_Label::get( (int) $result );
		if ( ! $label ) {
			return KanbanWP_Rest::error( 'kanbanwp_create_failed', __( 'Could not create label.', 'kanbanwp' ), 500 );
		}
		KanbanWP_Rest::log_activity( $board_id, 'label.created', 0, array( 'name' => $name ) );
		return new WP_REST_Response( KanbanWP_Rest::prepare_label( $label ), 201 );
	}

	public static function get_label( $request ) {
		$label = KanbanWP_Label::get( absint( $request['id'] ) );
		if ( ! $label ) {
			return KanbanWP_Rest::error( 'kanbanwp_not_found', __( 'Label not found.', 'kanbanwp' ), 404 );
		}
		return new WP_REST_Response( KanbanWP_Rest::prepare_label( $label ), 200 );
	}

	public static function update_label( $request ) {
		$label_id = absint( $request['id'] );
		$label    = KanbanWP_Label::get( $label_id );
		if ( ! $label ) {
			return KanbanWP_Rest::error( 'kanbanwp_not_found', __( 'Label not found.', 'kanbanwp' ), 404 );
		}
		$data = array();
		if ( null !== $request->get_param( 'name' ) ) {
			$data['name'] = sanitize_text_field( $request->get_param( 'name' ) );
		}
		if ( null !== $request->get_param( 'color' ) ) {
			$color = sanitize_hex_color( $request->get_param( 'color' ) );
			if ( $color ) {
				$data['color'] = $color;
			}
		}
		if ( empty( $data ) ) {
			return KanbanWP_Rest::error( 'kanbanwp_bad_request', __( 'Nothing to update.', 'kanbanwp' ), 400 );
		}
		KanbanWP_Label::update( $label_id, $data );
		$label = KanbanWP_Label::get( $label_id );
		return new WP_REST_Response( KanbanWP_Rest::prepare_label( $label ), 200 );
	}

	public static function delete_label( $request ) {
		$label_id = absint( $request['id'] );
		$label    = KanbanWP_Label::get( $label_id );
		if ( ! $label ) {
			return KanbanWP_Rest::error( 'kanbanwp_not_found', __( 'Label not found.', 'kanbanwp' ), 404 );
		}
		$board_id = (int) $label->board_id;

		// Detach the label from all tasks on the board.
		if ( class_exists( 'KanbanWP_Task' ) ) {
			foreach ( (array) KanbanWP_Task::for_board( $board_id ) as $t ) {
				$labels = KanbanWP_Rest::id_list_str( isset( $t->labels ) ? $t->labels : array() );
				if ( KanbanWP_Rest::id_in( $label_id, $labels ) ) {
					$labels = array_values(
						array_filter(
							$labels,
							function ( $lid ) use ( $label_id ) {
								return (string) $lid !== (string) $label_id;
							}
						)
					);
					KanbanWP_Task::update( (int) $t->id, array( 'labels' => wp_json_encode( $labels ) ) );
				}
			}
		}

		KanbanWP_Label::delete( $label_id );
		KanbanWP_Rest::log_activity( $board_id, 'label.deleted', 0, array( 'name' => $label->name ) );
		return new WP_REST_Response(
			array(
				'deleted' => true,
				'id'      => $label_id,
			),
			200
		);
	}
}

add_action( 'rest_api_init', array( 'KanbanWP_REST_Labels', 'register_routes' ) );
