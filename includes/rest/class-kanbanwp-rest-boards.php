<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * KanbanWP REST API — shared helpers + Boards controller.
 *
 * @package KanbanWP
 */

/**
 * Shared helpers for all KanbanWP REST controllers.
 */
if ( ! class_exists( 'KanbanWP_Rest' ) ) {
	class KanbanWP_Rest {

		const NS = 'kanbanwp/v1';

		public static function me() {
			return get_current_user_id();
		}

		/** Decode a JSON string to array, pass arrays through. */
		public static function json_arr( $v ) {
			if ( is_array( $v ) ) {
				return $v;
			}
			if ( is_string( $v ) && '' !== trim( $v ) ) {
				$d = json_decode( $v, true );
				if ( is_array( $d ) ) {
					return $d;
				}
			}
			return array();
		}

		/** Normalize to a list of positive ints. */
		public static function id_list( $v ) {
			$out = array();
			foreach ( self::json_arr( $v ) as $i ) {
				$i = absint( $i );
				if ( $i > 0 ) {
					$out[] = $i;
				}
			}
			return array_values( array_unique( $out ) );
		}

		/**
		 * Normalize to a list of numeric STRING ids.
		 *
		 * Task JSON columns (assignees, labels, watchers, dependencies,
		 * comment mentions) are stored as arrays of string IDs — always use
		 * this when reading or writing those columns.
		 */
		public static function id_list_str( $v ) {
			$out = array();
			foreach ( self::id_list( $v ) as $i ) {
				$out[] = (string) $i;
			}
			return array_values( array_unique( $out ) );
		}

		/**
		 * Strict-safe membership test for id lists that may hold strings or ints.
		 */
		public static function id_in( $needle, $haystack ) {
			$needle = (string) absint( $needle );
			if ( '0' === $needle ) {
				return false;
			}
			foreach ( (array) $haystack as $h ) {
				if ( (string) $h === $needle ) {
					return true;
				}
			}
			return false;
		}

		public static function error( $code, $message, $status = 400 ) {
			return new WP_Error( $code, $message, array( 'status' => $status ) );
		}

		/**
		 * Keep only the user IDs that can view the board (assignee candidates).
		 *
		 * @param array $ids      User IDs.
		 * @param int   $board_id Board ID.
		 * @return int[]
		 */
		public static function board_users( $ids, $board_id ) {
			$out = array();
			foreach ( self::id_list( $ids ) as $uid ) {
				if ( get_userdata( $uid ) && KanbanWP_Capabilities::user_can_board( $uid, $board_id, 'view' ) ) {
					$out[] = $uid;
				}
			}
			return $out;
		}

		/**
		 * For users who can't see internal items: drop internal task IDs from
		 * dependencies and internal comment IDs from custom_fields._reactions.
		 *
		 * @param array $task     Task data with 'dependencies' and/or 'custom_fields'.
		 * @param int   $board_id Board ID.
		 * @return array
		 */
		public static function hide_internal_refs( $task, $board_id ) {
			if ( ! empty( $task['dependencies'] ) && is_array( $task['dependencies'] ) ) {
				$hidden               = self::internal_ids( 'tasks', $board_id );
				$task['dependencies'] = array_values(
					array_filter(
						$task['dependencies'],
						function ( $dep ) use ( $hidden ) {
							return ! isset( $hidden[ (int) $dep ] );
						}
					)
				);
			}
			if ( ! empty( $task['custom_fields']['_reactions'] ) && is_array( $task['custom_fields']['_reactions'] ) ) {
				$task['custom_fields']['_reactions'] = array_diff_key( $task['custom_fields']['_reactions'], self::internal_ids( 'comments', $board_id ) );
			}
			return $task;
		}

		/**
		 * IDs of a board's internal tasks or internal comments, as keys
		 * (cached per request).
		 *
		 * @param string $type     'tasks' or 'comments'.
		 * @param int    $board_id Board ID.
		 * @return array<int, true>
		 */
		protected static function internal_ids( $type, $board_id ) {
			static $cache = array();
			$key          = $type . ':' . (int) $board_id;
			if ( ! isset( $cache[ $key ] ) ) {
				$ids           = 'comments' === $type ? KanbanWP_Comment::internal_ids_for_board( $board_id ) : KanbanWP_Task::internal_ids( $board_id );
				$cache[ $key ] = array_fill_keys( $ids, true );
			}
			return $cache[ $key ];
		}

		/** Basic user card for assignees/members/comments. */
		public static function user_info( $user_id ) {
			$user_id = absint( $user_id );
			if ( ! $user_id ) {
				return array(
					'id'     => 0,
					'name'   => __( 'System', 'kanbanwp' ),
					'avatar' => '',
				);
			}
			$u = get_userdata( $user_id );
			if ( ! $u ) {
				return array(
					'id'     => $user_id,
					'name'   => __( 'Unknown user', 'kanbanwp' ),
					'avatar' => '',
				);
			}
			return array(
				'id'     => $user_id,
				'name'   => $u->display_name,
				'avatar' => get_avatar_url( $user_id, array( 'size' => 64 ) ),
			);
		}

		public static function date_or_null( $v ) {
			if ( empty( $v ) ) {
				return null;
			}
			$v  = sanitize_text_field( $v );
			$ts = strtotime( $v );
			if ( ! $ts ) {
				return null;
			}
			return gmdate( 'Y-m-d', $ts );
		}

		public static function datetime_or_now( $v ) {
			$ts = $v ? strtotime( $v ) : time();
			if ( ! $ts ) {
				$ts = time();
			}
			return gmdate( 'Y-m-d H:i:s', $ts );
		}

		public static function prepare_stage( $stage, $board_id = 0 ) {
			$stage      = (array) $stage;
			$task_count = 0;
			if ( class_exists( 'KanbanWP_Stage' ) && ! empty( $stage['id'] ) ) {
				$stage_board = (int) ( $board_id ? $board_id : ( isset( $stage['board_id'] ) ? $stage['board_id'] : 0 ) );
				$task_count  = (int) KanbanWP_Stage::count_tasks( $stage['id'], self::can_view_internal_cached( $stage_board ) );
			}
			return array(
				'id'         => (int) $stage['id'],
				'board_id'   => (int) ( $board_id ? $board_id : ( isset( $stage['board_id'] ) ? $stage['board_id'] : 0 ) ),
				'name'       => isset( $stage['name'] ) ? $stage['name'] : '',
				'position'   => isset( $stage['position'] ) ? (int) $stage['position'] : 0,
				'color'      => isset( $stage['color'] ) ? $stage['color'] : '',
				'wip_limit'  => isset( $stage['wip_limit'] ) ? (int) $stage['wip_limit'] : 0,
				'automation' => self::json_arr( isset( $stage['automation'] ) ? $stage['automation'] : array() ),
				'task_count' => $task_count,
			);
		}

		public static function prepare_label( $label ) {
			$label = (array) $label;
			return array(
				'id'       => (int) $label['id'],
				'board_id' => (int) $label['board_id'],
				'name'     => isset( $label['name'] ) ? $label['name'] : '',
				'color'    => isset( $label['color'] ) ? $label['color'] : '#64748b',
			);
		}

		public static function prepare_member( $member ) {
			$member       = (array) $member;
			$info         = self::user_info( isset( $member['user_id'] ) ? $member['user_id'] : 0 );
			$info['role'] = isset( $member['role'] ) ? $member['role'] : 'viewer';
			return $info;
		}

		public static function prepare_view( $view ) {
			$view = (array) $view;
			return array(
				'id'       => (int) $view['id'],
				'board_id' => (int) $view['board_id'],
				'user_id'  => (int) $view['user_id'],
				'name'     => isset( $view['name'] ) ? $view['name'] : '',
				'shared'   => ! empty( $view['shared'] ),
				'filters'  => self::json_arr( isset( $view['filters'] ) ? $view['filters'] : array() ),
			);
		}

		public static function prepare_comment( $comment ) {
			$comment   = (array) $comment;
			$author_id = isset( $comment['user_id'] ) ? absint( $comment['user_id'] ) : ( isset( $comment['author_id'] ) ? absint( $comment['author_id'] ) : 0 );
			return array(
				'id'         => (int) $comment['id'],
				'task_id'    => (int) $comment['task_id'],
				'author'     => self::user_info( $author_id ),
				'content'    => isset( $comment['content'] ) ? $comment['content'] : '',
				'internal'   => ! empty( $comment['internal'] ),
				'mentions'   => self::id_list_str( isset( $comment['mentions'] ) ? $comment['mentions'] : array() ),
				'created_at' => isset( $comment['created_at'] ) ? $comment['created_at'] : '',
				'updated_at' => isset( $comment['updated_at'] ) ? $comment['updated_at'] : '',
			);
		}

		public static function prepare_activity( $a ) {
			$a = (array) $a;
			return array(
				'id'         => isset( $a['id'] ) ? (int) $a['id'] : 0,
				'board_id'   => isset( $a['board_id'] ) ? (int) $a['board_id'] : 0,
				'task_id'    => isset( $a['task_id'] ) ? (int) $a['task_id'] : 0,
				'user'       => self::user_info( isset( $a['user_id'] ) ? $a['user_id'] : 0 ),
				'agent'      => isset( $a['agent'] ) ? $a['agent'] : 'user',
				'action'     => isset( $a['action'] ) ? $a['action'] : '',
				'details'    => self::json_arr( isset( $a['details'] ) ? $a['details'] : array() ),
				// Whether people who can't see internal items are refused this entry.
				'internal'   => ! empty( $a['internal'] ),
				'created_at' => isset( $a['created_at'] ) ? $a['created_at'] : '',
			);
		}

		/**
		 * Whether the current user may see internal items on a board (cached per request).
		 */
		public static function can_view_internal_cached( $board_id ) {
			static $cache = array();
			$key          = self::me() . ':' . (int) $board_id;
			if ( ! isset( $cache[ $key ] ) ) {
				$cache[ $key ] = current_user_can( 'kanbanwp_view_internal', (int) $board_id );
			}
			return $cache[ $key ];
		}

		/**
		 * Normalize a task model row into the public API shape.
		 */
		public static function prepare_task( $task, $args = array() ) {
			$task      = (array) $task;
			$assignees = self::id_list_str( isset( $task['assignees'] ) ? $task['assignees'] : array() );
			$watchers  = self::id_list_str( isset( $task['watchers'] ) ? $task['watchers'] : array() );
			$labels    = self::id_list_str( isset( $task['labels'] ) ? $task['labels'] : ( isset( $task['label_ids'] ) ? $task['label_ids'] : array() ) );

			$checklist = self::json_arr( isset( $task['checklist'] ) ? $task['checklist'] : array() );
			$checklist = array_values(
				array_map(
					function ( $c ) {
						if ( ! is_array( $c ) ) {
							$c = array(
								'text' => (string) $c,
								'done' => false,
							);
						}
						return array(
							'id'   => isset( $c['id'] ) ? $c['id'] : uniqid( 'cl' ),
							'text' => isset( $c['text'] ) ? (string) $c['text'] : '',
							'done' => ! empty( $c['done'] ),
						);
					},
					$checklist
				)
			);

			$cover_id  = isset( $task['cover_image_id'] ) ? absint( $task['cover_image_id'] ) : 0;
			$linked_id = isset( $task['post_id'] ) ? absint( $task['post_id'] ) : 0;

			$out = array(
				'id'                => (int) $task['id'],
				'board_id'          => (int) $task['board_id'],
				'stage_id'          => (int) $task['stage_id'],
				'parent_id'         => isset( $task['parent_id'] ) ? (int) $task['parent_id'] : 0,
				'title'             => isset( $task['title'] ) ? $task['title'] : '',
				'description'       => isset( $task['description'] ) ? $task['description'] : '',
				'priority'          => isset( $task['priority'] ) && $task['priority'] ? $task['priority'] : 'normal',
				'position'          => isset( $task['position'] ) ? (int) $task['position'] : 0,
				'archived'          => ! empty( $task['archived'] ),
				'internal_only'     => ! empty( $task['internal'] ),
				'start_date'        => isset( $task['start_date'] ) && $task['start_date'] ? substr( $task['start_date'], 0, 10 ) : null,
				'due_date'          => isset( $task['due_date'] ) && $task['due_date'] ? substr( $task['due_date'], 0, 10 ) : null,
				'assignees'         => $assignees,
				'assignee_users'    => array_map(
					function ( $uid ) {
						return KanbanWP_Rest::user_info( (int) $uid ); },
					$assignees
				),
				'labels'            => $labels,
				'watchers'          => $watchers,
				'checklist'         => $checklist,
				'checklist_done'    => count(
					array_filter(
						$checklist,
						function ( $c ) {
							return ! empty( $c['done'] ); }
					)
				),
				'custom_fields'     => self::json_arr( isset( $task['custom_fields'] ) ? $task['custom_fields'] : array() ),
				'recurring'         => self::json_arr( isset( $task['recurring'] ) ? $task['recurring'] : array() ),
				'attachments'       => array_values( self::json_arr( isset( $task['attachments'] ) ? $task['attachments'] : array() ) ),
				'dependencies'      => self::id_list_str( isset( $task['dependencies'] ) ? $task['dependencies'] : array() ),
				'swimlane'          => isset( $task['swimlane'] ) ? (string) $task['swimlane'] : '',
				'cover_image_id'    => $cover_id,
				'cover_image_url'   => $cover_id ? wp_get_attachment_image_url( $cover_id, 'medium' ) : null,
				'linked_post_id'    => $linked_id,
				// Only reveal the linked post's title to users who may read that post.
				'linked_post_title' => ( $linked_id && current_user_can( 'read_post', $linked_id ) ) ? get_the_title( $linked_id ) : '',
				'created_at'        => isset( $task['created_at'] ) ? $task['created_at'] : '',
				'updated_at'        => isset( $task['updated_at'] ) ? $task['updated_at'] : '',
			);

			// Internal comments and subtasks are hidden from users who cannot see internal items.
			$can_internal = self::can_view_internal_cached( $out['board_id'] );

			// So are the IDs of internal tasks and comments in dependencies and reactions.
			if ( ! $can_internal ) {
				$out = self::hide_internal_refs( $out, $out['board_id'] );
			}

			if ( class_exists( 'KanbanWP_Comment' ) && empty( $args['skip_counts'] ) ) {
				$comments              = KanbanWP_Comment::for_task( $out['id'], $can_internal );
				$out['comments_count'] = is_array( $comments ) ? count( $comments ) : 0;
			} else {
				$out['comments_count'] = 0;
			}

			if ( ! empty( $args['include_subtasks'] ) && class_exists( 'KanbanWP_Task' ) ) {
				$subs            = KanbanWP_Task::subtasks( $out['id'] );
				$out['subtasks'] = array();
				if ( is_array( $subs ) ) {
					foreach ( $subs as $s ) {
						if ( ! $can_internal && ! empty( $s->internal ) ) {
							continue;
						}
						$out['subtasks'][] = self::prepare_task( $s, array( 'skip_counts' => true ) );
					}
				}
			} else {
				$out['subtasks_count'] = 0;
				if ( class_exists( 'KanbanWP_Task' ) ) {
					$subs  = KanbanWP_Task::subtasks( $out['id'] );
					$count = 0;
					foreach ( (array) $subs as $s ) {
						if ( $can_internal || empty( $s->internal ) ) {
							++$count;
						}
					}
					$out['subtasks_count'] = $count;
				}
			}

			return $out;
		}

		/**
		 * Full board payload: board + stages (counts, wip) + labels + members + settings.
		 */
		public static function prepare_board( $board, $full = true ) {
			$board    = (array) $board;
			$board_id = (int) $board['id'];
			$out      = array(
				'id'          => $board_id,
				'name'        => isset( $board['name'] ) ? $board['name'] : '',
				'slug'        => isset( $board['slug'] ) ? $board['slug'] : '',
				'description' => isset( $board['description'] ) ? $board['description'] : '',
				'folder'      => isset( $board['folder'] ) ? $board['folder'] : '',
				'template'    => isset( $board['template'] ) ? $board['template'] : '',
				'archived'    => ! empty( $board['archived'] ),
				'favorite'    => ! empty( $board['favorite'] ),
				'settings'    => self::json_arr( isset( $board['settings'] ) ? $board['settings'] : array() ),
				'created_at'  => isset( $board['created_at'] ) ? $board['created_at'] : '',
				'updated_at'  => isset( $board['updated_at'] ) ? $board['updated_at'] : '',
			);

			$me                 = self::me();
			$out['my_role']     = KanbanWP_Capabilities::board_role( $me, $board_id ); // Effective role, as used by can_manage.
			$out['can_view']    = true;
			$out['can_comment'] = current_user_can( 'kanbanwp_comment_board', $board_id );
			$out['can_edit']    = current_user_can( 'kanbanwp_edit_board', $board_id );
			$out['can_manage']  = current_user_can( 'kanbanwp_manage_board', $board_id );
			// The public share token is a credential: only board managers get it.
			if ( ! $out['can_manage'] && is_array( $out['settings'] ) ) {
				unset( $out['settings']['public_token'] );
			}
			$out['can_view_internal'] = class_exists( 'KanbanWP_Capabilities' ) ? current_user_can( 'kanbanwp_view_internal', $board_id ) : false;

			if ( ! $full ) {
				$out['task_count'] = class_exists( 'KanbanWP_Board' ) ? (int) KanbanWP_Board::count_tasks( $board_id, $out['can_view_internal'] ) : 0;
				return $out;
			}

			$out['stages'] = array();
			if ( class_exists( 'KanbanWP_Stage' ) ) {
				foreach ( (array) KanbanWP_Stage::for_board( $board_id ) as $s ) {
					$out['stages'][] = self::prepare_stage( $s, $board_id );
				}
			}
			$out['labels'] = array();
			if ( class_exists( 'KanbanWP_Label' ) ) {
				foreach ( (array) KanbanWP_Label::for_board( $board_id ) as $l ) {
					$out['labels'][] = self::prepare_label( $l );
				}
			}
			$out['members'] = array();
			if ( class_exists( 'KanbanWP_Member' ) ) {
				foreach ( (array) KanbanWP_Member::for_board( $board_id ) as $m ) {
					$out['members'][] = self::prepare_member( $m );
				}
			}
			$out['task_count'] = class_exists( 'KanbanWP_Board' ) ? (int) KanbanWP_Board::count_tasks( $board_id, $out['can_view_internal'] ) : 0;

			return $out;
		}

		/**
		 * Fetch a task row and confirm it belongs to the board.
		 * Returns array task or WP_Error.
		 */
		public static function task_in_board( $task_id, $board_id ) {
			$task = KanbanWP_Task::get( absint( $task_id ) );
			if ( ! $task ) {
				return self::error( 'kanbanwp_not_found', __( 'Task not found.', 'kanbanwp' ), 404 );
			}
			if ( (int) $task->board_id !== (int) $board_id ) {
				return self::error( 'kanbanwp_wrong_board', __( 'Task does not belong to this board.', 'kanbanwp' ), 404 );
			}
			return $task;
		}

		public static function stage_in_board( $stage_id, $board_id ) {
			$stage = KanbanWP_Stage::get( absint( $stage_id ) );
			if ( ! $stage ) {
				return self::error( 'kanbanwp_not_found', __( 'Stage not found.', 'kanbanwp' ), 404 );
			}
			if ( (int) $stage->board_id !== (int) $board_id ) {
				return self::error( 'kanbanwp_wrong_board', __( 'Stage does not belong to this board.', 'kanbanwp' ), 404 );
			}
			return $stage;
		}

		public static function log_activity( $board_id, $action, $task_id = 0, $details = array() ) {
			if ( ! class_exists( 'KanbanWP_Activity' ) ) {
				return;
			}
			KanbanWP_Activity::log(
				array(
					'board_id' => absint( $board_id ),
					'task_id'  => absint( $task_id ),
					'user_id'  => self::me(),
					'action'   => $action,
					'details'  => $details,
				)
			);
		}
	}
}

