<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * KanbanWP REST API — Stages controller + stage automation helper.
 *
 * @package KanbanWP
 */

class KanbanWP_REST_Stages {

	public static function register_routes() {
		$ns = KanbanWP_Rest::NS;

		register_rest_route(
			$ns,
			'/boards/(?P<board_id>\d+)/stages',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( 'KanbanWP_REST_Stages', 'list_stages' ),
					'permission_callback' => array( 'KanbanWP_REST_Stages', 'can_view_board' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( 'KanbanWP_REST_Stages', 'create_stage' ),
					'permission_callback' => array( 'KanbanWP_REST_Stages', 'can_edit_board' ),
					'args'                => array(
						'name'       => array(
							'required' => true,
							'type'     => 'string',
						),
						'color'      => array( 'type' => 'string' ),
						'wip_limit'  => array( 'type' => 'integer' ),
						'automation' => array( 'type' => array( 'string', 'object' ) ),
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/boards/(?P<board_id>\d+)/stages/reorder',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( 'KanbanWP_REST_Stages', 'reorder_stages' ),
					'permission_callback' => array( 'KanbanWP_REST_Stages', 'can_edit_board' ),
					'args'                => array(
						'ordered_ids' => array(
							'required' => true,
							'type'     => 'array',
						),
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/stages/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( 'KanbanWP_REST_Stages', 'get_stage' ),
					'permission_callback' => array( 'KanbanWP_REST_Stages', 'can_view_stage' ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( 'KanbanWP_REST_Stages', 'update_stage' ),
					'permission_callback' => array( 'KanbanWP_REST_Stages', 'can_edit_stage' ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( 'KanbanWP_REST_Stages', 'delete_stage' ),
					'permission_callback' => array( 'KanbanWP_REST_Stages', 'can_edit_stage' ),
				),
			)
		);
	}

	// Permissions -----------------------------------------------------------

	public static function can_view_board( $request ) {
		$board_id = absint( $request['board_id'] );
		if ( current_user_can( 'kanbanwp_view_board', $board_id ) ) {
			return true;
		}
		return KanbanWP_Capabilities::board_error( $board_id );
	}

	public static function can_edit_board( $request ) {
		$board_id = absint( $request['board_id'] );
		if ( current_user_can( 'kanbanwp_edit_board', $board_id ) ) {
			return true;
		}
		return KanbanWP_Capabilities::board_error( $board_id );
	}

	protected static function stage_board_id( $request ) {
		$stage = KanbanWP_Stage::get( absint( $request['id'] ) );
		if ( ! $stage ) {
			return 0;
		}
		return (int) $stage->board_id;
	}

	public static function can_view_stage( $request ) {
		if ( ! current_user_can( 'kanbanwp_access' ) ) {
			return KanbanWP_Capabilities::access_error();
		}
		$board_id = self::stage_board_id( $request );
		if ( ! $board_id ) {
			return KanbanWP_Rest::error( 'kanbanwp_not_found', __( 'Stage not found.', 'kanbanwp' ), 404 );
		}
		if ( current_user_can( 'kanbanwp_view_board', $board_id ) ) {
			return true;
		}
		return KanbanWP_Capabilities::board_error( $board_id );
	}

	public static function can_edit_stage( $request ) {
		if ( ! current_user_can( 'kanbanwp_access' ) ) {
			return KanbanWP_Capabilities::access_error();
		}
		$board_id = self::stage_board_id( $request );
		if ( ! $board_id ) {
			return KanbanWP_Rest::error( 'kanbanwp_not_found', __( 'Stage not found.', 'kanbanwp' ), 404 );
		}
		if ( current_user_can( 'kanbanwp_edit_board', $board_id ) ) {
			return true;
		}
		return KanbanWP_Capabilities::board_error( $board_id );
	}

	// Handlers --------------------------------------------------------------

	public static function list_stages( $request ) {
		$board_id = absint( $request['board_id'] );
		$out      = array();
		foreach ( (array) KanbanWP_Stage::for_board( $board_id ) as $s ) {
			$out[] = KanbanWP_Rest::prepare_stage( $s, $board_id );
		}
		return new WP_REST_Response( $out, 200 );
	}

	public static function create_stage( $request ) {
		$board_id = absint( $request['board_id'] );
		$name     = sanitize_text_field( $request->get_param( 'name' ) );
		if ( '' === $name ) {
			return KanbanWP_Rest::error( 'kanbanwp_bad_request', __( 'Stage name is required.', 'kanbanwp' ), 400 );
		}
		// The stage model only stores automation passed as an array.
		$result   = KanbanWP_Stage::create(
			array(
				'board_id'   => $board_id,
				'name'       => $name,
				'color'      => sanitize_hex_color( (string) $request->get_param( 'color' ) ),
				'wip_limit'  => absint( $request->get_param( 'wip_limit' ) ),
				'automation' => self::clean_automation( $request->get_param( 'automation' ), $board_id ),
			)
		);
		$stage_id = 0;
		if ( is_wp_error( $result ) ) {
			return KanbanWP_Rest::error( 'kanbanwp_create_failed', $result->get_error_message(), 500 );
		}
		$stage_id = (int) $result;
		$stage    = KanbanWP_Stage::get( $stage_id );
		if ( ! $stage ) {
			return KanbanWP_Rest::error( 'kanbanwp_create_failed', __( 'Could not create stage.', 'kanbanwp' ), 500 );
		}
		KanbanWP_Rest::log_activity( $board_id, 'stage.created', 0, array( 'name' => $name ) );
		return new WP_REST_Response( KanbanWP_Rest::prepare_stage( $stage, $board_id ), 201 );
	}

	public static function get_stage( $request ) {
		$stage = KanbanWP_Stage::get( absint( $request['id'] ) );
		if ( ! $stage ) {
			return KanbanWP_Rest::error( 'kanbanwp_not_found', __( 'Stage not found.', 'kanbanwp' ), 404 );
		}
		return new WP_REST_Response( KanbanWP_Rest::prepare_stage( $stage ), 200 );
	}

	public static function update_stage( $request ) {
		$stage_id = absint( $request['id'] );
		$stage    = KanbanWP_Stage::get( $stage_id );
		if ( ! $stage ) {
			return KanbanWP_Rest::error( 'kanbanwp_not_found', __( 'Stage not found.', 'kanbanwp' ), 404 );
		}
		$data = array();
		if ( null !== $request->get_param( 'name' ) ) {
			$data['name'] = sanitize_text_field( $request->get_param( 'name' ) );
		}
		if ( null !== $request->get_param( 'color' ) ) {
			$data['color'] = sanitize_hex_color( $request->get_param( 'color' ) );
		}
		if ( null !== $request->get_param( 'wip_limit' ) ) {
			$data['wip_limit'] = absint( $request->get_param( 'wip_limit' ) );
		}
		if ( null !== $request->get_param( 'automation' ) ) {
			$data['automation'] = self::clean_automation( $request->get_param( 'automation' ), (int) $stage->board_id );
		}
		if ( empty( $data ) ) {
			return KanbanWP_Rest::error( 'kanbanwp_bad_request', __( 'Nothing to update.', 'kanbanwp' ), 400 );
		}
		KanbanWP_Stage::update( $stage_id, $data );
		KanbanWP_Rest::log_activity( (int) $stage->board_id, 'stage.updated', 0, array( 'name' => $stage->name ) );
		$stage = KanbanWP_Stage::get( $stage_id );
		return new WP_REST_Response( KanbanWP_Rest::prepare_stage( $stage ), 200 );
	}

	public static function delete_stage( $request ) {
		$stage_id = absint( $request['id'] );
		$stage    = KanbanWP_Stage::get( $stage_id );
		if ( ! $stage ) {
			return KanbanWP_Rest::error( 'kanbanwp_not_found', __( 'Stage not found.', 'kanbanwp' ), 404 );
		}
		$board_id = (int) $stage->board_id;

		// Re-home tasks (archived ones too): move them to the end of the first
		// remaining stage. The last stage of a board can't be deleted.
		$tasks = array();
		if ( class_exists( 'KanbanWP_Task' ) ) {
			foreach ( (array) KanbanWP_Task::for_board(
				$board_id,
				array(
					'archived' => 'all',
					'stage_id' => $stage_id,
				)
			) as $t ) {
				if ( (int) $t->stage_id === $stage_id ) {
					$tasks[] = $t;
				}
			}
		}
		$fallback = 0;
		foreach ( (array) KanbanWP_Stage::for_board( $board_id ) as $s ) {
			if ( (int) $s->id !== $stage_id ) {
				$fallback = (int) $s->id;
				break;
			}
		}
		if ( ! $fallback ) {
			// Never delete tasks as a side effect: a board keeps at least one stage.
			return KanbanWP_Rest::error( 'kanbanwp_last_stage', __( 'A board needs at least one stage. Add another stage before deleting this one.', 'kanbanwp' ), 400 );
		}
		foreach ( $tasks as $t ) {
			KanbanWP_Task::move( (int) $t->id, $fallback );
		}
		if ( $tasks ) {
			KanbanWP_REST_Tasks::renumber_stage( $board_id, $fallback );
		}

		KanbanWP_Stage::delete( $stage_id );
		KanbanWP_Rest::log_activity( $board_id, 'stage.deleted', 0, array( 'name' => $stage->name ) );
		return new WP_REST_Response(
			array(
				'deleted' => true,
				'id'      => $stage_id,
			),
			200
		);
	}

	public static function reorder_stages( $request ) {
		$board_id = absint( $request['board_id'] );
		$ordered  = $request->get_param( 'ordered_ids' );
		if ( ! is_array( $ordered ) ) {
			return KanbanWP_Rest::error( 'kanbanwp_bad_request', __( 'ordered_ids must be an array.', 'kanbanwp' ), 400 );
		}
		$ordered_ids = array();
		foreach ( $ordered as $sid ) {
			$sid = absint( $sid );
			if ( ! $sid ) {
				continue;
			}
			$stage = KanbanWP_Rest::stage_in_board( $sid, $board_id );
			if ( is_wp_error( $stage ) ) {
				return $stage;
			}
			$ordered_ids[] = $sid;
		}
		KanbanWP_Stage::reorder( $board_id, $ordered_ids );
		KanbanWP_Rest::log_activity( $board_id, 'stage.reordered' );
		return self::list_stages( $request );
	}

	// Stage automation ------------------------------------------------------

	/**
	 * Stage automation from a request, limited to the on_enter keys that
	 * apply_on_enter_automation() reads. Labels must be on the board and
	 * assigned users must be able to view it.
	 *
	 * @param mixed $raw      Array or JSON string.
	 * @param int   $board_id Board ID.
	 * @return array
	 */
	public static function clean_automation( $raw, $board_id ) {
		$automation = KanbanWP_Rest::json_arr( $raw );
		$on         = isset( $automation['on_enter'] ) && is_array( $automation['on_enter'] ) ? $automation['on_enter'] : array();
		$clean      = array();

		if ( ! empty( $on['add_labels'] ) ) {
			$board_labels = array();
			foreach ( (array) KanbanWP_Label::for_board( $board_id ) as $l ) {
				$board_labels[ (int) $l->id ] = true;
			}
			$labels = array();
			foreach ( KanbanWP_Rest::id_list( $on['add_labels'] ) as $lid ) {
				if ( isset( $board_labels[ $lid ] ) ) {
					$labels[] = $lid;
				}
			}
			if ( $labels ) {
				$clean['add_labels'] = $labels;
			}
		}
		if ( ! empty( $on['assign'] ) ) {
			$users = KanbanWP_Rest::board_users( $on['assign'], $board_id );
			if ( $users ) {
				$clean['assign'] = $users;
			}
		}
		if ( isset( $on['set_priority'] ) && is_scalar( $on['set_priority'] ) ) {
			$prio = sanitize_key( (string) $on['set_priority'] );
			if ( in_array( $prio, array( 'low', 'normal', 'high', 'urgent' ), true ) ) {
				$clean['set_priority'] = $prio;
			}
		}
		if ( ! empty( $on['due_in_days'] ) && is_scalar( $on['due_in_days'] ) ) {
			$days = min( absint( $on['due_in_days'] ), 3650 );
			if ( $days ) {
				$clean['due_in_days'] = $days;
			}
		}
		if ( isset( $on['add_comment'] ) && is_scalar( $on['add_comment'] ) ) {
			$comment = trim( wp_kses_post( (string) $on['add_comment'] ) );
			if ( '' !== $comment ) {
				$clean['add_comment'] = $comment;
			}
		}

		return $clean ? array( 'on_enter' => $clean ) : array();
	}

	/**
	 * Apply a stage's on_enter automation to a task that just moved into it.
	 *
	 * automation JSON shape:
	 * { "on_enter": { "add_labels":[ids], "assign":[user_ids], "set_priority":"", "due_in_days":int, "add_comment":"" } }
	 *
	 * @param int          $task_id Task that entered the stage.
	 * @param array|object $stage   Stage row.
	 * @return array List of applied automation keys (for activity details).
	 */
	public static function apply_on_enter_automation( $task_id, $stage ) {
		$task_id = absint( $task_id );
		$stage   = (array) $stage;
		if ( ! $task_id || empty( $stage['automation'] ) ) {
			return array();
		}
		$automation = KanbanWP_Rest::json_arr( $stage['automation'] );
		$on_enter   = isset( $automation['on_enter'] ) && is_array( $automation['on_enter'] ) ? $automation['on_enter'] : array();
		if ( empty( $on_enter ) ) {
			return array();
		}

		$task = KanbanWP_Task::get( $task_id );
		if ( ! $task ) {
			return array();
		}
		$task     = (array) $task;
		$board_id = (int) $task['board_id'];
		$applied  = array();
		$update   = array();

		// Add labels (merge with existing; stored as string IDs).
		if ( ! empty( $on_enter['add_labels'] ) ) {
			$labels = KanbanWP_Rest::id_list_str( isset( $task['labels'] ) ? $task['labels'] : ( isset( $task['label_ids'] ) ? $task['label_ids'] : array() ) );
			foreach ( KanbanWP_Rest::id_list( $on_enter['add_labels'] ) as $lid ) {
				if ( ! KanbanWP_Rest::id_in( $lid, $labels ) ) {
					$labels[] = (string) $lid;
				}
			}
			$update['labels'] = wp_json_encode( array_values( $labels ) );
			$applied[]        = 'add_labels';
		}

		// Assign users (merge; fire assigned action for newcomers). Users who
		// lost access to the board since the rule was saved are skipped.
		if ( ! empty( $on_enter['assign'] ) ) {
			$assignees = KanbanWP_Rest::id_list_str( isset( $task['assignees'] ) ? $task['assignees'] : array() );
			$new       = array();
			foreach ( KanbanWP_Rest::board_users( $on_enter['assign'], $board_id ) as $auid ) {
				if ( ! KanbanWP_Rest::id_in( $auid, $assignees ) ) {
					$assignees[] = (string) $auid;
					$new[]       = $auid;
				}
			}
			if ( $new ) {
				$update['assignees'] = wp_json_encode( array_values( $assignees ) );
				foreach ( $new as $auid ) {
					do_action( 'kanbanwp_task_assigned', $task_id, $auid, KanbanWP_Rest::me() );
				}
				$applied[] = 'assign';
			}
		}

		// Set priority.
		if ( ! empty( $on_enter['set_priority'] ) ) {
			$prio = sanitize_key( $on_enter['set_priority'] );
			if ( in_array( $prio, array( 'low', 'normal', 'high', 'urgent' ), true ) ) {
				$update['priority'] = $prio;
				$applied[]          = 'set_priority';
			}
		}

		// Set due date relative to today (only when the task has none).
		if ( ! empty( $on_enter['due_in_days'] ) && empty( $task['due_date'] ) ) {
			$days               = absint( $on_enter['due_in_days'] );
			$update['due_date'] = gmdate( 'Y-m-d', strtotime( '+' . $days . ' days' ) );
			$applied[]          = 'due_in_days';
		}

		if ( ! empty( $update ) ) {
			KanbanWP_Task::update( $task_id, $update );
		}

		// Add an automation comment.
		if ( ! empty( $on_enter['add_comment'] ) && class_exists( 'KanbanWP_Comment' ) ) {
			$cid = KanbanWP_Comment::create(
				array(
					'task_id' => $task_id,
					'user_id' => 0,
					'content' => wp_kses_post( $on_enter['add_comment'] ),
				)
			);
			if ( $cid ) {
				$applied[] = 'add_comment';
			}
		}

		if ( $applied ) {
			KanbanWP_Rest::log_activity(
				$board_id,
				'task.automation',
				$task_id,
				array(
					'stage'   => isset( $stage['name'] ) ? $stage['name'] : '',
					'applied' => $applied,
				)
			);
		}

		return $applied;
	}
}

add_action( 'rest_api_init', array( 'KanbanWP_REST_Stages', 'register_routes' ) );
