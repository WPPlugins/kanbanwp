<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * KanbanWP REST API — Tasks controller.
 *
 * @package KanbanWP
 */

class KanbanWP_REST_Tasks {

	/**
	 * Most tasks one bulk request may change. Each task can send
	 * notifications and webhooks, so the work per request stays bounded.
	 */
	const BULK_MAX = 200;

	public static function register_routes() {
		$ns = KanbanWP_Rest::NS;

		register_rest_route(
			$ns,
			'/boards/(?P<board_id>\d+)/tasks',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( 'KanbanWP_REST_Tasks', 'list_tasks' ),
					'permission_callback' => array( 'KanbanWP_REST_Tasks', 'can_view_board' ),
					'args'                => array(
						'order'   => array(
							'type' => 'string',
							'enum' => array( 'asc', 'desc', 'ASC', 'DESC' ),
						),
						'orderby' => array(
							'type' => 'string',
							'enum' => array( '', 'position', 'due_date', 'priority', 'updated_at', 'title' ),
						),
						'limit'   => array( 'type' => 'integer' ),
						'offset'  => array( 'type' => 'integer' ),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( 'KanbanWP_REST_Tasks', 'create_task' ),
					'permission_callback' => array( 'KanbanWP_REST_Tasks', 'can_edit_board' ),
					'args'                => array(
						'title'    => array(
							'required' => true,
							'type'     => 'string',
						),
						'stage_id' => array( 'type' => 'integer' ),
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/boards/(?P<board_id>\d+)/tasks/bulk',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( 'KanbanWP_REST_Tasks', 'bulk_tasks' ),
					'permission_callback' => array( 'KanbanWP_REST_Tasks', 'can_bulk' ),
					'args'                => array(
						'action'   => array(
							'required' => true,
							'type'     => 'string',
							'enum'     => array( 'archive', 'unarchive', 'delete', 'move', 'set_priority', 'add_label', 'assign' ),
						),
						'task_ids' => array(
							'required' => true,
							'type'     => 'array',
							'maxItems' => self::BULK_MAX,
						),
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/tasks/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( 'KanbanWP_REST_Tasks', 'get_task' ),
					'permission_callback' => array( 'KanbanWP_REST_Tasks', 'can_view_task' ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( 'KanbanWP_REST_Tasks', 'update_task' ),
					'permission_callback' => array( 'KanbanWP_REST_Tasks', 'can_edit_task' ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( 'KanbanWP_REST_Tasks', 'delete_task' ),
					'permission_callback' => array( 'KanbanWP_REST_Tasks', 'can_delete_task' ),
				),
			)
		);

		register_rest_route(
			$ns,
			'/tasks/(?P<id>\d+)/move',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( 'KanbanWP_REST_Tasks', 'move_task' ),
					'permission_callback' => array( 'KanbanWP_REST_Tasks', 'can_edit_task' ),
					'args'                => array(
						'stage_id' => array(
							'required' => true,
							'type'     => 'integer',
						),
						'position' => array( 'type' => 'integer' ),
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/tasks/(?P<id>\d+)/watch',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( 'KanbanWP_REST_Tasks', 'toggle_watch' ),
					'permission_callback' => array( 'KanbanWP_REST_Tasks', 'can_edit_task' ),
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

	public static function can_bulk( $request ) {
		$board_id = absint( $request['board_id'] );
		// Every bulk action needs edit; bulk delete also needs manage.
		// Compare the same normalized value bulk_tasks() acts on.
		$is_delete = 'delete' === sanitize_key( (string) $request->get_param( 'action' ) );
		if ( current_user_can( 'kanbanwp_edit_board', $board_id )
			&& ( ! $is_delete || current_user_can( 'kanbanwp_manage_board', $board_id ) ) ) {
			return true;
		}
		return KanbanWP_Capabilities::board_error( $board_id );
	}

	protected static function task_board_id( $request ) {
		$task = KanbanWP_Task::get( absint( $request['id'] ) );
		if ( ! $task ) {
			return 0;
		}
		return (int) $task->board_id;
	}

	/**
	 * @param stdClass|null $task Task row.
	 * @return true|WP_Error
	 */
	protected static function guard_internal( $task ) {
		if ( ! empty( $task->internal ) && ! current_user_can( 'kanbanwp_view_internal', (int) $task->board_id ) ) {
			return KanbanWP_Rest::error( 'kanbanwp_forbidden', __( 'You do not have permission to view this task.', 'kanbanwp' ), 403 );
		}
		return true;
	}

	public static function can_view_task( $request ) {
		if ( ! current_user_can( 'kanbanwp_access' ) ) {
			return KanbanWP_Capabilities::access_error();
		}
		$board_id = self::task_board_id( $request );
		if ( ! $board_id ) {
			return KanbanWP_Rest::error( 'kanbanwp_not_found', __( 'Task not found.', 'kanbanwp' ), 404 );
		}
		if ( ! current_user_can( 'kanbanwp_view_board', $board_id ) ) {
			return KanbanWP_Capabilities::board_error( $board_id );
		}
		$task = KanbanWP_Task::get( absint( $request['id'] ) );
		return self::guard_internal( $task );
	}

	public static function can_edit_task( $request ) {
		if ( ! current_user_can( 'kanbanwp_access' ) ) {
			return KanbanWP_Capabilities::access_error();
		}
		$board_id = self::task_board_id( $request );
		if ( ! $board_id ) {
			return KanbanWP_Rest::error( 'kanbanwp_not_found', __( 'Task not found.', 'kanbanwp' ), 404 );
		}
		if ( ! current_user_can( 'kanbanwp_edit_board', $board_id ) ) {
			return KanbanWP_Capabilities::board_error( $board_id );
		}
		$task = KanbanWP_Task::get( absint( $request['id'] ) );
		return self::guard_internal( $task );
	}

	/**
	 * Deleting a task needs board manage rights, the same as a bulk delete.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function can_delete_task( $request ) {
		if ( ! current_user_can( 'kanbanwp_access' ) ) {
			return KanbanWP_Capabilities::access_error();
		}
		$board_id = self::task_board_id( $request );
		if ( ! $board_id ) {
			return KanbanWP_Rest::error( 'kanbanwp_not_found', __( 'Task not found.', 'kanbanwp' ), 404 );
		}
		// The same two rights a bulk delete needs (see can_bulk()).
		if ( ! current_user_can( 'kanbanwp_edit_board', $board_id ) || ! current_user_can( 'kanbanwp_manage_board', $board_id ) ) {
			return KanbanWP_Capabilities::board_error( $board_id );
		}
		$task = KanbanWP_Task::get( absint( $request['id'] ) );
		return self::guard_internal( $task );
	}

	// Helpers ---------------------------------------------------------------

	/**
	 * Keep only the label IDs that belong to the board.
	 *
	 * @param mixed $ids      Label IDs.
	 * @param int   $board_id Board ID.
	 * @return int[]
	 */
	protected static function board_labels( $ids, $board_id ) {
		$own = array_map( 'intval', wp_list_pluck( KanbanWP_Label::for_board( $board_id ), 'id' ) );
		return array_values( array_intersect( KanbanWP_Rest::id_list( $ids ), $own ) );
	}

	/**
	 * Whitelisted task fields from a request, sanitized, storage-ready.
	 *
	 * @return array|WP_Error Field data, or WP_Error when a value is not allowed.
	 */
	protected static function task_data_from_request( $request, $board_id, $is_new = false ) {
		$data = array();
		$p    = function ( $key ) use ( $request ) {
			return $request->get_param( $key );
		};
		// The task being edited. A new task has none: an "id" in a create
		// request body is ignored, so it can't point at another task.
		$self_id = $is_new ? 0 : absint( $request['id'] );

		if ( null !== $p( 'title' ) ) {
			$data['title'] = sanitize_text_field( $p( 'title' ) );
		}
		if ( null !== $p( 'description' ) ) {
			$data['description'] = wp_kses_post( (string) $p( 'description' ) );
		}
		if ( null !== $p( 'stage_id' ) ) {
			$data['stage_id'] = absint( $p( 'stage_id' ) );
		}
		$parent_internal = false;
		if ( null !== $p( 'parent_id' ) ) {
			$parent_id = absint( $p( 'parent_id' ) );
			if ( $parent_id ) {
				// The parent must be another task on the same board.
				$parent = KanbanWP_Task::get( $parent_id );
				if ( ! $parent || (int) $parent->board_id !== (int) $board_id || ( $self_id && $parent_id === $self_id ) ) {
					return KanbanWP_Rest::error( 'kanbanwp_bad_parent', __( 'The parent task must be another task on the same board.', 'kanbanwp' ), 400 );
				}
				// The parent can't be one of this task's own subtasks.
				if ( $self_id && self::is_descendant( $parent_id, $self_id ) ) {
					return KanbanWP_Rest::error( 'kanbanwp_bad_parent', __( 'A task cannot be the parent of its own parent task.', 'kanbanwp' ), 400 );
				}
				$parent_internal = ! empty( $parent->internal );
			}
			$data['parent_id'] = $parent_id;
		}
		if ( null !== $p( 'priority' ) ) {
			$prio = sanitize_key( $p( 'priority' ) );
			if ( in_array( $prio, array( 'low', 'normal', 'high', 'urgent' ), true ) ) {
				$data['priority'] = $prio;
			}
		}
		if ( null !== $p( 'start_date' ) ) {
			$data['start_date'] = KanbanWP_Rest::date_or_null( $p( 'start_date' ) );
		}
		if ( null !== $p( 'due_date' ) ) {
			$data['due_date'] = KanbanWP_Rest::date_or_null( $p( 'due_date' ) );
		}
		if ( null !== $p( 'assignees' ) ) {
			$ids = KanbanWP_Rest::id_list( $p( 'assignees' ) );
			// Keep only users who can see the board; store as string IDs (kwp_tasks JSON convention).
			$ids               = KanbanWP_Rest::board_users( $ids, $board_id );
			$data['assignees'] = wp_json_encode( KanbanWP_Rest::id_list_str( $ids ) );
		}
		if ( null !== $p( 'labels' ) ) {
			$data['labels'] = wp_json_encode( KanbanWP_Rest::id_list_str( self::board_labels( $p( 'labels' ), $board_id ) ) );
		}
		if ( null !== $p( 'watchers' ) ) {
			$data['watchers'] = wp_json_encode( KanbanWP_Rest::id_list_str( KanbanWP_Rest::board_users( $p( 'watchers' ), $board_id ) ) );
		}
		if ( null !== $p( 'checklist' ) ) {
			$data['checklist'] = wp_json_encode( self::clean_checklist( $p( 'checklist' ) ) );
		}
		if ( null !== $p( 'custom_fields' ) ) {
			$cf = self::clean_custom_fields( $p( 'custom_fields' ) );
			if ( null !== $cf ) {
				$data['custom_fields'] = wp_json_encode( $cf );
			}
		}
		if ( null !== $p( 'recurring' ) ) {
			$rec = $p( 'recurring' );
			if ( is_string( $rec ) ) {
				$rec = json_decode( $rec, true );
			}
			if ( is_array( $rec ) && ! empty( $rec['frequency'] ) && in_array( $rec['frequency'], array( 'daily', 'weekly', 'monthly' ), true ) ) {
				$new_rec = array(
					'frequency' => $rec['frequency'],
					'next_run'  => KanbanWP_Rest::date_or_null( isset( $rec['next_run'] ) ? $rec['next_run'] : gmdate( 'Y-m-d' ) ),
				);
				// Keep the copy count while the frequency stays the same, so the
				// next copy's dates follow on from the last one.
				$current = $self_id ? KanbanWP_Task::get( $self_id ) : null;
				if ( $current && (int) $current->board_id !== (int) $board_id ) {
					$current = null;
				}
				$old_rec = $current ? KanbanWP_Rest::json_arr( $current->recurring ) : array();
				if ( ! empty( $old_rec['copies'] ) && isset( $old_rec['frequency'] ) && $old_rec['frequency'] === $new_rec['frequency'] ) {
					$new_rec['copies'] = (int) $old_rec['copies'];
				}
				$data['recurring'] = wp_json_encode( $new_rec );
			} elseif ( empty( $rec ) ) {
				$data['recurring'] = '';
			}
		}
		if ( null !== $p( 'attachments' ) ) {
			$data['attachments'] = wp_json_encode( self::clean_attachments( $p( 'attachments' ) ) );
		}
		if ( null !== $p( 'dependencies' ) ) {
			// Dependencies must be other tasks on the same board.
			$deps = array();
			foreach ( KanbanWP_Rest::id_list( $p( 'dependencies' ) ) as $dep_id ) {
				if ( $self_id && $dep_id === $self_id ) {
					continue;
				}
				$dep = KanbanWP_Task::get( $dep_id );
				if ( $dep && (int) $dep->board_id === (int) $board_id ) {
					$deps[] = (string) $dep_id;
				}
			}
			$data['dependencies'] = wp_json_encode( $deps );
		}
		if ( null !== $p( 'swimlane' ) ) {
			$data['swimlane'] = sanitize_text_field( $p( 'swimlane' ) );
		}
		if ( null !== $p( 'cover_image_id' ) ) {
			// Only media the current user can read, like clean_attachments().
			$cid                    = absint( $p( 'cover_image_id' ) );
			$data['cover_image_id'] = ( $cid && 'attachment' === get_post_type( $cid ) && current_user_can( 'read_post', $cid ) ) ? $cid : 0;
		}
		if ( null !== $p( 'linked_post_id' ) ) {
			// The task model stores the link in post_id.
			$linked = absint( $p( 'linked_post_id' ) );
			if ( ! $linked || ! get_post( $linked ) ) {
				$linked = 0;
			}
			// Changing the link writes post meta on the new post and deletes it
			// on the old one, so the user must be able to edit both posts.
			if ( $linked ) {
				if ( ! current_user_can( 'edit_post', $linked ) ) {
					return KanbanWP_Rest::error( 'kanbanwp_forbidden', __( 'You cannot edit this post.', 'kanbanwp' ), 403 );
				}
			}
			if ( class_exists( 'KanbanWP_Post_Link' ) ) {
				$check = KanbanWP_Post_Link::check_link_change( $self_id, $linked );
				if ( is_wp_error( $check ) ) {
					return $check;
				}
			}
			$data['post_id'] = $linked;
		}
		if ( null !== $p( 'archived' ) ) {
			$data['archived'] = $p( 'archived' ) ? 1 : 0;
		}
		if ( null !== $p( 'internal_only' ) ) {
			// Only users who can view internal tasks may flag a task internal.
			$want = $p( 'internal_only' ) ? 1 : 0;
			if ( $want && ! current_user_can( 'kanbanwp_view_internal', $board_id ) ) {
				$want = 0;
			}
			$data['internal'] = $want;
		}
		// An existing subtask keeps its parent when parent_id is not sent; it
		// cannot be made public while that parent is internal.
		if ( ! $is_new && ! $parent_internal && isset( $data['internal'] ) && ! $data['internal'] && null === $p( 'parent_id' ) ) {
			$current = KanbanWP_Task::get( $self_id );
			if ( $current && (int) $current->parent_id ) {
				$current_parent  = KanbanWP_Task::get( (int) $current->parent_id );
				$parent_internal = $current_parent && ! empty( $current_parent->internal );
			}
		}
		// Subtasks of an internal task are internal too.
		if ( $parent_internal ) {
			$data['internal'] = 1;
		}
		if ( null !== $p( 'position' ) ) {
			$data['position'] = absint( $p( 'position' ) );
		}

		if ( $is_new ) {
			$data['board_id'] = $board_id;
			if ( ! isset( $data['priority'] ) ) {
				$data['priority'] = 'normal';
			}
		}

		return $data;
	}

	/**
	 * Checklist items from a request or import, sanitized.
	 *
	 * @param mixed $cl Array or JSON string.
	 * @return array
	 */
	public static function clean_checklist( $cl ) {
		if ( is_string( $cl ) ) {
			$cl = json_decode( $cl, true );
		}
		$clean = array();
		if ( is_array( $cl ) ) {
			foreach ( $cl as $item ) {
				if ( ! is_array( $item ) ) {
					$item = array( 'text' => is_scalar( $item ) ? (string) $item : '' );
				}
				$clean[] = array(
					'id'   => isset( $item['id'] ) && is_scalar( $item['id'] ) ? sanitize_text_field( (string) $item['id'] ) : uniqid( 'cl' ),
					'text' => sanitize_text_field( isset( $item['text'] ) && is_scalar( $item['text'] ) ? (string) $item['text'] : '' ),
					'done' => ! empty( $item['done'] ) ? 1 : 0,
				);
			}
		}
		return array_values( $clean );
	}

	/**
	 * Custom field values from a request or import, sanitized.
	 *
	 * @param mixed $cf Array or JSON string.
	 * @return array|null Null when the input is not a list of fields.
	 */
	public static function clean_custom_fields( $cf ) {
		if ( is_string( $cf ) ) {
			$cf = json_decode( $cf, true );
		}
		if ( ! is_array( $cf ) ) {
			return null;
		}
		$safe = array();
		foreach ( $cf as $k => $v ) {
			if ( '_reactions' === $k ) {
				$safe['_reactions'] = self::clean_reactions( $v );
				continue;
			}
			// Field names are shown as typed ("Due by"), so keep case and spaces.
			$k = trim( sanitize_text_field( (string) $k ) );
			if ( function_exists( 'mb_substr' ) ) {
				$k = mb_substr( $k, 0, 100 );
			} else {
				$k = substr( $k, 0, 100 );
			}
			if ( '' === $k || '_reactions' === $k ) {
				continue;
			}
			if ( is_scalar( $v ) ) {
				$safe[ $k ] = sanitize_text_field( (string) $v );
			} elseif ( is_array( $v ) ) {
				$safe[ $k ] = array_values( array_map( 'sanitize_text_field', array_map( 'strval', array_filter( $v, 'is_scalar' ) ) ) );
			}
		}
		return $safe;
	}

	/**
	 * Comment reactions kept in custom_fields: { comment_id: { emoji: [user_id, …] } }.
	 *
	 * @param mixed $reactions Raw value.
	 * @return array
	 */
	protected static function clean_reactions( $reactions ) {
		$safe = array();
		if ( ! is_array( $reactions ) ) {
			return $safe;
		}
		foreach ( $reactions as $comment_id => $by_emoji ) {
			$comment_id = absint( $comment_id );
			if ( ! $comment_id || ! is_array( $by_emoji ) ) {
				continue;
			}
			foreach ( $by_emoji as $emoji => $users ) {
				$emoji = sanitize_text_field( (string) $emoji );
				if ( '' === $emoji || strlen( $emoji ) > 32 || ! is_array( $users ) ) {
					continue;
				}
				$ids = array();
				foreach ( $users as $u ) {
					$u = is_scalar( $u ) ? absint( $u ) : 0;
					if ( $u ) {
						$ids[] = (string) $u;
					}
				}
				$ids = array_values( array_unique( $ids ) );
				if ( $ids ) {
					$safe[ (string) $comment_id ][ $emoji ] = $ids;
				}
			}
		}
		return $safe;
	}

	/**
	 * Attachments from a request or import: only media library items the
	 * current user can read. URL and filename come from the media library.
	 *
	 * @param mixed $atts Array or JSON string.
	 * @return array
	 */
	public static function clean_attachments( $atts ) {
		if ( is_string( $atts ) ) {
			$atts = json_decode( $atts, true );
		}
		$clean = array();
		if ( is_array( $atts ) ) {
			foreach ( $atts as $a ) {
				if ( ! is_array( $a ) ) {
					continue;
				}
				$aid = absint( isset( $a['id'] ) && is_scalar( $a['id'] ) ? $a['id'] : 0 );
				if ( ! $aid || 'attachment' !== get_post_type( $aid ) || ! current_user_can( 'read_post', $aid ) ) {
					continue;
				}
				$clean[] = array(
					'id'       => $aid,
					'url'      => esc_url_raw( (string) wp_get_attachment_url( $aid ) ),
					'filename' => sanitize_file_name( basename( (string) get_attached_file( $aid ) ) ),
				);
			}
		}
		return array_values( $clean );
	}

	/**
	 * Whether $task_id sits under $ancestor_id in the parent chain.
	 */
	protected static function is_descendant( $task_id, $ancestor_id ) {
		$seen = array();
		$id   = (int) $task_id;
		while ( $id && ! isset( $seen[ $id ] ) ) {
			if ( $id === (int) $ancestor_id ) {
				return true;
			}
			$seen[ $id ] = true;
			$t           = KanbanWP_Task::get( $id );
			$id          = $t ? (int) $t->parent_id : 0;
		}
		return false;
	}

	/**
	 * Flag every subtask below a task (archived ones included) as internal.
	 *
	 * @param int $task_id Parent task ID.
	 */
	protected static function mark_subtasks_internal( $task_id ) {
		global $wpdb;
		$table   = KanbanWP_DB::table( 'tasks' );
		$parents = array( (int) $task_id );
		$seen    = array( (int) $task_id => true );
		while ( $parents ) {
			$parent = array_shift( $parents );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
			$children = $wpdb->get_results( $wpdb->prepare( 'SELECT id, internal FROM %i WHERE parent_id = %d', $table, $parent ) );
			foreach ( (array) $children as $child ) {
				$cid = (int) $child->id;
				if ( isset( $seen[ $cid ] ) ) {
					continue;
				}
				$seen[ $cid ] = true;
				if ( empty( $child->internal ) ) {
					KanbanWP_Task::update( $cid, array( 'internal' => 1 ) );
				}
				$parents[] = $cid;
			}
		}
	}

	protected static function first_stage_id( $board_id ) {
		$stages = KanbanWP_Stage::for_board( $board_id );
		if ( is_array( $stages ) && ! empty( $stages ) ) {
			return (int) $stages[0]->id;
		}
		return 0;
	}

	// Handlers --------------------------------------------------------------

	public static function list_tasks( $request ) {
		$board_id          = absint( $request['board_id'] );
		$can_view_internal = current_user_can( 'kanbanwp_view_internal', $board_id );

		$p = function ( $key, $default = null ) use ( $request ) {
			$v = $request->get_param( $key );
			return null === $v ? $default : $v;
		};

		$assignee = $p( 'assignee', '' );
		if ( 'me' === $assignee ) {
			$assignee = KanbanWP_Rest::me();
		}

		// modified_since is UTC (ISO 8601 with Z or an offset); updated_at is site-local time.
		$modified_local = '';
		$modified       = $p( 'modified_since', '' );
		if ( $modified ) {
			$mts = strtotime( (string) $modified );
			if ( $mts ) {
				$modified_local = get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $mts ), 'Y-m-d H:i:s' );
			}
		}

		$due = sanitize_key( $p( 'due', '' ) );

		$orderby = sanitize_key( $p( 'orderby', '' ) );
		if ( ! in_array( $orderby, array( 'due_date', 'priority', 'updated_at', 'title' ), true ) ) {
			$orderby = 'board'; // Stage order, then position in the stage.
		}

		$limit = absint( $p( 'limit', 200 ) );
		$limit = min( max( $limit, 1 ), 500 );

		// Filtering, sorting and paging all run in SQL, so only one page of
		// tasks is loaded however large the board is.
		$args = array(
			'stage_id'       => absint( $p( 'stage_id', 0 ) ),
			'assignee'       => $assignee ? absint( $assignee ) : 0,
			'label'          => absint( $p( 'label', 0 ) ),
			'priority'       => sanitize_key( $p( 'priority', '' ) ),
			'search'         => sanitize_text_field( $p( 'search', '' ) ),
			'due'            => in_array( $due, array( 'overdue', 'today', 'week', 'nodate' ), true ) ? $due : '',
			'archived'       => '1' === (string) $p( 'archived', '0' ) ? 1 : 0,
			// Internal tasks are excluded unless the user may view them.
			'internal'       => $can_view_internal ? null : 0,
			'modified_since' => $modified_local,
			'orderby'        => $orderby,
			'order'          => strtolower( (string) $p( 'order', 'asc' ) ) === 'desc' ? 'DESC' : 'ASC',
			'limit'          => $limit,
			'offset'         => absint( $p( 'offset', 0 ) ),
		);

		$include_subs = (bool) $p( 'include_subtasks', false );

		$out = array();
		foreach ( (array) KanbanWP_Task::for_board( $board_id, $args ) as $t ) {
			$out[] = KanbanWP_Rest::prepare_task( $t, array( 'include_subtasks' => $include_subs ) );
		}

		$response = new WP_REST_Response( $out, 200 );
		$response->header( 'X-WP-Total', (string) KanbanWP_Task::count_for_board( $board_id, $args ) );
		return $response;
	}

	public static function create_task( $request ) {
		$board_id = absint( $request['board_id'] );
		$title    = sanitize_text_field( $request->get_param( 'title' ) );
		if ( '' === $title ) {
			return KanbanWP_Rest::error( 'kanbanwp_bad_request', __( 'Task title is required.', 'kanbanwp' ), 400 );
		}

		$stage_id = absint( $request->get_param( 'stage_id' ) );
		if ( ! $stage_id ) {
			$stage_id = self::first_stage_id( $board_id );
		}
		if ( ! $stage_id ) {
			return KanbanWP_Rest::error( 'kanbanwp_bad_request', __( 'Board has no stages yet.', 'kanbanwp' ), 400 );
		}
		$stage = KanbanWP_Rest::stage_in_board( $stage_id, $board_id );
		if ( is_wp_error( $stage ) ) {
			return $stage;
		}

		$data = self::task_data_from_request( $request, $board_id, true );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$data['title']    = $title;
		$data['stage_id'] = $stage_id;

		// Append to end of the stage.
		if ( ! isset( $data['position'] ) ) {
			$data['position'] = KanbanWP_Task::next_position( $stage_id );
		}

		$result = KanbanWP_Task::create( $data );
		if ( is_wp_error( $result ) ) {
			return KanbanWP_Rest::error( 'kanbanwp_create_failed', $result->get_error_message(), 500 );
		}
		$task_id = (int) $result;
		$task    = KanbanWP_Task::get( $task_id );
		if ( ! $task ) {
			return KanbanWP_Rest::error( 'kanbanwp_create_failed', __( 'Could not create task.', 'kanbanwp' ), 500 );
		}
		// Write the post meta side of a link given at creation, as edits do.
		if ( ! empty( $data['post_id'] ) && class_exists( 'KanbanWP_Post_Link' ) ) {
			KanbanWP_Post_Link::set_link( $task_id, (int) $data['post_id'] );
			$task = KanbanWP_Task::get( $task_id );
		}

		KanbanWP_Rest::log_activity(
			$board_id,
			'task.created',
			$task_id,
			array(
				'title' => $title,
				'stage' => $stage->name,
			)
		);
		do_action( 'kanbanwp_task_created', $task_id, $task );

		// Fire assigned action for initial assignees.
		$assignees = KanbanWP_Rest::id_list_str( isset( $task->assignees ) ? $task->assignees : array() );
		foreach ( $assignees as $auid ) {
			do_action( 'kanbanwp_task_assigned', $task_id, (int) $auid, KanbanWP_Rest::me() );
		}

		// Stage automation applies to quick-added tasks too.
		if ( class_exists( 'KanbanWP_REST_Stages' ) ) {
			KanbanWP_REST_Stages::apply_on_enter_automation( $task_id, $stage );
			$task = KanbanWP_Task::get( $task_id );
		}

		$response = new WP_REST_Response( KanbanWP_Rest::prepare_task( $task ), 201 );
		$response->header( 'Location', rest_url( KanbanWP_Rest::NS . '/tasks/' . $task_id ) );
		return $response;
	}

	public static function get_task( $request ) {
		$task = KanbanWP_Task::get( absint( $request['id'] ) );
		if ( ! $task ) {
			return KanbanWP_Rest::error( 'kanbanwp_not_found', __( 'Task not found.', 'kanbanwp' ), 404 );
		}
		$include_subs = (bool) $request->get_param( 'include_subtasks' );
		return new WP_REST_Response( KanbanWP_Rest::prepare_task( $task, array( 'include_subtasks' => $include_subs ) ), 200 );
	}

	public static function update_task( $request ) {
		$task_id = absint( $request['id'] );
		$task    = KanbanWP_Task::get( $task_id );
		if ( ! $task ) {
			return KanbanWP_Rest::error( 'kanbanwp_not_found', __( 'Task not found.', 'kanbanwp' ), 404 );
		}
		$board_id = (int) $task->board_id;

		$data = self::task_data_from_request( $request, $board_id, false );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		unset( $data['board_id'] );

		// Stage changes must go through the move endpoint (automation + ordering).
		$stage_moved = false;
		if ( isset( $data['stage_id'] ) && (int) $data['stage_id'] !== (int) $task->stage_id ) {
			$stage_moved = true;
			unset( $data['stage_id'] );
		}
		if ( isset( $data['position'] ) ) {
			unset( $data['position'] );
		}

		if ( empty( $data ) && ! $stage_moved ) {
			return KanbanWP_Rest::error( 'kanbanwp_bad_request', __( 'Nothing to update.', 'kanbanwp' ), 400 );
		}

		// Track assignee additions for the assigned action.
		$old_assignees = KanbanWP_Rest::id_list_str( isset( $task->assignees ) ? $task->assignees : array() );
		$new_assignees = null;
		if ( isset( $data['assignees'] ) ) {
			$new_assignees = KanbanWP_Rest::id_list_str( json_decode( $data['assignees'], true ) );
		}

		$changes = array();
		if ( ! empty( $data ) ) {
			KanbanWP_Task::update( $task_id, $data );
			$changes = array_keys( $data );
		}

		// A task made internal takes its existing subtasks with it, so clients
		// and viewers cannot still read them.
		if ( ! empty( $data['internal'] ) ) {
			self::mark_subtasks_internal( $task_id );
		}

		// Keep the post meta side of the link (the post editor sidebar reads it) in sync.
		if ( isset( $data['post_id'] ) && class_exists( 'KanbanWP_Post_Link' ) ) {
			KanbanWP_Post_Link::set_link( $task_id, (int) $data['post_id'] );
		}

		if ( $new_assignees !== null ) {
			foreach ( $new_assignees as $auid ) {
				if ( ! KanbanWP_Rest::id_in( $auid, $old_assignees ) ) {
					do_action( 'kanbanwp_task_assigned', $task_id, (int) $auid, KanbanWP_Rest::me() );
				}
			}
		}

		$updated = KanbanWP_Task::get( $task_id );
		KanbanWP_Rest::log_activity( $board_id, 'task.updated', $task_id, array( 'fields' => $changes ) );
		do_action( 'kanbanwp_task_updated', $task_id, $updated, $changes );

		return new WP_REST_Response( KanbanWP_Rest::prepare_task( $updated ), 200 );
	}

	public static function delete_task( $request ) {
		$task_id = absint( $request['id'] );
		$task    = KanbanWP_Task::get( $task_id );
		if ( ! $task ) {
			return KanbanWP_Rest::error( 'kanbanwp_not_found', __( 'Task not found.', 'kanbanwp' ), 404 );
		}
		$board_id = (int) $task->board_id;
		KanbanWP_Task::delete( $task_id );
		KanbanWP_Rest::log_activity(
			$board_id,
			'task.deleted',
			$task_id,
			array(
				'title'    => $task->title,
				'internal' => ! empty( $task->internal ),
			)
		);
		do_action( 'kanbanwp_task_deleted', $task_id, $board_id );
		return new WP_REST_Response(
			array(
				'deleted' => true,
				'id'      => $task_id,
			),
			200
		);
	}

	public static function move_task( $request ) {
		$task_id  = absint( $request['id'] );
		$position = $request->get_param( 'position' );
		$position = null === $position ? null : absint( $position );

		$updated = self::perform_move( $task_id, absint( $request->get_param( 'stage_id' ) ), $position );
		if ( is_wp_error( $updated ) ) {
			return $updated;
		}
		return new WP_REST_Response( KanbanWP_Rest::prepare_task( $updated ), 200 );
	}

	/**
	 * Move a task to a stage and position, with everything a board move does:
	 * renumbering, the activity entry, the kanbanwp_task_moved action and
	 * stage automation. Permission checks are the caller's job.
	 *
	 * @param int      $task_id      Task ID.
	 * @param int      $new_stage_id Target stage ID (must be on the task's board).
	 * @param int|null $position     Index within the target stage; null appends.
	 * @return object|WP_Error Updated task.
	 */
	public static function perform_move( $task_id, $new_stage_id, $position = null ) {
		$task_id = absint( $task_id );
		$task    = KanbanWP_Task::get( $task_id );
		if ( ! $task ) {
			return KanbanWP_Rest::error( 'kanbanwp_not_found', __( 'Task not found.', 'kanbanwp' ), 404 );
		}
		$board_id     = (int) $task->board_id;
		$old_stage_id = (int) $task->stage_id;

		$new_stage_id = absint( $new_stage_id );
		$stage        = KanbanWP_Rest::stage_in_board( $new_stage_id, $board_id );
		if ( is_wp_error( $stage ) ) {
			return $stage;
		}

		$moved = KanbanWP_Task::move( $task_id, $new_stage_id, null === $position ? 999999 : absint( $position ) );
		if ( is_wp_error( $moved ) ) {
			return $moved;
		}
		if ( $new_stage_id !== $old_stage_id ) {
			self::renumber_stage( $board_id, $old_stage_id );
		}
		self::renumber_stage( $board_id, $new_stage_id, $task_id, $position );

		$updated = KanbanWP_Task::get( $task_id );

		if ( $new_stage_id !== $old_stage_id ) {
			KanbanWP_Rest::log_activity(
				$board_id,
				'task.moved',
				$task_id,
				array(
					'from' => $old_stage_id,
					'to'   => $new_stage_id,
				)
			);
			do_action( 'kanbanwp_task_moved', $task_id, $updated, $old_stage_id, $new_stage_id );

			// Stage automation on enter.
			if ( class_exists( 'KanbanWP_REST_Stages' ) ) {
				KanbanWP_REST_Stages::apply_on_enter_automation( $task_id, $stage );
				$updated = KanbanWP_Task::get( $task_id );
			}
		}

		return $updated;
	}

	/**
	 * Renumber task positions 0..n within a stage (archived tasks sink to the end).
	 *
	 * When $moved_id is given, that task is placed at index $index among the
	 * stage's active tasks (null = last), and the others keep their order.
	 *
	 * @param int      $board_id Board ID.
	 * @param int      $stage_id Stage ID.
	 * @param int      $moved_id Task just moved into/within the stage, or 0.
	 * @param int|null $index    Requested index for the moved task.
	 */
	public static function renumber_stage( $board_id, $stage_id, $moved_id = 0, $index = null ) {
		$in_stage = array();
		$moved    = null;
		// Positions 0..n: active tasks first, archived last.
		foreach ( (array) KanbanWP_Task::for_board(
			$board_id,
			array(
				'stage_id' => (int) $stage_id,
				'archived' => 'all',
			)
		) as $t ) {
			if ( (int) $t->stage_id !== (int) $stage_id ) {
				continue;
			}
			if ( $moved_id && (int) $t->id === (int) $moved_id ) {
				$moved = $t;
				continue;
			}
			$in_stage[] = $t;
		}
		usort(
			$in_stage,
			function ( $a, $b ) {
				$aa = ! empty( $a->archived ) ? 1 : 0;
				$bb = ! empty( $b->archived ) ? 1 : 0;
				if ( $aa !== $bb ) {
					return $aa - $bb;
				}
				$r = (int) $a->position - (int) $b->position;
				return 0 !== $r ? $r : (int) $a->id - (int) $b->id;
			}
		);
		if ( $moved ) {
			$active = 0;
			foreach ( $in_stage as $t ) {
				if ( empty( $t->archived ) ) {
					++$active;
				}
			}
			$at = ( null === $index ) ? $active : min( absint( $index ), $active );
			array_splice( $in_stage, $at, 0, array( $moved ) );
		}
		foreach ( $in_stage as $i => $t ) {
			if ( (int) $t->position !== $i ) {
				KanbanWP_Task::update( (int) $t->id, array( 'position' => $i ) );
			}
		}
	}

	public static function toggle_watch( $request ) {
		$task_id = absint( $request['id'] );
		$task    = KanbanWP_Task::get( $task_id );
		if ( ! $task ) {
			return KanbanWP_Rest::error( 'kanbanwp_not_found', __( 'Task not found.', 'kanbanwp' ), 404 );
		}
		$me       = KanbanWP_Rest::me();
		$me_str   = (string) $me;
		$watchers = KanbanWP_Rest::id_list_str( isset( $task->watchers ) ? $task->watchers : array() );
		if ( KanbanWP_Rest::id_in( $me, $watchers ) ) {
			$watchers = array_values(
				array_filter(
					$watchers,
					function ( $w ) use ( $me_str ) {
						return (string) $w !== $me_str;
					}
				)
			);
			$watching = false;
		} else {
			$watchers[] = $me_str;
			$watching   = true;
		}
		KanbanWP_Task::update( $task_id, array( 'watchers' => wp_json_encode( $watchers ) ) );
		KanbanWP_Rest::log_activity( (int) $task->board_id, $watching ? 'task.watched' : 'task.unwatched', $task_id );
		return new WP_REST_Response(
			array(
				'watching' => $watching,
				'watchers' => $watchers,
			),
			200
		);
	}

	public static function bulk_tasks( $request ) {
		$board_id = absint( $request['board_id'] );
		$action   = sanitize_key( $request->get_param( 'action' ) );
		$task_ids = KanbanWP_Rest::id_list( $request->get_param( 'task_ids' ) );
		if ( empty( $task_ids ) ) {
			return KanbanWP_Rest::error( 'kanbanwp_bad_request', __( 'No tasks selected.', 'kanbanwp' ), 400 );
		}
		if ( count( $task_ids ) > self::BULK_MAX ) {
			/* translators: %d: maximum number of tasks. */
			return KanbanWP_Rest::error( 'kanbanwp_bad_request', sprintf( __( 'Select at most %d tasks at a time.', 'kanbanwp' ), self::BULK_MAX ), 400 );
		}
		$allowed = array( 'archive', 'unarchive', 'delete', 'move', 'set_priority', 'add_label', 'assign' );
		if ( ! in_array( $action, $allowed, true ) ) {
			return KanbanWP_Rest::error( 'kanbanwp_bad_request', __( 'Unknown bulk action.', 'kanbanwp' ), 400 );
		}

		$can_view_internal = current_user_can( 'kanbanwp_view_internal', $board_id );
		$label_ok          = false;
		if ( 'add_label' === $action ) {
			$lid      = absint( $request->get_param( 'label_id' ) );
			$label_ok = $lid && self::board_labels( array( $lid ), $board_id );
		}
		$results           = array();
		$renumber          = array();
		foreach ( $task_ids as $task_id ) {
			$task = KanbanWP_Rest::task_in_board( $task_id, $board_id );
			if ( is_wp_error( $task ) ) {
				$results[ $task_id ] = 'skipped';
				continue;
			}
			if ( ! empty( $task->internal ) && ! $can_view_internal ) {
				$results[ $task_id ] = 'skipped';
				continue;
			}
			switch ( $action ) {
				case 'archive':
					KanbanWP_Task::update( $task_id, array( 'archived' => 1 ) );
					KanbanWP_Rest::log_activity( $board_id, 'task.archived', $task_id );
					break;
				case 'unarchive':
					KanbanWP_Task::update( $task_id, array( 'archived' => 0 ) );
					KanbanWP_Rest::log_activity( $board_id, 'task.unarchived', $task_id );
					break;
				case 'delete':
					KanbanWP_Task::delete( $task_id );
					KanbanWP_Rest::log_activity(
						$board_id,
						'task.deleted',
						$task_id,
						array(
							'title'    => $task->title,
							'internal' => ! empty( $task->internal ),
						)
					);
					do_action( 'kanbanwp_task_deleted', $task_id, $board_id );
					break;
				case 'move':
					$new_stage = absint( $request->get_param( 'stage_id' ) );
					$stage     = $new_stage ? KanbanWP_Rest::stage_in_board( $new_stage, $board_id ) : null;
					if ( ! $stage || is_wp_error( $stage ) ) {
						$results[ $task_id ] = 'skipped';
						continue 2;
					}
					$old_stage = (int) $task->stage_id;
					// Already there: nothing moves, so no activity or notification.
					if ( $old_stage === $new_stage ) {
						$results[ $task_id ] = 'skipped';
						continue 2;
					}
					KanbanWP_Task::move( $task_id, $new_stage, 999999 );
					$renumber[ $old_stage ] = true;
					$renumber[ $new_stage ] = true;
					KanbanWP_Rest::log_activity(
						$board_id,
						'task.moved',
						$task_id,
						array(
							'from' => $old_stage,
							'to'   => $new_stage,
						)
					);
					$updated = KanbanWP_Task::get( $task_id );
					do_action( 'kanbanwp_task_moved', $task_id, $updated, $old_stage, $new_stage );
					break;
				case 'set_priority':
					$prio = sanitize_key( $request->get_param( 'priority' ) );
					if ( ! in_array( $prio, array( 'low', 'normal', 'high', 'urgent' ), true ) ) {
						$results[ $task_id ] = 'skipped';
						continue 2;
					}
					KanbanWP_Task::update( $task_id, array( 'priority' => $prio ) );
					break;
				case 'add_label':
					if ( ! $label_ok ) {
						$results[ $task_id ] = 'skipped';
						continue 2;
					}
					$labels = KanbanWP_Rest::id_list_str( isset( $task->labels ) ? $task->labels : array() );
					if ( ! KanbanWP_Rest::id_in( $lid, $labels ) ) {
						$labels[] = (string) $lid;
						KanbanWP_Task::update( $task_id, array( 'labels' => wp_json_encode( array_values( $labels ) ) ) );
					}
					break;
				case 'assign':
					$auid = absint( $request->get_param( 'user_id' ) );
					if ( ! $auid || ! KanbanWP_Rest::board_users( array( $auid ), $board_id ) ) {
						$results[ $task_id ] = 'skipped';
						continue 2;
					}
					$assignees = KanbanWP_Rest::id_list_str( isset( $task->assignees ) ? $task->assignees : array() );
					if ( ! KanbanWP_Rest::id_in( $auid, $assignees ) ) {
						$assignees[] = (string) $auid;
						KanbanWP_Task::update( $task_id, array( 'assignees' => wp_json_encode( array_values( $assignees ) ) ) );
						do_action( 'kanbanwp_task_assigned', $task_id, $auid, KanbanWP_Rest::me() );
					}
					break;
			}
			$results[ $task_id ] = 'ok';
		}
		// Moved tasks were appended with a placeholder position; close the gaps.
		foreach ( array_keys( $renumber ) as $sid ) {
			self::renumber_stage( $board_id, (int) $sid );
		}
		return new WP_REST_Response(
			array(
				'action'  => $action,
				'results' => $results,
			),
			200
		);
	}
}

add_action( 'rest_api_init', array( 'KanbanWP_REST_Tasks', 'register_routes' ) );