/**
 * Boards controller.
 */
class KanbanWP_REST_Boards {

	public static function register_routes() {
		$ns = KanbanWP_Rest::NS;

		register_rest_route(
			$ns,
			'/boards',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( 'KanbanWP_REST_Boards', 'list_boards' ),
					'permission_callback' => array( 'KanbanWP_REST_Boards', 'can_list' ),
					'args'                => array(
						'include_archived' => array( 'type' => 'boolean' ),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( 'KanbanWP_REST_Boards', 'create_board' ),
					'permission_callback' => array( 'KanbanWP_REST_Boards', 'can_create' ),
					'args'                => array(
						'name'        => array(
							'required' => true,
							'type'     => 'string',
						),
						'description' => array( 'type' => 'string' ),
						'folder'      => array( 'type' => 'string' ),
						'template'    => array( 'type' => 'string' ),
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/boards/templates',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( 'KanbanWP_REST_Boards', 'list_templates' ),
					'permission_callback' => array( 'KanbanWP_REST_Boards', 'can_list' ),
				),
			)
		);

		register_rest_route(
			$ns,
			'/boards/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( 'KanbanWP_REST_Boards', 'get_board' ),
					'permission_callback' => array( 'KanbanWP_REST_Boards', 'can_view' ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( 'KanbanWP_REST_Boards', 'update_board' ),
					'permission_callback' => array( 'KanbanWP_REST_Boards', 'can_edit' ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( 'KanbanWP_REST_Boards', 'delete_board' ),
					'permission_callback' => array( 'KanbanWP_REST_Boards', 'can_manage' ),
				),
			)
		);

		register_rest_route(
			$ns,
			'/boards/(?P<id>\d+)/duplicate',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( 'KanbanWP_REST_Boards', 'duplicate_board' ),
					'permission_callback' => array( 'KanbanWP_REST_Boards', 'can_duplicate' ),
				),
			)
		);

		register_rest_route(
			$ns,
			'/boards/(?P<id>\d+)/archive',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( 'KanbanWP_REST_Boards', 'archive_board' ),
					'permission_callback' => array( 'KanbanWP_REST_Boards', 'can_manage' ),
					'args'                => array(
						'archived' => array( 'type' => 'boolean' ),
					),
				),
			)
		);
	}

	// Permissions -----------------------------------------------------------

	public static function can_list( $request ) {
		// Any user of this site may ask; list_boards() returns only the
		// boards the user can view.
		if ( current_user_can( 'kanbanwp_access' ) ) {
			return true;
		}
		return KanbanWP_Capabilities::access_error();
	}

	public static function can_create( $request ) {
		$uid = KanbanWP_Rest::me();
		if ( ! $uid ) {
			return KanbanWP_Rest::error( 'kanbanwp_unauthorized', __( 'You must be logged in.', 'kanbanwp' ), 401 );
		}
		if ( KanbanWP_Capabilities::is_plugin_admin( $uid ) || current_user_can( 'kanbanwp_manage' ) || current_user_can( 'edit_posts' ) ) {
			return true;
		}
		return KanbanWP_Rest::error( 'kanbanwp_forbidden', __( 'You do not have permission to create boards.', 'kanbanwp' ), 403 );
	}

	public static function can_view( $request ) {
		$board_id = absint( $request['id'] );
		if ( current_user_can( 'kanbanwp_view_board', $board_id ) ) {
			return true;
		}
		return KanbanWP_Capabilities::board_error( $board_id );
	}

	public static function can_edit( $request ) {
		$board_id = absint( $request['id'] );
		if ( current_user_can( 'kanbanwp_edit_board', $board_id ) ) {
			return true;
		}
		return KanbanWP_Capabilities::board_error( $board_id );
	}

	public static function can_manage( $request ) {
		$board_id = absint( $request['id'] );
		if ( current_user_can( 'kanbanwp_manage_board', $board_id ) ) {
			return true;
		}
		return KanbanWP_Capabilities::board_error( $board_id );
	}

	/**
	 * A copy is a new board: edit on the source plus the board create check.
	 */
	public static function can_duplicate( $request ) {
		// Edit rights on the board being copied, and the right to create boards.
		$board_id = absint( $request['id'] );
		if ( ! current_user_can( 'kanbanwp_edit_board', $board_id ) ) {
			return KanbanWP_Capabilities::board_error( $board_id );
		}
		return self::can_create( $request );
	}

	// Handlers --------------------------------------------------------------

	public static function list_boards( $request ) {
		// Board::all() returns only the first 100 active boards by default, so
		// ask for every board, archived ones too when requested.
		$boards = KanbanWP_Board::all(
			array(
				'archived' => $request->get_param( 'include_archived' ) ? 'all' : 0,
				'limit'    => 0,
			)
		);

		$out = array();
		foreach ( (array) $boards as $b ) {
			$bid = (int) $b->id;
			if ( ! current_user_can( 'kanbanwp_view_board', $bid ) ) {
				continue;
			}
			$out[] = KanbanWP_Rest::prepare_board( $b, false );
		}
		return new WP_REST_Response( $out, 200 );
	}

	public static function list_templates( $request ) {
		$templates = KanbanWP_Board::templates();
		return new WP_REST_Response( is_array( $templates ) ? array_values( $templates ) : array(), 200 );
	}

	public static function create_board( $request ) {
		$name = sanitize_text_field( $request->get_param( 'name' ) );
		if ( '' === $name ) {
			return KanbanWP_Rest::error( 'kanbanwp_bad_request', __( 'Board name is required.', 'kanbanwp' ), 400 );
		}
		$template = sanitize_key( $request->get_param( 'template' ) );
		if ( '' !== $template && ! array_key_exists( $template, KanbanWP_Board::templates() ) ) {
			/* translators: 1: Requested template key. 2: Comma-separated list of available template keys. */
			return KanbanWP_Rest::error( 'kanbanwp_bad_template', sprintf( __( 'Unknown board template "%1$s". Available: %2$s', 'kanbanwp' ), $template, implode( ', ', array_keys( KanbanWP_Board::templates() ) ) ), 400 );
		}
		$uid    = KanbanWP_Rest::me();
		$data   = array(
			'name'        => $name,
			'description' => wp_kses_post( (string) $request->get_param( 'description' ) ),
			'folder'      => sanitize_text_field( $request->get_param( 'folder' ) ),
			'template'    => sanitize_key( $request->get_param( 'template' ) ),
			'created_by'  => $uid,
		);
		$result = KanbanWP_Board::create( $data );
		if ( is_wp_error( $result ) ) {
			return KanbanWP_Rest::error( 'kanbanwp_create_failed', $result->get_error_message(), 500 );
		}
		$board_id = (int) $result;
		$board    = KanbanWP_Board::get( $board_id );
		if ( ! $board ) {
			return KanbanWP_Rest::error( 'kanbanwp_create_failed', __( 'Could not create board.', 'kanbanwp' ), 500 );
		}

		// Creator becomes a board admin member.
		if ( class_exists( 'KanbanWP_Member' ) ) {
			KanbanWP_Member::add( $board_id, $uid, 'admin' );
		}

		KanbanWP_Rest::log_activity( $board_id, 'board.created', 0, array( 'name' => $name ) );

		$response = new WP_REST_Response( KanbanWP_Rest::prepare_board( $board, true ), 201 );
		$response->header( 'Location', rest_url( KanbanWP_Rest::NS . '/boards/' . $board_id ) );
		return $response;
	}

	public static function get_board( $request ) {
		$board = KanbanWP_Board::get( absint( $request['id'] ) );
		if ( ! $board ) {
			return KanbanWP_Rest::error( 'kanbanwp_not_found', __( 'Board not found.', 'kanbanwp' ), 404 );
		}
		return new WP_REST_Response( KanbanWP_Rest::prepare_board( $board, true ), 200 );
	}

	public static function update_board( $request ) {
		$board_id = absint( $request['id'] );
		$board    = KanbanWP_Board::get( $board_id );
		if ( ! $board ) {
			return KanbanWP_Rest::error( 'kanbanwp_not_found', __( 'Board not found.', 'kanbanwp' ), 404 );
		}
		$is_manager = current_user_can( 'kanbanwp_manage_board', $board_id );

		$data = array();
		if ( null !== $request->get_param( 'name' ) ) {
			$data['name'] = sanitize_text_field( $request->get_param( 'name' ) );
		}
		if ( null !== $request->get_param( 'description' ) ) {
			$data['description'] = wp_kses_post( (string) $request->get_param( 'description' ) );
		}
		if ( null !== $request->get_param( 'favorite' ) ) {
			$data['favorite'] = rest_sanitize_boolean( $request->get_param( 'favorite' ) ) ? 1 : 0;
		}
		// Settings, folder and slug are manager-level.
		if ( $is_manager ) {
			if ( null !== $request->get_param( 'folder' ) ) {
				$data['folder'] = sanitize_text_field( $request->get_param( 'folder' ) );
			}
			if ( null !== $request->get_param( 'settings' ) ) {
				$settings = $request->get_param( 'settings' );
				if ( is_string( $settings ) ) {
					$settings = json_decode( $settings, true );
				}
				if ( is_array( $settings ) ) {
					$settings = self::clean_settings( $settings, $board_id );
					// The share token only changes through the portal token endpoint.
					// Always keep the stored one, so a stale tab can't bring back a revoked link.
					$old_settings = KanbanWP_Rest::json_arr( isset( $board->settings ) ? $board->settings : array() );
					if ( isset( $old_settings['public_token'] ) ) {
						$settings['public_token'] = $old_settings['public_token'];
					}
					$data['settings'] = $settings; // Board::update() encodes arrays only.
				}
			}
		}
		if ( empty( $data ) ) {
			return KanbanWP_Rest::error( 'kanbanwp_bad_request', __( 'Nothing to update.', 'kanbanwp' ), 400 );
		}
		KanbanWP_Board::update( $board_id, $data );
		KanbanWP_Rest::log_activity( $board_id, 'board.updated', 0, array( 'fields' => array_keys( $data ) ) );
		$board = KanbanWP_Board::get( $board_id );
		return new WP_REST_Response( KanbanWP_Rest::prepare_board( $board, true ), 200 );
	}

	/**
	 * Board settings from a request, limited to the keys the plugin reads:
	 * swimlanes (bool) and stage_post_sync (stage ID => post status).
	 * public_token is managed by the portal token endpoint, not here.
	 *
	 * @param array $settings Raw settings.
	 * @param int   $board_id Board ID.
	 * @return array
	 */
	protected static function clean_settings( $settings, $board_id ) {
		$clean = array();
		if ( array_key_exists( 'swimlanes', $settings ) ) {
			$clean['swimlanes'] = rest_sanitize_boolean( $settings['swimlanes'] );
		}
		if ( isset( $settings['stage_post_sync'] ) && is_array( $settings['stage_post_sync'] ) ) {
			$stage_ids = array();
			foreach ( (array) KanbanWP_Stage::for_board( $board_id ) as $s ) {
				$stage_ids[ (int) $s->id ] = true;
			}
			$sync = array();
			foreach ( $settings['stage_post_sync'] as $sid => $status ) {
				$sid    = absint( $sid );
				$status = is_scalar( $status ) ? sanitize_key( (string) $status ) : '';
				if ( isset( $stage_ids[ $sid ] ) && '' !== $status && KanbanWP_Post_Link::syncable_status( $status ) ) {
					$sync[ $sid ] = $status;
				}
			}
			$clean['stage_post_sync'] = $sync;
		}
		return $clean;
	}

	public static function delete_board( $request ) {
		$board_id = absint( $request['id'] );
		$board    = KanbanWP_Board::get( $board_id );
		if ( ! $board ) {
			return KanbanWP_Rest::error( 'kanbanwp_not_found', __( 'Board not found.', 'kanbanwp' ), 404 );
		}
		KanbanWP_Board::delete( $board_id );
		KanbanWP_Rest::log_activity( $board_id, 'board.deleted', 0, array( 'name' => $board->name ) );
		return new WP_REST_Response(
			array(
				'deleted' => true,
				'id'      => $board_id,
			),
			200
		);
	}

	public static function duplicate_board( $request ) {
		$board_id = absint( $request['id'] );
		$board    = KanbanWP_Board::get( $board_id );
		if ( ! $board ) {
			return KanbanWP_Rest::error( 'kanbanwp_not_found', __( 'Board not found.', 'kanbanwp' ), 404 );
		}
		// Board::create() inside duplicate() makes the current user an admin of the copy.
		$result = KanbanWP_Board::duplicate( $board_id );
		$new_id = is_wp_error( $result ) ? 0 : (int) $result;
		if ( ! $new_id ) {
			return KanbanWP_Rest::error( 'kanbanwp_duplicate_failed', __( 'Could not duplicate board.', 'kanbanwp' ), 500 );
		}
		KanbanWP_Rest::log_activity( $new_id, 'board.duplicated', 0, array( 'from' => $board_id ) );
		$new_board = KanbanWP_Board::get( $new_id );
		return new WP_REST_Response( KanbanWP_Rest::prepare_board( $new_board, true ), 201 );
	}

	public static function archive_board( $request ) {
		$board_id = absint( $request['id'] );
		$board    = KanbanWP_Board::get( $board_id );
		if ( ! $board ) {
			return KanbanWP_Rest::error( 'kanbanwp_not_found', __( 'Board not found.', 'kanbanwp' ), 404 );
		}
		$archived = $request->get_param( 'archived' );
		$archived = null === $archived ? 1 : ( $archived ? 1 : 0 );
		KanbanWP_Board::update( $board_id, array( 'archived' => $archived ) );
		KanbanWP_Rest::log_activity( $board_id, $archived ? 'board.archived' : 'board.unarchived' );
		$board = KanbanWP_Board::get( $board_id );
		return new WP_REST_Response( KanbanWP_Rest::prepare_board( $board, true ), 200 );
	}
}

add_action( 'rest_api_init', array( 'KanbanWP_REST_Boards', 'register_routes' ) );
