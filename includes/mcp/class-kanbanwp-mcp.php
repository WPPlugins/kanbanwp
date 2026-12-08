<?php
/**
 * KanbanWP MCP server (JSON-RPC 2.0 over HTTP).
 *
 * Endpoint: POST {site}/wp-json/kanbanwp/v1/mcp
 *
 * Authentication: the site-wide MCP token (KanbanWP → Settings → MCP).
 * Send it as `Authorization: Bearer <token>`. Clients that cannot set
 * headers may pass it as `params.auth` in the JSON-RPC payload instead.
 *
 * Security model: the token is equivalent to an application password — it
 * grants full read/write access to every board. Treat it like an admin API
 * key, rotate it if exposed, and never ship it to untrusted clients. Every
 * tool call is written to the activity log with agent = the client name
 * (from the X-KanbanWP-Agent header, params.agent, or 'mcp' fallback), so
 * agent actions stay auditable.
 *
 * Supported methods: initialize, tools/list, tools/call,
 * notifications/initialized. GET on the endpoint returns 405.
 *
 * Model notes (workstream A): rows are OBJECTS; task assignees are passed as
 * 'assignees' => array of user IDs (stored as string IDs); priorities are
 * 'low'|'normal'|'high'|'urgent'.
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class KanbanWP_MCP {

	const NAMESPACE = 'kanbanwp/v1';
	const ROUTE     = '/mcp';
	const PROTOCOL  = '2024-11-05';
	const VERSION   = '1.0.0';

	/**
	 * Hook route registration.
	 */
	public static function register() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Register POST (JSON-RPC) and GET (405) routes.
	 */
	public static function register_routes() {
		register_rest_route(
			self::NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle' ),
				'permission_callback' => array( __CLASS__, 'check_token' ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'method_not_allowed' ),
				// Answers only while MCP is on. The 405 holds no data, and clients
				// that send the token in the JSON body have no body on a GET.
				'permission_callback' => array( __CLASS__, 'check_enabled' ),
			)
		);
	}

	/*
	--------------------------------------------------------------------- */
	/*
	JSON-RPC plumbing                                                       */
	/* --------------------------------------------------------------------- */

	/**
	 * Build a JSON-RPC success envelope.
	 */
	protected static function success( $id, $result, $status = 200 ) {
		return new WP_REST_Response(
			array(
				'jsonrpc' => '2.0',
				'id'      => $id,
				'result'  => $result,
			),
			$status
		);
	}

	/**
	 * Build a JSON-RPC error envelope.
	 */
	protected static function error( $code, $message, $id = null, $http_status = 200, $data = null ) {
		$error = array(
			'code'    => is_int( $code ) ? $code : -32603,
			'message' => $message,
		);
		if ( null !== $data ) {
			$error['data'] = $data;
		}
		return new WP_REST_Response(
			array(
				'jsonrpc' => '2.0',
				'id'      => $id,
				'error'   => $error,
			),
			$http_status
		);
	}

	/**
	 * GET handler: the endpoint is POST-only.
	 */
	public static function method_not_allowed( $request ) {
		$response = self::error( -32600, __( 'Method Not Allowed. Use POST with a JSON-RPC 2.0 body.', 'kanbanwp' ), null, 405 );
		$response->header( 'Allow', 'POST' );
		return $response;
	}

	/**
	 * Resolve the acting agent's client name for audit logging.
	 */
	protected static function client_name( $request, $payload ) {
		$header = $request->get_header( 'x-kanbanwp-agent' );
		if ( $header ) {
			return sanitize_text_field( $header );
		}
		if ( isset( $payload['params']['agent'] ) ) {
			return sanitize_text_field( (string) $payload['params']['agent'] );
		}
		if ( isset( $payload['params']['_meta']['client'] ) ) {
			return sanitize_text_field( (string) $payload['params']['_meta']['client'] );
		}
		return 'mcp';
	}

	/**
	 * REST permission check for the MCP endpoint.
	 *
	 * MCP clients authenticate with the site's MCP bearer token, not a
	 * WordPress login cookie. The endpoint is off until an admin enables MCP
	 * and generates a token under KanbanWP > Settings > MCP.
	 *
	 * There is no current_user_can() here on purpose: the caller is an MCP
	 * client with no WordPress user. Only a plugin admin (kanbanwp_manage)
	 * can turn MCP on and create the token, which is compared with
	 * hash_equals().
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function check_token( $request ) {
		$enabled = self::check_enabled();
		if ( is_wp_error( $enabled ) ) {
			return $enabled;
		}

		$token = trim( (string) kanbanwp_get_setting( 'mcp_token', '' ) );
		if ( '' === $token ) {
			return new WP_Error( 'kanbanwp_mcp_no_token', __( 'MCP token is not configured. Generate one under KanbanWP → Settings → MCP.', 'kanbanwp' ), array( 'status' => 403 ) );
		}

		$auth_header = $request->get_header( 'authorization' );
		if ( $auth_header && hash_equals( 'Bearer ' . $token, trim( $auth_header ) ) ) {
			return true;
		}
		// Fallback for clients that cannot set HTTP headers.
		$payload = json_decode( (string) $request->get_body(), true );
		if ( is_array( $payload ) && isset( $payload['params']['auth'] ) && hash_equals( $token, (string) $payload['params']['auth'] ) ) {
			return true;
		}
		return new WP_Error( 'kanbanwp_mcp_unauthorized', __( 'Unauthorized. Provide a valid MCP bearer token.', 'kanbanwp' ), array( 'status' => 401 ) );
	}

	/**
	 * REST permission check for GET /mcp: refused while MCP is off.
	 *
	 * GET returns no data: the handler only answers 405 with an Allow: POST
	 * header, so there is no user capability to check.
	 *
	 * @return true|WP_Error
	 */
	public static function check_enabled() {
		if ( ! kanbanwp_get_setting( 'mcp_enabled', false ) ) {
			return new WP_Error( 'kanbanwp_mcp_disabled', __( 'MCP is disabled. Enable it under KanbanWP → Settings → MCP.', 'kanbanwp' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * Main JSON-RPC dispatcher. Runs only after check_token() passed.
	 */
	public static function handle( $request ) {
		$raw     = $request->get_body();
		$payload = json_decode( $raw, true );

		if ( ! is_array( $payload ) ) {
			return self::error( -32700, __( 'Parse error. The request body must be valid JSON.', 'kanbanwp' ), null );
		}
		if ( ! isset( $payload['jsonrpc'] ) || '2.0' !== $payload['jsonrpc'] || ! isset( $payload['method'] ) || ! is_string( $payload['method'] ) ) {
			return self::error( -32600, __( 'Invalid Request. Expected a JSON-RPC 2.0 object with a method.', 'kanbanwp' ), array_key_exists( 'id', $payload ) ? $payload['id'] : null );
		}

		$id     = array_key_exists( 'id', $payload ) ? $payload['id'] : null;
		$method = $payload['method'];
		$params = isset( $payload['params'] ) && is_array( $payload['params'] ) ? $payload['params'] : array();

		switch ( $method ) {
			case 'initialize':
				return self::success(
					$id,
					array(
						'protocolVersion' => self::PROTOCOL,
						'capabilities'    => array( 'tools' => new stdClass() ),
						'serverInfo'      => array(
							'name'    => 'kanbanwp',
							'version' => self::VERSION,
						),
					)
				);

			case 'notifications/initialized':
				// JSON-RPC notifications get no result body; 202 acknowledges receipt.
				return new WP_REST_Response( null, 202 );

			case 'tools/list':
				return self::success( $id, array( 'tools' => array_values( self::tool_definitions() ) ) );

			case 'tools/call':
				return self::call_tool( $request, $payload, $id, $params );

			default:
				/* translators: %s: JSON-RPC method name sent by the client. */
				return self::error( -32601, sprintf( __( 'Method not found: %s.', 'kanbanwp' ), $method ), $id );
		}
	}

	/*
	--------------------------------------------------------------------- */
	/*
	Tool definitions                                                        */
	/* --------------------------------------------------------------------- */

	/**
	 * The 7 MCP tools with JSON schemas.
	 *
	 * @return array keyed by tool name.
	 */
	protected static function tool_definitions() {
		return array(
			'list_boards' => array(
				'name'        => 'list_boards',
				'description' => __( 'List all KanbanWP boards.', 'kanbanwp' ),
				'inputSchema' => array(
					'type'                 => 'object',
					'properties'           => new stdClass(),
					'additionalProperties' => false,
				),
			),
			'get_board'   => array(
				'name'        => 'get_board',
				'description' => __( 'Get a board with its stages and tasks.', 'kanbanwp' ),
				'inputSchema' => array(
					'type'       => 'object',
					'properties' => array(
						'board_id' => array(
							'type'        => 'integer',
							'description' => 'Board ID.',
						),
					),
					'required'   => array( 'board_id' ),
				),
			),
			'list_tasks'  => array(
				'name'        => 'list_tasks',
				'description' => __( 'List tasks on a board, optionally filtered by stage. Returns one page of tasks and the total count.', 'kanbanwp' ),
				'inputSchema' => array(
					'type'       => 'object',
					'properties' => array(
						'board_id' => array(
							'type'        => 'integer',
							'description' => 'Board ID.',
						),
						'stage_id' => array(
							'type'        => 'integer',
							'description' => 'Optional stage ID filter.',
						),
						'limit'    => array(
							'type'        => 'integer',
							'description' => 'Tasks per page, 1 to 500. Default 200.',
						),
						'offset'   => array(
							'type'        => 'integer',
							'description' => 'Tasks to skip, for the next page. Default 0.',
						),
					),
					'required'   => array( 'board_id' ),
				),
			),
			'create_task' => array(
				'name'        => 'create_task',
				'description' => __( 'Create a task on a board.', 'kanbanwp' ),
				'inputSchema' => array(
					'type'       => 'object',
					'properties' => array(
						'board_id'    => array(
							'type'        => 'integer',
							'description' => 'Board ID.',
						),
						'title'       => array(
							'type'        => 'string',
							'description' => 'Task title.',
						),
						'description' => array(
							'type'        => 'string',
							'description' => 'Task description.',
						),
						'stage_id'    => array(
							'type'        => 'integer',
							'description' => 'Stage ID. Defaults to the first stage.',
						),
						'priority'    => array(
							'type' => 'string',
							'enum' => array( 'low', 'normal', 'high', 'urgent' ),
						),
						'assignee_id' => array(
							'type'        => 'integer',
							'description' => 'WordPress user ID to assign.',
						),
						'due_date'    => array(
							'type'        => 'string',
							'description' => 'Due date (YYYY-MM-DD).',
						),
					),
					'required'   => array( 'board_id', 'title' ),
				),
			),
			'update_task' => array(
				'name'        => 'update_task',
				'description' => __( 'Update a task\'s fields.', 'kanbanwp' ),
				'inputSchema' => array(
					'type'       => 'object',
					'properties' => array(
						'task_id'     => array(
							'type'        => 'integer',
							'description' => 'Task ID.',
						),
						'title'       => array( 'type' => 'string' ),
						'description' => array( 'type' => 'string' ),
						'priority'    => array(
							'type' => 'string',
							'enum' => array( 'low', 'normal', 'high', 'urgent' ),
						),
						'assignee_id' => array( 'type' => 'integer' ),
						'due_date'    => array(
							'type'        => 'string',
							'description' => 'Due date (YYYY-MM-DD).',
						),
					),
					'required'   => array( 'task_id' ),
				),
			),
			'move_task'   => array(
				'name'        => 'move_task',
				'description' => __( 'Move a task to another stage.', 'kanbanwp' ),
				'inputSchema' => array(
					'type'       => 'object',
					'properties' => array(
						'task_id'  => array(
							'type'        => 'integer',
							'description' => 'Task ID.',
						),
						'stage_id' => array(
							'type'        => 'integer',
							'description' => 'Target stage ID.',
						),
						'position' => array(
							'type'        => 'integer',
							'description' => 'Optional position within the stage.',
						),
					),
					'required'   => array( 'task_id', 'stage_id' ),
				),
			),
			'add_comment' => array(
				'name'        => 'add_comment',
				'description' => __( 'Add a comment to a task. Attribution is recorded in the activity log under the agent name; the optional author_name is logged there too.', 'kanbanwp' ),
				'inputSchema' => array(
					'type'       => 'object',
					'properties' => array(
						'task_id'     => array(
							'type'        => 'integer',
							'description' => 'Task ID.',
						),
						'content'     => array(
							'type'        => 'string',
							'description' => 'Comment text.',
						),
						'author_name' => array(
							'type'        => 'string',
							'description' => 'Display name recorded in the activity log (comments themselves are attributed to the MCP agent).',
						),
					),
					'required'   => array( 'task_id', 'content' ),
				),
			),
		);
	}

	/*
	--------------------------------------------------------------------- */
	/*
	tools/call                                                              */
	/* --------------------------------------------------------------------- */

	/**
	 * Validate and execute a tool call.
	 */
	protected static function call_tool( $request, $payload, $id, $params ) {
		$definitions = self::tool_definitions();
		$tool        = isset( $params['name'] ) ? sanitize_key( (string) $params['name'] ) : '';
		$args        = isset( $params['arguments'] ) && is_array( $params['arguments'] ) ? $params['arguments'] : array();

		if ( '' === $tool || ! isset( $definitions[ $tool ] ) ) {
			/* translators: %s: tool name sent by the client. */
			return self::error( -32602, sprintf( __( 'Invalid params: unknown tool "%s".', 'kanbanwp' ), $tool ), $id );
		}

		$missing = self::validate_required( $definitions[ $tool ]['inputSchema'], $args );
		if ( $missing ) {
			/* translators: %s: name of the missing tool argument. */
			return self::error( -32602, sprintf( __( 'Invalid params: missing required argument "%s".', 'kanbanwp' ), $missing ), $id );
		}

		$agent  = self::client_name( $request, $payload );
		$result = self::execute_tool( $tool, $args, $agent );
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			$code = ( is_array( $data ) && isset( $data['mcp_code'] ) ) ? (int) $data['mcp_code'] : -32602;
			return self::error( $code, $result->get_error_message(), $id );
		}

		// Let integrations reshape tool output.
		$result = apply_filters( 'kanbanwp_mcp_tool_result', $result, $tool, $args );
		if ( is_wp_error( $result ) ) {
			return self::error( -32603, $result->get_error_message(), $id );
		}

		self::log_tool_call( $agent, $tool, $args, $result );

		return self::success(
			$id,
			array(
				'content' => array(
					array(
						'type' => 'text',
						'text' => wp_json_encode( $result ),
					),
				),
			)
		);
	}

	/**
	 * Check required schema arguments are present.
	 *
	 * @return string Empty string when valid, otherwise the missing field name.
	 */
	protected static function validate_required( $schema, $args ) {
		if ( empty( $schema['required'] ) || ! is_array( $schema['required'] ) ) {
			return '';
		}
		foreach ( $schema['required'] as $field ) {
			if ( ! array_key_exists( $field, $args ) || '' === $args[ $field ] || null === $args[ $field ] ) {
				return $field;
			}
		}
		return '';
	}

	/**
	 * Load a board object or return a WP_Error.
	 */
	protected static function need_board( $board_id ) {
		$board = class_exists( 'KanbanWP_Board' ) ? KanbanWP_Board::get( absint( $board_id ) ) : null;
		if ( ! $board ) {
			return new WP_Error( 'kanbanwp_mcp_board', __( 'Board not found.', 'kanbanwp' ), array( 'mcp_code' => -32602 ) );
		}
		return $board;
	}

	/**
	 * Remove the public share token from a board row. The token is a
	 * credential, and tool output ends up in the agent's context and logs.
	 *
	 * @param object $board Board row (changed in place).
	 */
	protected static function strip_share_token( $board ) {
		if ( is_object( $board ) && isset( $board->settings ) && is_array( $board->settings ) ) {
			unset( $board->settings['public_token'] );
		}
	}

	/**
	 * An assignee must be a user who can view the board, as on the board
	 * screen and in the REST API.
	 *
	 * @param mixed $user_id  User ID from the tool arguments.
	 * @param int   $board_id Board ID.
	 * @return true|WP_Error
	 */
	protected static function check_assignee( $user_id, $board_id ) {
		$user_id = absint( $user_id );
		if ( ! $user_id || ! get_userdata( $user_id ) || ! KanbanWP_Capabilities::user_can_board( $user_id, (int) $board_id, 'view' ) ) {
			return new WP_Error( 'kanbanwp_mcp_assignee', __( 'The assignee must be a user who can view this board.', 'kanbanwp' ), array( 'mcp_code' => -32602 ) );
		}
		return true;
	}

	/**
	 * Load a task object or return a WP_Error.
	 */
	protected static function need_task( $task_id ) {
		$task = class_exists( 'KanbanWP_Task' ) ? KanbanWP_Task::get( absint( $task_id ) ) : null;
		if ( ! $task ) {
			return new WP_Error( 'kanbanwp_mcp_task', __( 'Task not found.', 'kanbanwp' ), array( 'mcp_code' => -32602 ) );
		}
		return $task;
	}

	/**
	 * Execute the tool logic. Returns data array or WP_Error.
	 */
	protected static function execute_tool( $tool, $args, &$agent ) {
		switch ( $tool ) {
			case 'list_boards':
				// Every active board, not just the first 100 (Board::all() default).
				$boards = class_exists( 'KanbanWP_Board' ) ? KanbanWP_Board::all( array( 'limit' => 0 ) ) : array();
				foreach ( $boards as $b ) {
					self::strip_share_token( $b );
				}
				return array( 'boards' => array_values( (array) $boards ) );

			case 'get_board':
				$board = self::need_board( isset( $args['board_id'] ) ? $args['board_id'] : 0 );
				if ( is_wp_error( $board ) ) {
					return $board;
				}
				self::strip_share_token( $board );
				$board_id = (int) $board->id;
				$stages   = class_exists( 'KanbanWP_Stage' ) ? KanbanWP_Stage::for_board( $board_id ) : array();
				$tasks    = class_exists( 'KanbanWP_Task' ) ? KanbanWP_Task::for_board( $board_id ) : array();
				return array(
					'board'  => $board,
					'stages' => array_values( (array) $stages ),
					'tasks'  => array_values( (array) $tasks ),
				);

			case 'list_tasks':
				$board = self::need_board( isset( $args['board_id'] ) ? $args['board_id'] : 0 );
				if ( is_wp_error( $board ) ) {
					return $board;
				}
				if ( ! class_exists( 'KanbanWP_Task' ) ) {
					return array( 'tasks' => array() );
				}
				$board_id   = (int) $board->id;
				$limit      = isset( $args['limit'] ) ? absint( $args['limit'] ) : 200;
				$task_query = array(
					'stage_id' => ! empty( $args['stage_id'] ) ? absint( $args['stage_id'] ) : 0,
					'orderby'  => 'board',
					'limit'    => min( max( $limit, 1 ), 500 ),
					'offset'   => isset( $args['offset'] ) ? absint( $args['offset'] ) : 0,
				);
				return array(
					'tasks' => array_values( (array) KanbanWP_Task::for_board( $board_id, $task_query ) ),
					'total' => KanbanWP_Task::count_for_board( $board_id, $task_query ),
				);

			case 'create_task':
				$board = self::need_board( isset( $args['board_id'] ) ? $args['board_id'] : 0 );
				if ( is_wp_error( $board ) ) {
					return $board;
				}
				$board_id = (int) $board->id;
				$stage_id = ! empty( $args['stage_id'] ) ? absint( $args['stage_id'] ) : 0;
				if ( $stage_id ) {
					$stage = KanbanWP_Stage::get( $stage_id );
					if ( ! $stage || (int) $stage->board_id !== $board_id ) {
						return new WP_Error( 'kanbanwp_mcp_stage', __( 'Stage not found on this board.', 'kanbanwp' ), array( 'mcp_code' => -32602 ) );
					}
				}
				if ( ! $stage_id && class_exists( 'KanbanWP_Stage' ) ) {
					$stages   = KanbanWP_Stage::for_board( $board_id );
					$first    = reset( $stages );
					$stage_id = $first ? (int) $first->id : 0;
				}
				$create = array(
					'board_id'    => $board_id,
					'stage_id'    => $stage_id,
					'title'       => sanitize_text_field( (string) $args['title'] ),
					'description' => isset( $args['description'] ) ? wp_kses_post( (string) $args['description'] ) : '',
					'created_by'  => 0, // MCP acts as the site token, not a WP user.
				);
				if ( isset( $args['priority'] ) ) {
					$create['priority'] = sanitize_key( (string) $args['priority'] );
				}
				if ( ! empty( $args['assignee_id'] ) ) {
					$check = self::check_assignee( $args['assignee_id'], $board_id );
					if ( is_wp_error( $check ) ) {
						return $check;
					}
					// Assignees are stored as an array of IDs (string-cast by the model).
					$create['assignees'] = array( absint( $args['assignee_id'] ) );
				}
				if ( ! empty( $args['due_date'] ) ) {
					$create['due_date'] = sanitize_text_field( (string) $args['due_date'] );
				}
				$new_id = KanbanWP_Task::create( $create );
				if ( is_wp_error( $new_id ) ) {
					return $new_id;
				}
				$new_id = absint( $new_id );
				if ( ! $new_id ) {
					return new WP_Error( 'kanbanwp_mcp_create', __( 'The task could not be created.', 'kanbanwp' ), array( 'mcp_code' => -32603 ) );
				}
				$task = KanbanWP_Task::get( $new_id );
				do_action( 'kanbanwp_task_created', $new_id, $task );
				foreach ( (array) $task->assignees as $auid ) {
					do_action( 'kanbanwp_task_assigned', $new_id, (int) $auid, 0 );
				}
				$stage = KanbanWP_Stage::get( (int) $task->stage_id );
				if ( $stage && class_exists( 'KanbanWP_REST_Stages' ) ) {
					KanbanWP_REST_Stages::apply_on_enter_automation( $new_id, $stage );
					$task = KanbanWP_Task::get( $new_id );
				}
				return array( 'task' => $task );

			case 'update_task':
				$task = self::need_task( isset( $args['task_id'] ) ? $args['task_id'] : 0 );
				if ( is_wp_error( $task ) ) {
					return $task;
				}
				$update = array();
				foreach ( array( 'title', 'description', 'due_date' ) as $field ) {
					if ( array_key_exists( $field, $args ) && null !== $args[ $field ] ) {
						$update[ $field ] = 'description' === $field ? wp_kses_post( (string) $args[ $field ] ) : sanitize_text_field( (string) $args[ $field ] );
					}
				}
				if ( isset( $args['priority'] ) ) {
					$update['priority'] = sanitize_key( (string) $args['priority'] );
				}
				if ( array_key_exists( 'assignee_id', $args ) ) {
					if ( absint( $args['assignee_id'] ) ) {
						$check = self::check_assignee( $args['assignee_id'], (int) $task->board_id );
						if ( is_wp_error( $check ) ) {
							return $check;
						}
					}
					$update['assignees'] = array( absint( $args['assignee_id'] ) );
				}
				if ( empty( $update ) ) {
					return new WP_Error( 'kanbanwp_mcp_empty', __( 'Nothing to update.', 'kanbanwp' ), array( 'mcp_code' => -32602 ) );
				}
				$updated = KanbanWP_Task::update( (int) $task->id, $update );
				if ( is_wp_error( $updated ) ) {
					return $updated;
				}
				$fresh = KanbanWP_Task::get( (int) $task->id );
				if ( isset( $update['assignees'] ) ) {
					foreach ( (array) $fresh->assignees as $auid ) {
						if ( ! in_array( (string) $auid, array_map( 'strval', (array) $task->assignees ), true ) ) {
							do_action( 'kanbanwp_task_assigned', (int) $task->id, (int) $auid, 0 );
						}
					}
				}
				do_action( 'kanbanwp_task_updated', (int) $task->id, $fresh, array_keys( $update ) );
				return array( 'task' => $fresh );

			case 'move_task':
				$task = self::need_task( isset( $args['task_id'] ) ? $args['task_id'] : 0 );
				if ( is_wp_error( $task ) ) {
					return $task;
				}
				$stage_id = absint( $args['stage_id'] );
				$stage    = class_exists( 'KanbanWP_Stage' ) ? KanbanWP_Stage::get( $stage_id ) : null;
				if ( ! $stage || (int) $stage->board_id !== (int) $task->board_id ) {
					return new WP_Error( 'kanbanwp_mcp_stage', __( 'Target stage not found on this task\'s board.', 'kanbanwp' ), array( 'mcp_code' => -32602 ) );
				}
				// Same path as a REST move: renumbers, logs activity, fires
				// kanbanwp_task_moved and runs stage automation.
				$fresh = KanbanWP_REST_Tasks::perform_move( (int) $task->id, $stage_id, isset( $args['position'] ) ? absint( $args['position'] ) : null );
				if ( is_wp_error( $fresh ) ) {
					return $fresh;
				}
				return array( 'task' => $fresh );

			case 'add_comment':
				$task = self::need_task( isset( $args['task_id'] ) ? $args['task_id'] : 0 );
				if ( is_wp_error( $task ) ) {
					return $task;
				}
				$comment_id = KanbanWP_Comment::create(
					array(
						'task_id' => (int) $task->id,
						'content' => wp_kses_post( (string) $args['content'] ),
						'user_id' => 0, // Attributed to the MCP agent in the activity log.
					)
				);
				if ( is_wp_error( $comment_id ) ) {
					return $comment_id;
				}
				$comment_id = absint( $comment_id );
				if ( ! $comment_id ) {
					return new WP_Error( 'kanbanwp_mcp_comment', __( 'The comment could not be added.', 'kanbanwp' ), array( 'mcp_code' => -32603 ) );
				}
				// Keep the caller's author_name for the audit log (not stored on the comment row).
				if ( ! empty( $args['author_name'] ) ) {
					$agent .= ' (' . sanitize_text_field( (string) $args['author_name'] ) . ')';
				}
				$comment = KanbanWP_Comment::get( $comment_id );
				if ( $comment ) {
					do_action( 'kanbanwp_comment_added', $comment_id, $comment );
				}
				return array( 'comment_id' => $comment_id );
		}

		return new WP_Error( 'kanbanwp_mcp_tool', __( 'Tool not implemented.', 'kanbanwp' ), array( 'mcp_code' => -32601 ) );
	}

	/**
	 * Audit-log every tool call. Agent = client name (or 'mcp').
	 */
	protected static function log_tool_call( $agent, $tool, $args, $result ) {
		if ( ! class_exists( 'KanbanWP_Activity' ) ) {
			return;
		}
		$board_id = 0;
		$task_id  = 0;
		if ( isset( $args['board_id'] ) ) {
			$board_id = absint( $args['board_id'] );
		}
		if ( isset( $args['task_id'] ) ) {
			$task_id = absint( $args['task_id'] );
		}
		if ( isset( $result['task'] ) && is_object( $result['task'] ) ) {
			$board_id = (int) $result['task']->board_id;
			$task_id  = (int) $result['task']->id;
		}
		// Tools such as add_comment only receive a task ID; the log needs its board.
		if ( ! $board_id && $task_id ) {
			$task     = KanbanWP_Task::get( $task_id );
			$board_id = $task ? (int) $task->board_id : 0;
		}
		KanbanWP_Activity::log(
			array(
				'board_id' => $board_id,
				'task_id'  => $task_id,
				'user_id'  => 0,
				'agent'    => 'mcp' === $agent || '' === $agent ? 'mcp' : 'mcp:' . $agent,
				'action'   => 'mcp.tool_call',
				'details'  => array( 'tool' => $tool ),
			)
		);
	}
}

if ( function_exists( 'add_action' ) ) {
	KanbanWP_MCP::register();
}
