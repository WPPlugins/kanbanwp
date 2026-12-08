<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * KanbanWP REST API — Comments controller.
 *
 * @package KanbanWP
 */

class KanbanWP_REST_Comments {

	/**
	 * Longest comment, in characters.
	 */
	const MAX_LENGTH = 20000;

	/**
	 * Most mentions one comment may notify.
	 */
	const MAX_MENTIONS = 50;

	public static function register_routes() {
		$ns = KanbanWP_Rest::NS;

		register_rest_route(
			$ns,
			'/tasks/(?P<task_id>\d+)/comments',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( 'KanbanWP_REST_Comments', 'list_comments' ),
					'permission_callback' => array( 'KanbanWP_REST_Comments', 'can_view_task' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( 'KanbanWP_REST_Comments', 'create_comment' ),
					'permission_callback' => array( 'KanbanWP_REST_Comments', 'can_comment_task' ),
					'args'                => array(
						'content'  => array(
							'required'  => true,
							'type'      => 'string',
							'maxLength' => self::MAX_LENGTH,
						),
						'internal' => array( 'type' => 'boolean' ),
						'mentions' => array(
							'type'     => 'array',
							'maxItems' => self::MAX_MENTIONS,
						),
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/comments/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( 'KanbanWP_REST_Comments', 'update_comment' ),
					'permission_callback' => array( 'KanbanWP_REST_Comments', 'can_moderate_comment' ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( 'KanbanWP_REST_Comments', 'delete_comment' ),
					'permission_callback' => array( 'KanbanWP_REST_Comments', 'can_moderate_comment' ),
				),
			)
		);
	}

	// Permissions -----------------------------------------------------------

	/**
	 * The task a comment route acts on (from task_id, or from the comment's id).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return stdClass|null
	 */
	protected static function task_from_request( $request ) {
		$key = isset( $request['task_id'] ) ? 'task_id' : 'id';
		if ( 'id' === $key ) {
			$comment = KanbanWP_Comment::get( absint( $request['id'] ) );
			if ( ! $comment ) {
				return null;
			}
			return KanbanWP_Task::get( (int) $comment->task_id );
		}
		return KanbanWP_Task::get( absint( $request['task_id'] ) );
	}

	public static function can_view_task( $request ) {
		if ( ! current_user_can( 'kanbanwp_access' ) ) {
			return KanbanWP_Capabilities::access_error();
		}
		$task = self::task_from_request( $request );
		if ( ! $task ) {
			return KanbanWP_Rest::error( 'kanbanwp_not_found', __( 'Task not found.', 'kanbanwp' ), 404 );
		}
		if ( ! current_user_can( 'kanbanwp_view_board', (int) $task->board_id ) ) {
			return KanbanWP_Capabilities::board_error( (int) $task->board_id );
		}
		if ( ! empty( $task->internal ) && ! current_user_can( 'kanbanwp_view_internal', (int) $task->board_id ) ) {
			return KanbanWP_Rest::error( 'kanbanwp_forbidden', __( 'You do not have permission to view this task.', 'kanbanwp' ), 403 );
		}
		return true;
	}

	public static function can_comment_task( $request ) {
		if ( ! current_user_can( 'kanbanwp_access' ) ) {
			return KanbanWP_Capabilities::access_error();
		}
		$task = self::task_from_request( $request );
		if ( ! $task ) {
			return KanbanWP_Rest::error( 'kanbanwp_not_found', __( 'Task not found.', 'kanbanwp' ), 404 );
		}
		if ( ! current_user_can( 'kanbanwp_comment_board', (int) $task->board_id ) ) {
			return KanbanWP_Capabilities::board_error( (int) $task->board_id );
		}
		if ( ! empty( $task->internal ) && ! current_user_can( 'kanbanwp_view_internal', (int) $task->board_id ) ) {
			return KanbanWP_Rest::error( 'kanbanwp_forbidden', __( 'You do not have permission to comment on this task.', 'kanbanwp' ), 403 );
		}
		return true;
	}

	/**
	 * Anyone with manage on the board, or the comment's author while they
	 * still have comment rights on the board (and internal access for
	 * internal comments or tasks).
	 */
	public static function can_moderate_comment( $request ) {
		if ( ! current_user_can( 'kanbanwp_access' ) ) {
			return KanbanWP_Capabilities::access_error();
		}
		$comment = KanbanWP_Comment::get( absint( $request['id'] ) );
		if ( ! $comment ) {
			return KanbanWP_Rest::error( 'kanbanwp_not_found', __( 'Comment not found.', 'kanbanwp' ), 404 );
		}
		$task = KanbanWP_Task::get( (int) $comment->task_id );
		if ( ! $task ) {
			return KanbanWP_Rest::error( 'kanbanwp_not_found', __( 'Task not found.', 'kanbanwp' ), 404 );
		}
		$board_id = (int) $task->board_id;
		if ( current_user_can( 'kanbanwp_manage_board', $board_id ) ) {
			return true;
		}
		$author_id = isset( $comment->user_id ) ? absint( $comment->user_id ) : ( isset( $comment->author_id ) ? absint( $comment->author_id ) : 0 );
		if ( ! $author_id || get_current_user_id() !== $author_id ) {
			return KanbanWP_Capabilities::board_error( $board_id );
		}
		if ( ! current_user_can( 'kanbanwp_comment_board', $board_id ) ) {
			return KanbanWP_Capabilities::board_error( $board_id );
		}
		if ( ( ! empty( $comment->internal ) || ! empty( $task->internal ) ) && ! current_user_can( 'kanbanwp_view_internal', $board_id ) ) {
			return KanbanWP_Rest::error( 'kanbanwp_forbidden', __( 'You do not have permission to change this comment.', 'kanbanwp' ), 403 );
		}
		return true;
	}

	// Handlers --------------------------------------------------------------

	public static function list_comments( $request ) {
		$task_id = absint( $request['task_id'] );
		$task    = KanbanWP_Task::get( $task_id );
		if ( ! $task ) {
			return KanbanWP_Rest::error( 'kanbanwp_not_found', __( 'Task not found.', 'kanbanwp' ), 404 );
		}
		$can_view_internal = current_user_can( 'kanbanwp_view_internal', (int) $task->board_id );
		$out               = array();
		foreach ( (array) KanbanWP_Comment::for_task( $task_id ) as $c ) {
			if ( ! empty( $c->internal ) && ! $can_view_internal ) {
				continue;
			}
			$out[] = KanbanWP_Rest::prepare_comment( $c );
		}
		return new WP_REST_Response( $out, 200 );
	}

	public static function create_comment( $request ) {
		$task_id = absint( $request['task_id'] );
		$task    = KanbanWP_Task::get( $task_id );
		if ( ! $task ) {
			return KanbanWP_Rest::error( 'kanbanwp_not_found', __( 'Task not found.', 'kanbanwp' ), 404 );
		}
		$content = wp_kses_post( trim( (string) $request->get_param( 'content' ) ) );
		if ( '' === $content ) {
			return KanbanWP_Rest::error( 'kanbanwp_bad_request', __( 'Comment content is required.', 'kanbanwp' ), 400 );
		}

		$board_id = (int) $task->board_id;
		$me       = KanbanWP_Rest::me();

		// Internal comments require internal visibility.
		$internal = $request->get_param( 'internal' ) ? 1 : 0;
		if ( $internal && ! current_user_can( 'kanbanwp_view_internal', $board_id ) ) {
			$internal = 0;
		}

		// Mentions: the mentions param plus @[id] tokens in the content. Keep
		// only real users who can view the board (and, for internal comments
		// and tasks, see internal items). Stored as string IDs.
		$candidates = KanbanWP_Rest::id_list( $request->get_param( 'mentions' ) );
		if ( preg_match_all( '/@\[(\d+)\]/', $content, $m ) ) {
			foreach ( $m[1] as $uid ) {
				$candidates[] = absint( $uid );
			}
		}
		$needs_internal = $internal || ! empty( $task->internal );
		$mentions       = array();
		// Each mention costs a user lookup; only the first few count.
		foreach ( array_slice( array_unique( $candidates ), 0, self::MAX_MENTIONS ) as $uid ) {
			$uid = absint( $uid );
			if ( ! $uid || $uid === (int) $me || KanbanWP_Rest::id_in( $uid, $mentions ) ) {
				continue;
			}
			if ( ! get_userdata( $uid ) ) {
				continue;
			}
			if ( ! KanbanWP_Capabilities::user_can_board( $uid, $board_id, 'view' ) ) {
				continue;
			}
			if ( $needs_internal && ! KanbanWP_Capabilities::can_view_internal( $uid, $board_id ) ) {
				continue;
			}
			$mentions[] = (string) $uid;
		}

		$result = KanbanWP_Comment::create(
			array(
				'task_id'  => $task_id,
				'user_id'  => $me,
				'content'  => $content,
				'internal' => $internal,
				'mentions' => wp_json_encode( array_values( $mentions ) ),
			)
		);
		if ( is_wp_error( $result ) ) {
			return KanbanWP_Rest::error( 'kanbanwp_create_failed', $result->get_error_message(), 500 );
		}
		$comment = KanbanWP_Comment::get( (int) $result );
		if ( ! $comment ) {
			return KanbanWP_Rest::error( 'kanbanwp_create_failed', __( 'Could not create comment.', 'kanbanwp' ), 500 );
		}

		KanbanWP_Rest::log_activity(
			$board_id,
			'comment.added',
			$task_id,
			array(
				'comment_id' => (int) $comment->id,
				'internal'   => (bool) $internal,
			)
		);
		do_action( 'kanbanwp_comment_added', (int) $comment->id, $comment );

		$response = new WP_REST_Response( KanbanWP_Rest::prepare_comment( $comment ), 201 );
		return $response;
	}

	public static function update_comment( $request ) {
		$comment_id = absint( $request['id'] );
		$comment    = KanbanWP_Comment::get( $comment_id );
		if ( ! $comment ) {
			return KanbanWP_Rest::error( 'kanbanwp_not_found', __( 'Comment not found.', 'kanbanwp' ), 404 );
		}
		$content = $request->get_param( 'content' );
		if ( null === $content ) {
			return KanbanWP_Rest::error( 'kanbanwp_bad_request', __( 'Nothing to update.', 'kanbanwp' ), 400 );
		}
		if ( mb_strlen( (string) $content ) > self::MAX_LENGTH ) {
			/* translators: %d: maximum number of characters. */
			return KanbanWP_Rest::error( 'kanbanwp_bad_request', sprintf( __( 'A comment can be at most %d characters long.', 'kanbanwp' ), self::MAX_LENGTH ), 400 );
		}
		$content = wp_kses_post( trim( (string) $content ) );
		if ( '' === $content ) {
			return KanbanWP_Rest::error( 'kanbanwp_bad_request', __( 'Comment content cannot be empty.', 'kanbanwp' ), 400 );
		}
		KanbanWP_Comment::update( $comment_id, array( 'content' => $content ) );
		$task = KanbanWP_Task::get( (int) $comment->task_id );
		KanbanWP_Rest::log_activity(
			$task ? (int) $task->board_id : 0,
			'comment.updated',
			(int) $comment->task_id,
			array(
				'comment_id' => $comment_id,
				'internal'   => ! empty( $comment->internal ),
			)
		);
		$comment = KanbanWP_Comment::get( $comment_id );
		return new WP_REST_Response( KanbanWP_Rest::prepare_comment( $comment ), 200 );
	}

	public static function delete_comment( $request ) {
		$comment_id = absint( $request['id'] );
		$comment    = KanbanWP_Comment::get( $comment_id );
		if ( ! $comment ) {
			return KanbanWP_Rest::error( 'kanbanwp_not_found', __( 'Comment not found.', 'kanbanwp' ), 404 );
		}
		KanbanWP_Comment::delete( $comment_id );
		$task = KanbanWP_Task::get( (int) $comment->task_id );
		KanbanWP_Rest::log_activity(
			$task ? (int) $task->board_id : 0,
			'comment.deleted',
			(int) $comment->task_id,
			array(
				'comment_id' => $comment_id,
				'internal'   => ! empty( $comment->internal ),
			)
		);
		return new WP_REST_Response(
			array(
				'deleted' => true,
				'id'      => $comment_id,
			),
			200
		);
	}
}

add_action( 'rest_api_init', array( 'KanbanWP_REST_Comments', 'register_routes' ) );
