<?php
/**
 * KanbanWP AI REST endpoints (namespace kanbanwp/v1).
 *
 * Every route requires: a logged-in user, board 'edit' capability (or plugin
 * admin for board creation), AI permission for the user (KanbanWP_AI::user_allowed)
 * and a configured AI provider. AI calls are usage-logged and activity-logged
 * with agent 'ai'.
 *
 * Model notes (workstream A):
 * - Model rows are OBJECTS (e.g. $task->board_id), not assoc arrays.
 * - Task priorities: 'low', 'normal', 'high', 'urgent' (default 'normal').
 * - Task assignees: 'assignees' => array of user IDs (stored as string IDs).
 * - Task labels: 'labels' => array of label IDs (stored as string IDs).
 * - Task internal flag: 'internal' => 0|1; for_board() accepts 'internal' => 0
 *   to exclude internal tasks; KanbanWP_Comment::for_task( $id, false )
 *   excludes internal comments.
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class KanbanWP_REST_AI {

	const NAMESPACE = 'kanbanwp/v1';

	/**
	 * Most tasks one text-to-tasks request may create.
	 */
	const MAX_TEXT_TASKS = 50;

	/**
	 * Hook route registration.
	 */
	public static function register() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Register all AI routes.
	 */
	public static function register_routes() {
		$routes = array(
			'/ai/text-to-tasks'  => array(
				'callback' => array( __CLASS__, 'text_to_tasks' ),
				'perm'     => 'board',
				'args'     => array(
					'board_id' => array(
						'required' => true,
						'type'     => 'integer',
					),
					'stage_id' => array(
						'required' => false,
						'type'     => 'integer',
						'default'  => 0,
					),
					'text'     => array(
						'required'  => true,
						'type'      => 'string',
						'maxLength' => 20000,
					),
				),
			),
			'/ai/breakdown'      => array(
				'callback' => array( __CLASS__, 'breakdown' ),
				'perm'     => 'task',
				'args'     => array(
					'task_id' => array(
						'required' => true,
						'type'     => 'integer',
					),
				),
			),
			'/ai/summarize'      => array(
				'callback' => array( __CLASS__, 'summarize' ),
				'perm'     => 'task',
				'args'     => array(
					'task_id' => array(
						'required' => true,
						'type'     => 'integer',
					),
				),
			),
			'/ai/post-outline'   => array(
				'callback' => array( __CLASS__, 'post_outline' ),
				'perm'     => 'task',
				'args'     => array(
					'task_id' => array(
						'required' => true,
						'type'     => 'integer',
					),
				),
			),
			'/ai/post-draft'     => array(
				'callback' => array( __CLASS__, 'post_draft' ),
				'perm'     => 'task',
				'args'     => array(
					'task_id' => array(
						'required' => true,
						'type'     => 'integer',
					),
				),
			),
			'/ai/post-seo'       => array(
				'callback' => array( __CLASS__, 'post_seo' ),
				'perm'     => 'task',
				'args'     => array(
					'task_id' => array(
						'required' => true,
						'type'     => 'integer',
					),
				),
			),
			'/ai/board-summary'  => array(
				'callback' => array( __CLASS__, 'board_summary' ),
				'perm'     => 'board',
				'args'     => array(
					'board_id' => array(
						'required' => true,
						'type'     => 'integer',
					),
					'scope'    => array(
						'required' => false,
						'type'     => 'string',
						'default'  => 'standup',
						'enum'     => array( 'standup', 'weekly' ),
					),
				),
			),
			'/ai/generate-board' => array(
				'callback' => array( __CLASS__, 'generate_board' ),
				'perm'     => 'admin',
				'args'     => array(
					'goal'     => array(
						'required'  => true,
						'type'      => 'string',
						'maxLength' => 4000,
					),
					'template' => array(
						'required' => false,
						'type'     => 'string',
						'default'  => '',
					),
				),
			),
			'/ai/command'        => array(
				'callback' => array( __CLASS__, 'command' ),
				'perm'     => 'board',
				'args'     => array(
					'board_id' => array(
						'required' => true,
						'type'     => 'integer',
					),
					'command'  => array(
						'required'  => true,
						'type'      => 'string',
						'maxLength' => 2000,
					),
				),
			),
			'/ai/client-update'  => array(
				'callback' => array( __CLASS__, 'client_update' ),
				'perm'     => 'board',
				'args'     => array(
					'board_id' => array(
						'required' => true,
						'type'     => 'integer',
					),
					'tone'     => array(
						'required' => false,
						'type'     => 'string',
						'default'  => 'professional',
						'enum'     => array( 'professional', 'friendly' ),
					),
				),
			),
		);

		$permissions = array(
			'board' => array( __CLASS__, 'can_use_on_board' ),
			'task'  => array( __CLASS__, 'can_use_on_task' ),
			'admin' => array( __CLASS__, 'can_use_as_admin' ),
		);

		foreach ( $routes as $route => $def ) {
			register_rest_route(
				self::NAMESPACE,
				$route,
				array(
					'methods'             => 'POST',
					'callback'            => $def['callback'],
					'permission_callback' => $permissions[ $def['perm'] ],
					'args'                => $def['args'],
				)
			);
		}
	}

	/*
	--------------------------------------------------------------------- */
	/*
	Permissions                                                             */
	/* --------------------------------------------------------------------- */

	/**
	 * Permission for AI actions on a board: edit rights on the board, then
	 * the AI checks in check_permission().
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function can_use_on_board( $request ) {
		$board_id = absint( $request->get_param( 'board_id' ) );
		if ( $board_id && ! current_user_can( 'kanbanwp_edit_board', $board_id ) ) {
			return KanbanWP_Capabilities::board_error( $board_id );
		}
		return self::check_permission( $request, 'board' );
	}

	/**
	 * Permission for AI actions on a task: a user of this site, then edit
	 * rights on the task's board and the AI checks in check_permission().
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function can_use_on_task( $request ) {
		if ( ! current_user_can( 'kanbanwp_access' ) ) {
			return KanbanWP_Capabilities::access_error();
		}
		return self::check_permission( $request, 'task' );
	}

	/**
	 * Permission for AI actions only plugin admins run (generate a board).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function can_use_as_admin( $request ) {
		if ( ! current_user_can( 'kanbanwp_manage' ) ) {
			return KanbanWP_Capabilities::access_error();
		}
		return self::check_permission( $request, 'admin' );
	}

	/**
	 * Shared permission check.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param string          $mode    'board' (board_id param), 'task' (task_id param), 'admin' (plugin admin).
	 * @return true|WP_Error
	 */
	public static function check_permission( $request, $mode ) {
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'kanbanwp_rest_unauthorized', __( 'You must be logged in.', 'kanbanwp' ), array( 'status' => 401 ) );
		}
		$user_id = get_current_user_id();

		if ( 'admin' === $mode ) {
			$is_admin = false;
			if ( class_exists( 'KanbanWP_Capabilities' ) && KanbanWP_Capabilities::is_plugin_admin( $user_id ) ) {
				$is_admin = true;
			} elseif ( current_user_can( 'kanbanwp_manage' ) ) {
				$is_admin = true;
			}
			if ( ! $is_admin ) {
				return new WP_Error( 'kanbanwp_rest_forbidden', __( 'You do not have permission to do that.', 'kanbanwp' ), array( 'status' => 403 ) );
			}
		} else {
			$board_id = 0;
			if ( 'board' === $mode ) {
				$board_id = absint( $request->get_param( 'board_id' ) );
			} elseif ( 'task' === $mode ) {
				$task = self::get_task( absint( $request->get_param( 'task_id' ) ) );
				if ( is_wp_error( $task ) ) {
					return $task;
				}
				$board_id = (int) $task->board_id;
				if ( ! empty( $task->internal ) && ! self::can_view_internal( $board_id ) ) {
					return new WP_Error( 'kanbanwp_task_not_found', __( 'Task not found.', 'kanbanwp' ), array( 'status' => 404 ) );
				}
			}
			if ( ! $board_id ) {
				return new WP_Error( 'kanbanwp_rest_bad_request', __( 'A valid board is required.', 'kanbanwp' ), array( 'status' => 400 ) );
			}
			$board = class_exists( 'KanbanWP_Board' ) ? KanbanWP_Board::get( $board_id ) : null;
			if ( ! $board ) {
				return new WP_Error( 'kanbanwp_board_not_found', __( 'Board not found.', 'kanbanwp' ), array( 'status' => 404 ) );
			}
			if ( class_exists( 'KanbanWP_Capabilities' ) ) {
				if ( ! current_user_can( 'kanbanwp_edit_board', $board_id ) ) {
					return KanbanWP_Capabilities::board_error( $board_id );
				}
			}
		}

		if ( ! KanbanWP_AI::user_allowed( $user_id ) ) {
			return new WP_Error( 'kanbanwp_ai_forbidden', __( 'Your user role is not allowed to use AI features. Ask an administrator to add it in KanbanWP > Settings > AI.', 'kanbanwp' ), array( 'status' => 403 ) );
		}
		$config_error = KanbanWP_AI::config_error();
		if ( $config_error ) {
			return $config_error;
		}
		return true;
	}

	/*
	--------------------------------------------------------------------- */
	/*
	Helpers                                                                 */
	/* --------------------------------------------------------------------- */

	/**
	 * Load a task object or return a 404 error.
	 *
	 * @param int $task_id Task ID.
	 * @return object|WP_Error
	 */
	protected static function get_task( $task_id ) {
		$task = class_exists( 'KanbanWP_Task' ) ? KanbanWP_Task::get( absint( $task_id ) ) : null;
		if ( ! $task ) {
			return new WP_Error( 'kanbanwp_task_not_found', __( 'Task not found.', 'kanbanwp' ), array( 'status' => 404 ) );
		}
		return $task;
	}

	/**
	 * Whether the current user may see internal tasks and comments on a board.
	 *
	 * @param int $board_id Board ID.
	 * @return bool
	 */
	protected static function can_view_internal( $board_id ) {
		if ( ! class_exists( 'KanbanWP_Capabilities' ) ) {
			return false;
		}
		return current_user_can( 'kanbanwp_view_internal', $board_id );
	}

	/**
	 * Log AI activity with agent 'ai'.
	 *
	 * Details hold counts and settings only, never generated text: the
	 * activity feed is readable by every board member.
	 */
	protected static function log_ai( $board_id, $task_id, $action, $details = array() ) {
		if ( ! class_exists( 'KanbanWP_Activity' ) ) {
			return;
		}
		KanbanWP_Activity::log(
			array(
				'board_id' => absint( $board_id ),
				'task_id'  => absint( $task_id ),
				'user_id'  => get_current_user_id(),
				'agent'    => 'ai',
				'action'   => $action,
				'details'  => $details,
			)
		);
	}

	/**
	 * Normalize a model create() result (int|WP_Error) to an ID or WP_Error.
	 *
	 * @param int|WP_Error $result Create result.
	 * @return int|WP_Error
	 */
	protected static function create_id( $result ) {
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$id = absint( $result );
		if ( ! $id ) {
			return new WP_Error( 'kanbanwp_create_failed', __( 'The item could not be created.', 'kanbanwp' ), array( 'status' => 500 ) );
		}
		return $id;
	}

	/**
	 * Map stage_id => stage name for a board.
	 *
	 * @return array
	 */
	protected static function stage_names( $board_id ) {
		$names = array();
		if ( class_exists( 'KanbanWP_Stage' ) ) {
			foreach ( (array) KanbanWP_Stage::for_board( $board_id ) as $stage ) {
				$names[ (int) $stage->id ] = $stage->name;
			}
		}
		return $names;
	}

	/**
	 * Find a stage ID by name (case-insensitive) on a board.
	 */
	protected static function find_stage_by_name( $board_id, $name ) {
		$needle = mb_strtolower( trim( (string) $name ) );
		foreach ( self::stage_names( $board_id ) as $id => $stage_name ) {
			if ( mb_strtolower( trim( (string) $stage_name ) ) === $needle ) {
				return $id;
			}
		}
		return 0;
	}

	/**
	 * Find a task object by title (exact, then contains match) on a board.
	 *
	 * @return object|null
	 */
	protected static function find_task_by_title( $board_id, $title ) {
		$needle = mb_strtolower( trim( (string) $title ) );
		if ( '' === $needle || ! class_exists( 'KanbanWP_Task' ) ) {
			return null;
		}
		// Let SQL narrow the board to tasks whose title or description holds the text.
		$tasks = (array) KanbanWP_Task::for_board(
			$board_id,
			array(
				'search'   => trim( (string) $title ),
				'internal' => self::can_view_internal( $board_id ) ? null : 0,
				'limit'    => 200,
			)
		);
		foreach ( $tasks as $task ) {
			if ( mb_strtolower( trim( (string) $task->title ) ) === $needle ) {
				return $task;
			}
		}
		foreach ( $tasks as $task ) {
			if ( false !== mb_strpos( mb_strtolower( (string) $task->title ), $needle ) ) {
				return $task;
			}
		}
		return null;
	}

	/**
	 * Resolve label names to label IDs on a board, creating missing labels.
	 *
	 * @param int   $board_id Board ID.
	 * @param array $names    Label names.
	 * @return array Label IDs (ints).
	 */
	protected static function resolve_label_ids( $board_id, $names ) {
		$ids = array();
		if ( ! class_exists( 'KanbanWP_Label' ) ) {
			return $ids;
		}
		$existing = array();
		foreach ( (array) KanbanWP_Label::for_board( $board_id ) as $label ) {
			$existing[ mb_strtolower( trim( (string) $label->name ) ) ] = (int) $label->id;
		}
		foreach ( (array) $names as $name ) {
			$name = sanitize_text_field( (string) $name );
			if ( '' === $name ) {
				continue;
			}
			$key = mb_strtolower( $name );
			if ( isset( $existing[ $key ] ) ) {
				$ids[] = $existing[ $key ];
				continue;
			}
			$new_id = KanbanWP_Label::create(
				array(
					'board_id' => $board_id,
					'name'     => $name,
				)
			);
			if ( ! is_wp_error( $new_id ) && $new_id ) {
				$ids[]            = (int) $new_id;
				$existing[ $key ] = (int) $new_id;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Build a compact text context block for a task (task + comments).
	 */
	protected static function task_context_text( $task ) {
		$lines   = array();
		$lines[] = 'Title: ' . $task->title;
		if ( ! empty( $task->description ) ) {
			$lines[] = 'Description: ' . $task->description;
		}
		if ( ! empty( $task->priority ) ) {
			$lines[] = 'Priority: ' . $task->priority;
		}
		if ( ! empty( $task->due_date ) ) {
			$lines[] = 'Due date: ' . $task->due_date;
		}
		if ( class_exists( 'KanbanWP_Comment' ) ) {
			// Internal comments only go to the model for users who may see them.
			$comments = KanbanWP_Comment::for_task( (int) $task->id, self::can_view_internal( (int) $task->board_id ) );
			if ( ! empty( $comments ) ) {
				$lines[] = 'Comments:';
				foreach ( $comments as $c ) {
					$lines[] = '- ' . wp_strip_all_tags( (string) $c->content );
				}
			}
		}
		return implode( "\n", $lines );
	}

	/**
	 * Validate/normalise a priority value against the model's allowed list.
	 */
	protected static function sanitize_priority( $priority ) {
		$priority = sanitize_key( (string) $priority );
		$allowed  = array( 'low', 'normal', 'high', 'urgent' );
		return in_array( $priority, $allowed, true ) ? $priority : 'normal';
	}

	/*
	--------------------------------------------------------------------- */
	/*
	POST /ai/text-to-tasks                                                  */
	/* --------------------------------------------------------------------- */

	public static function text_to_tasks( $request ) {
		$board_id = absint( $request->get_param( 'board_id' ) );
		$text     = trim( (string) $request->get_param( 'text' ) );
		if ( '' === $text ) {
			return new WP_Error( 'kanbanwp_rest_bad_request', __( 'Text is required.', 'kanbanwp' ), array( 'status' => 400 ) );
		}

		$stage_id = absint( $request->get_param( 'stage_id' ) );
		if ( $stage_id && class_exists( 'KanbanWP_Stage' ) ) {
			$stage = KanbanWP_Stage::get( $stage_id );
			if ( ! $stage || (int) $stage->board_id !== $board_id ) {
				$stage_id = 0;
			}
		}
		if ( ! $stage_id && class_exists( 'KanbanWP_Stage' ) ) {
			$stages   = KanbanWP_Stage::for_board( $board_id );
			$first    = reset( $stages );
			$stage_id = $first ? (int) $first->id : 0;
		}

		$system = KanbanWP_AI_Prompts::build( 'text-to-tasks' );
		$result = KanbanWP_AI::complete(
			$system,
			$text,
			array(
				'user_id'  => get_current_user_id(),
				'board_id' => $board_id,
				'feature'  => 'text-to-tasks',
				'json'     => true,
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$items = KanbanWP_AI::extract_json( $result );
		if ( ! is_array( $items ) ) {
			return new WP_Error( 'kanbanwp_ai_bad_json', __( 'The AI response could not be parsed as tasks.', 'kanbanwp' ), array( 'status' => 502 ) );
		}
		if ( isset( $items['tasks'] ) && is_array( $items['tasks'] ) ) {
			$items = $items['tasks'];
		}

		$created = array();
		$items   = array_slice( array_values( $items ), 0, self::MAX_TEXT_TASKS );
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || empty( $item['title'] ) ) {
				continue;
			}
			$due_date = '';
			if ( isset( $item['due_in_days'] ) && is_numeric( $item['due_in_days'] ) && (int) $item['due_in_days'] >= 0 ) {
				$due_date = gmdate( 'Y-m-d', strtotime( '+' . (int) $item['due_in_days'] . ' days' ) );
			}
			$label_names = array();
			if ( isset( $item['labels'] ) && is_array( $item['labels'] ) ) {
				foreach ( $item['labels'] as $label ) {
					$label = sanitize_text_field( (string) $label );
					if ( '' !== $label ) {
						$label_names[] = $label;
					}
				}
			}
			$new_id = self::create_id(
				KanbanWP_Task::create(
					array(
						'board_id'    => $board_id,
						'stage_id'    => $stage_id,
						'title'       => sanitize_text_field( (string) $item['title'] ),
						'description' => isset( $item['description'] ) ? wp_kses_post( (string) $item['description'] ) : '',
						'priority'    => self::sanitize_priority( isset( $item['priority'] ) ? $item['priority'] : 'normal' ),
						'due_date'    => $due_date,
						'labels'      => self::resolve_label_ids( $board_id, $label_names ),
						'created_by'  => get_current_user_id(),
					)
				)
			);
			if ( is_wp_error( $new_id ) ) {
				continue;
			}
			$created[] = KanbanWP_Task::get( $new_id );
		}

		self::log_ai( $board_id, 0, 'ai.text_to_tasks', array( 'count' => count( $created ) ) );

		return rest_ensure_response(
			array(
				'tasks' => $created,
				'count' => count( $created ),
			)
		);
	}

	/*
	--------------------------------------------------------------------- */
	/*
	POST /ai/breakdown                                                      */
	/* --------------------------------------------------------------------- */

	public static function breakdown( $request ) {
		$task = self::get_task( $request->get_param( 'task_id' ) );
		if ( is_wp_error( $task ) ) {
			return $task;
		}
		$board_id = (int) $task->board_id;

		$system = KanbanWP_AI_Prompts::build( 'breakdown' );
		$result = KanbanWP_AI::complete(
			$system,
			self::task_context_text( $task ),
			array(
				'user_id'  => get_current_user_id(),
				'board_id' => $board_id,
				'feature'  => 'breakdown',
				'json'     => true,
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$items = KanbanWP_AI::extract_json( $result );
		if ( ! is_array( $items ) ) {
			return new WP_Error( 'kanbanwp_ai_bad_json', __( 'The AI response could not be parsed.', 'kanbanwp' ), array( 'status' => 502 ) );
		}
		if ( isset( $items['subtasks'] ) && is_array( $items['subtasks'] ) ) {
			$items = $items['subtasks'];
		}

		$suggestions = array();
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || empty( $item['title'] ) ) {
				continue;
			}
			$suggestions[] = array(
				'title'       => sanitize_text_field( (string) $item['title'] ),
				'description' => isset( $item['description'] ) ? wp_kses_post( (string) $item['description'] ) : '',
			);
		}

		self::log_ai( $board_id, (int) $task->id, 'ai.breakdown', array( 'suggestions' => count( $suggestions ) ) );

		// Suggestions only; the client decides which subtasks to create.
		return rest_ensure_response(
			array(
				'task_id'  => (int) $task->id,
				'subtasks' => $suggestions,
			)
		);
	}

	/*
	--------------------------------------------------------------------- */
	/*
	POST /ai/summarize                                                      */
	/* --------------------------------------------------------------------- */

	public static function summarize( $request ) {
		$task = self::get_task( $request->get_param( 'task_id' ) );
		if ( is_wp_error( $task ) ) {
			return $task;
		}
		$board_id = (int) $task->board_id;

		$system = KanbanWP_AI_Prompts::build( 'summarize' );
		$result = KanbanWP_AI::complete(
			$system,
			self::task_context_text( $task ),
			array(
				'user_id'  => get_current_user_id(),
				'board_id' => $board_id,
				'feature'  => 'summarize',
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		self::log_ai( $board_id, (int) $task->id, 'ai.summarize' );

		return rest_ensure_response(
			array(
				'task_id' => (int) $task->id,
				'summary' => $result,
			)
		);
	}

	/*
	--------------------------------------------------------------------- */
	/*
	WordPress content helpers (post outline / draft / SEO)                  */
	/* --------------------------------------------------------------------- */

	/**
	 * Gather post context for a task: linked WP post when present, else the task itself.
	 * The linked post is used only when the current user can read it and it
	 * has no password.
	 */
	protected static function post_context( $task ) {
		$post_id = (int) $task->post_id;
		$post    = $post_id ? get_post( $post_id ) : null;
		if ( $post && current_user_can( 'read_post', $post->ID ) && '' === $post->post_password ) {
			return array(
				'title'   => get_the_title( $post ),
				'content' => $post->post_content,
				'post_id' => $post->ID,
			);
		}
		return array(
			'title'   => $task->title,
			'content' => $task->description,
			'post_id' => 0,
		);
	}

	public static function post_outline( $request ) {
		$task = self::get_task( $request->get_param( 'task_id' ) );
		if ( is_wp_error( $task ) ) {
			return $task;
		}
		$board_id = (int) $task->board_id;
		$ctx      = self::post_context( $task );

		$system = KanbanWP_AI_Prompts::build( 'post-outline' );
		$result = KanbanWP_AI::complete(
			$system,
			"Post title: {$ctx['title']}\n\nSource material:\n{$ctx['content']}",
			array(
				'user_id'    => get_current_user_id(),
				'board_id'   => $board_id,
				'feature'    => 'post-outline',
				'max_tokens' => 1500,
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		self::log_ai( $board_id, (int) $task->id, 'ai.post_outline', array( 'post_id' => $ctx['post_id'] ) );

		return rest_ensure_response(
			array(
				'task_id' => (int) $task->id,
				'outline' => $result,
			)
		);
	}

	public static function post_draft( $request ) {
		$task = self::get_task( $request->get_param( 'task_id' ) );
		if ( is_wp_error( $task ) ) {
			return $task;
		}
		$board_id = (int) $task->board_id;
		$ctx      = self::post_context( $task );

		$system = KanbanWP_AI_Prompts::build( 'post-draft' );
		$result = KanbanWP_AI::complete(
			$system,
			"Post title: {$ctx['title']}\n\nSource material:\n{$ctx['content']}",
			array(
				'user_id'    => get_current_user_id(),
				'board_id'   => $board_id,
				'feature'    => 'post-draft',
				'max_tokens' => 3000,
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		self::log_ai(
			$board_id,
			(int) $task->id,
			'ai.post_draft',
			array(
				'post_id' => $ctx['post_id'],
				'length'  => mb_strlen( $result ),
			)
		);

		return rest_ensure_response(
			array(
				'task_id' => (int) $task->id,
				'draft'   => $result,
			)
		);
	}

	public static function post_seo( $request ) {
		$task = self::get_task( $request->get_param( 'task_id' ) );
		if ( is_wp_error( $task ) ) {
			return $task;
		}
		$board_id = (int) $task->board_id;
		$ctx      = self::post_context( $task );

		$system = KanbanWP_AI_Prompts::build( 'post-seo' );
		$result = KanbanWP_AI::complete(
			$system,
			"Post title: {$ctx['title']}\n\nContent:\n" . mb_substr( $ctx['content'], 0, 4000 ),
			array(
				'user_id'  => get_current_user_id(),
				'board_id' => $board_id,
				'feature'  => 'post-seo',
				'json'     => true,
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$seo = KanbanWP_AI::extract_json( $result );
		if ( ! is_array( $seo ) ) {
			return new WP_Error( 'kanbanwp_ai_bad_json', __( 'The AI response could not be parsed.', 'kanbanwp' ), array( 'status' => 502 ) );
		}

		$keywords = array();
		if ( isset( $seo['focus_keywords'] ) && is_array( $seo['focus_keywords'] ) ) {
			foreach ( $seo['focus_keywords'] as $kw ) {
				$kw = sanitize_text_field( (string) $kw );
				if ( '' !== $kw ) {
					$keywords[] = $kw;
				}
			}
		}

		self::log_ai( $board_id, (int) $task->id, 'ai.post_seo', array( 'post_id' => $ctx['post_id'] ) );

		return rest_ensure_response(
			array(
				'task_id'          => (int) $task->id,
				'seo_title'        => isset( $seo['seo_title'] ) ? sanitize_text_field( (string) $seo['seo_title'] ) : '',
				'meta_description' => isset( $seo['meta_description'] ) ? sanitize_text_field( (string) $seo['meta_description'] ) : '',
				'excerpt'          => isset( $seo['excerpt'] ) ? sanitize_textarea_field( (string) $seo['excerpt'] ) : '',
				'focus_keywords'   => $keywords,
			)
		);
	}

	/*
	--------------------------------------------------------------------- */
	/*
	POST /ai/board-summary                                                  */
	/* --------------------------------------------------------------------- */

	public static function board_summary( $request ) {
		$board_id = absint( $request->get_param( 'board_id' ) );
		$scope    = $request->get_param( 'scope' );
		$scope    = in_array( $scope, array( 'standup', 'weekly' ), true ) ? $scope : 'standup';

		$board = KanbanWP_Board::get( $board_id );
		$names = self::stage_names( $board_id );

		$grouped = array();
		$total   = 0;
		if ( class_exists( 'KanbanWP_Task' ) ) {
			$task_args = self::can_view_internal( $board_id ) ? array() : array( 'internal' => 0 );
			foreach ( (array) KanbanWP_Task::for_board( $board_id, $task_args ) as $task ) {
				$sname = isset( $names[ (int) $task->stage_id ] ) ? $names[ (int) $task->stage_id ] : __( 'No stage', 'kanbanwp' );
				if ( ! isset( $grouped[ $sname ] ) ) {
					$grouped[ $sname ] = array();
				}
				$grouped[ $sname ][] = $task->title . ( ! empty( $task->priority ) && 'normal' !== $task->priority ? ' [' . $task->priority . ']' : '' );
				++$total;
			}
		}

		$context = 'Board: ' . $board->name . "\n";
		foreach ( $grouped as $sname => $titles ) {
			$context .= "\n## {$sname} (" . count( $titles ) . ")\n- " . implode( "\n- ", $titles ) . "\n";
		}

		if ( 'weekly' === $scope ) {
			$system = KanbanWP_AI_Prompts::build( 'board-summary-weekly' );
		} else {
			$system = KanbanWP_AI_Prompts::build( 'board-summary-daily' );
		}

		$result = KanbanWP_AI::complete(
			$system,
			$context,
			array(
				'user_id'  => get_current_user_id(),
				'board_id' => $board_id,
				'feature'  => 'board-summary',
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		self::log_ai(
			$board_id,
			0,
			'ai.board_summary',
			array(
				'scope' => $scope,
				'tasks' => $total,
			)
		);

		return rest_ensure_response(
			array(
				'board_id' => $board_id,
				'scope'    => $scope,
				'summary'  => $result,
			)
		);
	}

	/*
	--------------------------------------------------------------------- */
	/*
	POST /ai/generate-board                                                 */
	/* --------------------------------------------------------------------- */

	public static function generate_board( $request ) {
		$goal     = trim( (string) $request->get_param( 'goal' ) );
		$template = sanitize_key( (string) $request->get_param( 'template' ) );
		if ( '' === $goal ) {
			return new WP_Error( 'kanbanwp_rest_bad_request', __( 'A goal is required.', 'kanbanwp' ), array( 'status' => 400 ) );
		}

		$system = KanbanWP_AI_Prompts::build( 'generate-board' );
		$prompt = 'Goal: ' . $goal;
		if ( '' !== $template ) {
			$prompt .= "\nStyle/template hint: " . $template;
		}

		$result = KanbanWP_AI::complete(
			$system,
			$prompt,
			array(
				'user_id' => get_current_user_id(),
				'feature' => 'generate-board',
				'json'    => true,
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$plan = KanbanWP_AI::extract_json( $result );
		if ( ! is_array( $plan ) || empty( $plan['board_name'] ) ) {
			return new WP_Error( 'kanbanwp_ai_bad_json', __( 'The AI response could not be parsed as a board plan.', 'kanbanwp' ), array( 'status' => 502 ) );
		}

		$board_id = self::create_id(
			KanbanWP_Board::create(
				array(
					'name'        => sanitize_text_field( (string) $plan['board_name'] ),
					'description' => sprintf(
						/* translators: %s: user goal text */
						__( 'Generated from goal: %s', 'kanbanwp' ),
						$goal
					),
					'created_by'  => get_current_user_id(),
					'template'    => 'none',
				)
			)
		);
		if ( is_wp_error( $board_id ) ) {
			return $board_id;
		}

		$stage_ids   = array();
		$position    = 0;
		$stage_names = array();
		if ( isset( $plan['stages'] ) && is_array( $plan['stages'] ) ) {
			foreach ( $plan['stages'] as $stage_name ) {
				$stage_name = sanitize_text_field( (string) $stage_name );
				if ( '' === $stage_name ) {
					continue;
				}
				$sid = self::create_id(
					KanbanWP_Stage::create(
						array(
							'board_id' => $board_id,
							'name'     => $stage_name,
							'position' => $position++,
						)
					)
				);
				if ( is_wp_error( $sid ) ) {
					continue;
				}
				$stage_ids[ mb_strtolower( $stage_name ) ] = $sid;
				$stage_names[ $sid ]                       = $stage_name;
			}
		}
		if ( empty( $stage_ids ) ) {
			// Fallback: a single default stage so tasks always have a home.
			$sid = self::create_id(
				KanbanWP_Stage::create(
					array(
						'board_id' => $board_id,
						'name'     => __( 'To Do', 'kanbanwp' ),
						'position' => 0,
					)
				)
			);
			if ( ! is_wp_error( $sid ) ) {
				$stage_ids[ mb_strtolower( __( 'To Do', 'kanbanwp' ) ) ] = $sid;
			}
		}
		$default_stage = $stage_ids ? reset( $stage_ids ) : 0;

		$created_tasks = array();
		if ( isset( $plan['tasks'] ) && is_array( $plan['tasks'] ) ) {
			foreach ( $plan['tasks'] as $item ) {
				if ( ! is_array( $item ) || empty( $item['title'] ) ) {
					continue;
				}
				$stage_key  = mb_strtolower( trim( (string) ( isset( $item['stage'] ) ? $item['stage'] : '' ) ) );
				$task_stage = isset( $stage_ids[ $stage_key ] ) ? $stage_ids[ $stage_key ] : $default_stage;
				$new_id     = self::create_id(
					KanbanWP_Task::create(
						array(
							'board_id'    => $board_id,
							'stage_id'    => $task_stage,
							'title'       => sanitize_text_field( (string) $item['title'] ),
							'description' => isset( $item['description'] ) ? wp_kses_post( (string) $item['description'] ) : '',
							'priority'    => self::sanitize_priority( isset( $item['priority'] ) ? $item['priority'] : 'normal' ),
							'created_by'  => get_current_user_id(),
						)
					)
				);
				if ( is_wp_error( $new_id ) ) {
					continue;
				}
				$created_tasks[] = KanbanWP_Task::get( $new_id );
			}
		}

		self::log_ai(
			$board_id,
			0,
			'ai.generate_board',
			array(
				'goal'  => mb_substr( $goal, 0, 200 ),
				'tasks' => count( $created_tasks ),
			)
		);

		return rest_ensure_response(
			array(
				'board'  => KanbanWP_Board::get( $board_id ),
				'stages' => array_values( $stage_names ),
				'tasks'  => $created_tasks,
			)
		);
	}

	/*
	--------------------------------------------------------------------- */
	/*
	POST /ai/command                                                        */
	/* --------------------------------------------------------------------- */

	/**
	 * Regex-based intent patterns tried before the LLM fallback.
	 *
	 * @return array
	 */
	protected static function command_patterns() {
		return array(
			'create'   => '/^create(?:\s+a)?\s+task\s+["\x{201c}\x{201d}\'](.+?)["\x{201c}\x{201d}\'](?:\s+in(?:\s+the)?\s+stage\s+["\x{201c}\x{201d}\']?(.+?)["\x{201c}\x{201d}\']?)?$/iu',
			'move'     => '/^move\s+["\x{201c}\x{201d}\'](.+?)["\x{201c}\x{201d}\']\s+to\s+(?:the\s+stage\s+)?["\x{201c}\x{201d}\']?(.+?)["\x{201c}\x{201d}\']?$/iu',
			'assign'   => '/^assign\s+["\x{201c}\x{201d}\'](.+?)["\x{201c}\x{201d}\']\s+to\s+(.+?)$/iu',
			'priority' => '/^set\s+(?:the\s+)?priority\s+(?:of|for)\s+["\x{201c}\x{201d}\'](.+?)["\x{201c}\x{201d}\']\s+to\s+(low|normal|high|urgent)$/iu',
			'due'      => '/^set\s+(?:the\s+)?due\s+date\s+(?:of|for)\s+["\x{201c}\x{201d}\'](.+?)["\x{201c}\x{201d}\']\s+to\s+(\d{4}-\d{2}-\d{2}|today|tomorrow)$/iu',
		);
	}

	public static function command( $request ) {
		$board_id = absint( $request->get_param( 'board_id' ) );
		$command  = trim( (string) $request->get_param( 'command' ) );
		if ( '' === $command ) {
			return new WP_Error( 'kanbanwp_rest_bad_request', __( 'A command is required.', 'kanbanwp' ), array( 'status' => 400 ) );
		}

		$actions = self::parse_command_regex( $board_id, $command );
		$via     = 'regex';
		if ( null === $actions ) {
			$via     = 'llm';
			$actions = self::parse_command_llm( $board_id, $command );
			if ( is_wp_error( $actions ) ) {
				return $actions;
			}
		}

		$actions = array_slice( (array) $actions, 0, 10 ); // Cap at 10 actions.
		$results = array();
		foreach ( $actions as $action ) {
			$results[] = self::execute_command_action( $board_id, $action );
		}

		self::log_ai(
			$board_id,
			0,
			'ai.command',
			array(
				'command' => mb_substr( $command, 0, 200 ),
				'via'     => $via,
				'actions' => count( $results ),
			)
		);

		return rest_ensure_response(
			array(
				'via'     => $via,
				'results' => $results,
			)
		);
	}

	/**
	 * Try the regex intents. Returns null when nothing matched.
	 */
	protected static function parse_command_regex( $board_id, $command ) {
		$patterns = self::command_patterns();

		if ( preg_match( $patterns['create'], $command, $m ) ) {
			$params = array( 'title' => trim( $m[1] ) );
			if ( isset( $m[2] ) && '' !== trim( $m[2] ) ) {
				$params['stage'] = trim( $m[2] );
			}
			return array(
				array(
					'op'     => 'create_task',
					'params' => $params,
				),
			);
		}
		if ( preg_match( $patterns['move'], $command, $m ) ) {
			return array(
				array(
					'op'     => 'move_task',
					'params' => array(
						'task'  => trim( $m[1] ),
						'stage' => trim( $m[2] ),
					),
				),
			);
		}
		if ( preg_match( $patterns['assign'], $command, $m ) ) {
			return array(
				array(
					'op'     => 'update_task',
					'params' => array(
						'task'     => trim( $m[1] ),
						'assignee' => trim( $m[2] ),
					),
				),
			);
		}
		if ( preg_match( $patterns['priority'], $command, $m ) ) {
			return array(
				array(
					'op'     => 'update_task',
					'params' => array(
						'task'     => trim( $m[1] ),
						'priority' => strtolower( trim( $m[2] ) ),
					),
				),
			);
		}
		if ( preg_match( $patterns['due'], $command, $m ) ) {
			$due = strtolower( trim( $m[2] ) );
			if ( 'today' === $due ) {
				$due = gmdate( 'Y-m-d' );
			} elseif ( 'tomorrow' === $due ) {
				$due = gmdate( 'Y-m-d', strtotime( '+1 day' ) );
			}
			return array(
				array(
					'op'     => 'update_task',
					'params' => array(
						'task'     => trim( $m[1] ),
						'due_date' => $due,
					),
				),
			);
		}
		return null;
	}

	/**
	 * LLM fallback: ask the model to emit a JSON action list.
	 *
	 * @return array|WP_Error
	 */
	protected static function parse_command_llm( $board_id, $command ) {
		$names  = self::stage_names( $board_id );
		$system = 'You parse natural-language commands for a kanban board app. '
			. 'Output ONLY valid JSON: {"actions": [{"op": "create_task|move_task|update_task|add_comment", "params": {...}}]}. '
			. 'Param shapes: create_task {"title", "description?", "stage?", "priority? (low|normal|high|urgent)", "due_date? (YYYY-MM-DD)"}; '
			. 'move_task {"task" (title), "stage" (stage name)}; '
			. 'update_task {"task" (title), "title?", "description?", "priority?", "due_date?", "assignee?"}; '
			. 'add_comment {"task" (title), "content"}. '
			. 'Copy names exactly as the user wrote them. At most 10 actions. No prose, no markdown fences. '
			. 'Available stages: ' . implode( ', ', array_values( $names ) );

		$result = KanbanWP_AI::complete(
			$system,
			$command,
			array(
				'user_id'  => get_current_user_id(),
				'board_id' => $board_id,
				'feature'  => 'command-parse',
				'json'     => true,
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$parsed = KanbanWP_AI::extract_json( $result );
		if ( ! is_array( $parsed ) || ! isset( $parsed['actions'] ) || ! is_array( $parsed['actions'] ) ) {
			return new WP_Error( 'kanbanwp_ai_bad_json', __( 'The command could not be understood.', 'kanbanwp' ), array( 'status' => 422 ) );
		}
		return $parsed['actions'];
	}

	/**
	 * Resolve an assignee reference (user ID, login, email or display name) to
	 * a user ID. Only users with access to the board are matched.
	 *
	 * @param int    $board_id Board ID.
	 * @param string $ref      Reference text.
	 * @return int User ID, or 0 when no board member matches.
	 */
	protected static function resolve_assignee( $board_id, $ref ) {
		$ref = trim( (string) $ref );
		if ( '' === $ref ) {
			return 0;
		}
		$user = null;
		if ( is_numeric( $ref ) ) {
			$user = get_userdata( absint( $ref ) );
		} elseif ( is_email( $ref ) ) {
			$user = get_user_by( 'email', $ref );
		} else {
			$user = get_user_by( 'login', $ref );
		}
		if ( $user && KanbanWP_Capabilities::user_can_board( (int) $user->ID, $board_id, 'view' ) ) {
			return (int) $user->ID;
		}
		if ( is_numeric( $ref ) || is_email( $ref ) ) {
			return 0;
		}
		// Display-name match, limited to the board's members.
		$needle = mb_strtolower( $ref );
		if ( class_exists( 'KanbanWP_Member' ) ) {
			foreach ( (array) KanbanWP_Member::for_board( $board_id ) as $member ) {
				if ( '' !== (string) $member->display_name && false !== mb_strpos( mb_strtolower( (string) $member->display_name ), $needle ) ) {
					return (int) $member->user_id;
				}
			}
		}
		return 0;
	}

	/**
	 * Move a task the same way the REST move endpoint does (renumbering,
	 * activity log, kanbanwp_task_moved and stage automation).
	 *
	 * @param int      $task_id  Task ID.
	 * @param int      $stage_id Target stage ID (already checked to be on the task's board).
	 * @param int|null $position Target position, null for the end of the stage.
	 * @return true|WP_Error
	 */
	protected static function move_task_like_rest( $task_id, $stage_id, $position = null ) {
		$result = KanbanWP_REST_Tasks::perform_move( absint( $task_id ), absint( $stage_id ), null === $position ? null : absint( $position ) );
		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Execute one validated command action.
	 */
	protected static function execute_command_action( $board_id, $action ) {
		$op     = isset( $action['op'] ) ? sanitize_key( $action['op'] ) : '';
		$params = isset( $action['params'] ) && is_array( $action['params'] ) ? $action['params'] : array();
		$fail   = function ( $message ) use ( $op ) {
			return array(
				'op'    => $op,
				'ok'    => false,
				'error' => $message,
			);
		};

		switch ( $op ) {
			case 'create_task':
				if ( empty( $params['title'] ) ) {
					return $fail( __( 'A title is required to create a task.', 'kanbanwp' ) );
				}
				$stage_id = 0;
				if ( ! empty( $params['stage'] ) ) {
					$stage_id = self::find_stage_by_name( $board_id, $params['stage'] );
					if ( ! $stage_id ) {
						/* translators: %s: Stage name. */
						return $fail( sprintf( __( 'Stage "%s" not found.', 'kanbanwp' ), $params['stage'] ) );
					}
				} else {
					$names    = self::stage_names( $board_id );
					$stage_id = $names ? (int) key( $names ) : 0;
				}
				$new_id = self::create_id(
					KanbanWP_Task::create(
						array(
							'board_id'    => $board_id,
							'stage_id'    => $stage_id,
							'title'       => sanitize_text_field( (string) $params['title'] ),
							'description' => isset( $params['description'] ) ? wp_kses_post( (string) $params['description'] ) : '',
							'priority'    => self::sanitize_priority( isset( $params['priority'] ) ? $params['priority'] : 'normal' ),
							'due_date'    => isset( $params['due_date'] ) ? sanitize_text_field( (string) $params['due_date'] ) : '',
							'created_by'  => get_current_user_id(),
						)
					)
				);
				if ( is_wp_error( $new_id ) ) {
					return $fail( $new_id->get_error_message() );
				}
				return array(
					'op'      => $op,
					'ok'      => true,
					'task_id' => $new_id,
				);

			case 'move_task':
			case 'update_task':
				if ( empty( $params['task'] ) ) {
					return $fail( __( 'A task reference is required.', 'kanbanwp' ) );
				}
				$task = is_numeric( $params['task'] ) ? self::get_task( $params['task'] ) : self::find_task_by_title( $board_id, $params['task'] );
				if ( is_wp_error( $task ) ) {
					return $fail( $task->get_error_message() );
				}
				if ( ! $task || (int) $task->board_id !== $board_id || ( ! empty( $task->internal ) && ! self::can_view_internal( $board_id ) ) ) {
					/* translators: %s: Task title. */
					return $fail( sprintf( __( 'Task "%s" not found on this board.', 'kanbanwp' ), $params['task'] ) );
				}
				$task_id = (int) $task->id;

				if ( 'move_task' === $op ) {
					if ( empty( $params['stage'] ) ) {
						return $fail( __( 'A stage is required to move a task.', 'kanbanwp' ) );
					}
					$stage_id = self::find_stage_by_name( $board_id, $params['stage'] );
					if ( ! $stage_id ) {
						/* translators: %s: Stage name. */
						return $fail( sprintf( __( 'Stage "%s" not found.', 'kanbanwp' ), $params['stage'] ) );
					}
					$moved = self::move_task_like_rest( $task_id, $stage_id, isset( $params['position'] ) ? absint( $params['position'] ) : null );
					if ( is_wp_error( $moved ) ) {
						return $fail( $moved->get_error_message() );
					}
					return array(
						'op'       => $op,
						'ok'       => true,
						'task_id'  => $task_id,
						'stage_id' => $stage_id,
					);
				}

				$update = array();
				foreach ( array( 'title', 'description', 'due_date' ) as $field ) {
					if ( isset( $params[ $field ] ) && '' !== trim( (string) $params[ $field ] ) ) {
						$update[ $field ] = 'description' === $field ? wp_kses_post( (string) $params[ $field ] ) : sanitize_text_field( (string) $params[ $field ] );
					}
				}
				if ( isset( $params['priority'] ) ) {
					$update['priority'] = self::sanitize_priority( $params['priority'] );
				}
				if ( isset( $params['assignee'] ) ) {
					$assignee_id = self::resolve_assignee( $board_id, $params['assignee'] );
					if ( ! $assignee_id ) {
						/* translators: %s: user reference from the command */
						return $fail( sprintf( __( 'No board member matches "%s".', 'kanbanwp' ), $params['assignee'] ) );
					}
					// Assignees are stored as an array of IDs (string-cast by the model).
					$update['assignees'] = array( $assignee_id );
				}
				$move_to = 0;
				if ( isset( $params['stage'] ) && '' !== trim( (string) $params['stage'] ) ) {
					$move_to = self::find_stage_by_name( $board_id, $params['stage'] );
					if ( ! $move_to ) {
						/* translators: %s: Stage name. */
						return $fail( sprintf( __( 'Stage "%s" not found.', 'kanbanwp' ), $params['stage'] ) );
					}
				}
				if ( empty( $update ) && ! $move_to ) {
					return $fail( __( 'Nothing to update.', 'kanbanwp' ) );
				}
				if ( ! empty( $update ) ) {
					$updated = KanbanWP_Task::update( $task_id, $update );
					if ( is_wp_error( $updated ) ) {
						return $fail( $updated->get_error_message() );
					}
				}
				// Stage changes go through the move path (automation, ordering, hooks).
				if ( $move_to && (int) $task->stage_id !== $move_to ) {
					$moved = self::move_task_like_rest( $task_id, $move_to );
					if ( is_wp_error( $moved ) ) {
						return $fail( $moved->get_error_message() );
					}
				}
				return array(
					'op'      => $op,
					'ok'      => true,
					'task_id' => $task_id,
				);

			case 'add_comment':
				if ( empty( $params['task'] ) || empty( $params['content'] ) ) {
					return $fail( __( 'A task and comment content are required.', 'kanbanwp' ) );
				}
				$task = is_numeric( $params['task'] ) ? self::get_task( $params['task'] ) : self::find_task_by_title( $board_id, $params['task'] );
				if ( is_wp_error( $task ) ) {
					return $fail( $task->get_error_message() );
				}
				if ( ! $task || (int) $task->board_id !== $board_id || ( ! empty( $task->internal ) && ! self::can_view_internal( $board_id ) ) ) {
					/* translators: %s: Task title. */
					return $fail( sprintf( __( 'Task "%s" not found on this board.', 'kanbanwp' ), $params['task'] ) );
				}
				$comment_id = self::create_id(
					KanbanWP_Comment::create(
						array(
							'task_id' => (int) $task->id,
							'content' => wp_kses_post( (string) $params['content'] ),
							'user_id' => get_current_user_id(),
						)
					)
				);
				if ( is_wp_error( $comment_id ) ) {
					return $fail( $comment_id->get_error_message() );
				}
				return array(
					'op'         => $op,
					'ok'         => true,
					'task_id'    => (int) $task->id,
					'comment_id' => $comment_id,
				);

			default:
				/* translators: %s: Action name. */
				return $fail( sprintf( __( 'Unknown action "%s".', 'kanbanwp' ), $op ) );
		}
	}

	/*
	--------------------------------------------------------------------- */
	/*
	POST /ai/client-update                                                  */
	/* --------------------------------------------------------------------- */

	public static function client_update( $request ) {
		$board_id = absint( $request->get_param( 'board_id' ) );
		$tone     = $request->get_param( 'tone' );
		$tone     = in_array( $tone, array( 'professional', 'friendly' ), true ) ? $tone : 'professional';

		$board = KanbanWP_Board::get( $board_id );
		$names = self::stage_names( $board_id );

		// Client-safe data fetch: internal tasks and comments are excluded at
		// the data layer ('internal' => 0 / include_internal = false), never
		// just hidden in the prompt.
		$grouped = array();
		if ( class_exists( 'KanbanWP_Task' ) ) {
			foreach ( (array) KanbanWP_Task::for_board( $board_id, array( 'internal' => 0 ) ) as $task ) {
				$sname = isset( $names[ (int) $task->stage_id ] ) ? $names[ (int) $task->stage_id ] : __( 'No stage', 'kanbanwp' );
				if ( ! isset( $grouped[ $sname ] ) ) {
					$grouped[ $sname ] = array();
				}
				$line = $task->title;
				if ( class_exists( 'KanbanWP_Comment' ) ) {
					$visible = array();
					foreach ( (array) KanbanWP_Comment::for_task( (int) $task->id, false ) as $c ) {
						$content = trim( wp_strip_all_tags( (string) $c->content ) );
						if ( '' !== $content ) {
							$visible[] = $content;
						}
					}
					if ( $visible ) {
						$line .= ' (latest update: ' . $visible[ count( $visible ) - 1 ] . ')';
					}
				}
				$grouped[ $sname ][] = $line;
			}
		}

		$context = 'Project: ' . $board->name . "\n";
		foreach ( $grouped as $sname => $titles ) {
			$context .= "\n## {$sname}\n- " . implode( "\n- ", $titles ) . "\n";
		}

		$system = KanbanWP_AI_Prompts::build( 'friendly' === $tone ? 'client-update-friendly' : 'client-update-professional' );

		$result = KanbanWP_AI::complete(
			$system,
			$context,
			array(
				'user_id'  => get_current_user_id(),
				'board_id' => $board_id,
				'feature'  => 'client-update',
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		self::log_ai( $board_id, 0, 'ai.client_update', array( 'tone' => $tone ) );

		return rest_ensure_response(
			array(
				'board_id' => $board_id,
				'tone'     => $tone,
				'update'   => $result,
			)
		);
	}
}

if ( function_exists( 'add_action' ) ) {
	KanbanWP_REST_AI::register();
}
