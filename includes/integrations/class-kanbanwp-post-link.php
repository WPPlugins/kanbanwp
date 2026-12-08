<?php
/**
 * KanbanWP — Post ↔ Task linking.
 *
 * Links WordPress posts (any post type) to KanbanWP tasks in both directions:
 *
 *  - REST endpoints to link / unlink / create a draft post from a task,
 *    and to look up the link from either side.
 *  - Two-way Stage ↔ post_status sync driven by the board settings key
 *    'stage_post_sync' (an array of stage_id => post_status). Moving a task
 *    updates the linked post's status; changing the post's status moves the
 *    task. Loops are guarded with a static flag.
 *  - Block editor sidebar (assets/js/kanbanwp-sidebar.js) showing the linked
 *    task for the current post, with "create task from post" and "open board".
 *  - An "Import Drafts" admin tool that turns draft/pending posts into tasks.
 *
 * Link storage: the task's 'post_id' column and the post meta key
 * '_kanbanwp_task_id'. A link counts only when both sides agree (see
 * linked_task_id()), so meta left on a post the user could not edit when its
 * task was deleted or relinked never acts as a link.
 *
 * Conventions (verified against workstream A): models return OBJECTS
 * ($task->id, $board->name, $stage->name); task assignees/labels/watchers are
 * JSON arrays of STRING IDs; activity action keys use underscores.
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class KanbanWP_Post_Link {

	/**
	 * Guard flag preventing stage<->post_status sync loops.
	 *
	 * @var bool
	 */
	protected static $syncing = false;

	/**
	 * Whether a post type can be linked to tasks.
	 *
	 * Only types WordPress shows an admin screen for. Internal types such as
	 * privacy requests (user_request), revisions or changesets have their
	 * own permission rules, which edit_post alone does not cover.
	 *
	 * @param string $post_type Post type.
	 * @return bool
	 */
	public static function linkable_type( $post_type ) {
		$pto = get_post_type_object( (string) $post_type );
		$ok  = $pto && ! empty( $pto->show_ui ) && 0 !== strpos( $pto->name, 'wp_' )
			&& ! in_array( $pto->name, array( 'user_request', 'revision', 'customize_changeset', 'oembed_cache', 'nav_menu_item', 'custom_css' ), true );
		/**
		 * Filters whether tasks may link to posts of this type.
		 *
		 * @param bool   $ok        Whether the type is linkable.
		 * @param string $post_type Post type.
		 */
		return (bool) apply_filters( 'kanbanwp_linkable_post_type', $ok, (string) $post_type );
	}

	/**
	 * Whether a board stage may set a post to this status.
	 *
	 * Internal statuses (auto-draft, inherit, the request-* statuses of
	 * privacy requests) are left out; trash stays allowed.
	 *
	 * @param string $status Post status.
	 * @return bool
	 */
	public static function syncable_status( $status ) {
		$obj = get_post_status_object( (string) $status );
		return $obj && ( 'trash' === $obj->name || empty( $obj->internal ) );
	}

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'kanbanwp_task_moved', array( __CLASS__, 'sync_stage_to_post' ), 10, 4 );
		add_action( 'transition_post_status', array( __CLASS__, 'sync_post_to_stage' ), 10, 3 );
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'enqueue_sidebar' ) );
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_post_kanbanwp_import_draft', array( __CLASS__, 'handle_import_draft' ) );
	}

	/**
	 * Register REST routes.
	 */
	public static function register_routes() {
		register_rest_route(
			'kanbanwp/v1',
			'/tasks/(?P<id>\d+)/link-post',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_link_post' ),
				'permission_callback' => array( __CLASS__, 'check_task_edit' ),
				'args'                => array(
					'post_id' => array(
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
		register_rest_route(
			'kanbanwp/v1',
			'/tasks/(?P<id>\d+)/unlink-post',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_unlink_post' ),
				'permission_callback' => array( __CLASS__, 'check_task_edit' ),
			)
		);
		register_rest_route(
			'kanbanwp/v1',
			'/tasks/(?P<id>\d+)/create-draft',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_create_draft' ),
				'permission_callback' => array( __CLASS__, 'check_task_edit' ),
				'args'                => array(
					'post_type'  => array(
						'type'              => 'string',
						'default'           => 'post',
						'sanitize_callback' => 'sanitize_key',
					),
					'post_title' => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
		register_rest_route(
			'kanbanwp/v1',
			'/tasks/(?P<id>\d+)/post',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_get_post' ),
				'permission_callback' => array( __CLASS__, 'check_task_view' ),
			)
		);
		register_rest_route(
			'kanbanwp/v1',
			'/post/(?P<id>\d+)/task',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_get_task_for_post' ),
				'permission_callback' => array( __CLASS__, 'check_post_task' ),
			)
		);
		register_rest_route(
			'kanbanwp/v1',
			'/post/(?P<id>\d+)/create-task',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_create_task_for_post' ),
				'permission_callback' => array( __CLASS__, 'check_post_task' ),
				'args'                => array(
					'board_id' => array(
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
					'stage_id' => array(
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
					'title'    => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
	}

	/**
	 * Permission: current user can edit the task's board.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function check_task_edit( $request ) {
		if ( ! current_user_can( 'kanbanwp_access' ) ) {
			return KanbanWP_Capabilities::access_error();
		}
		$task = self::get_task_or_error( (int) $request['id'] );
		if ( is_wp_error( $task ) ) {
			return $task;
		}
		if ( ! current_user_can( 'kanbanwp_edit_board', (int) $task->board_id ) ) {
			return KanbanWP_Capabilities::board_error( (int) $task->board_id );
		}
		return self::guard_internal( $task );
	}

	/**
	 * Permission: current user can view the task's board and, for an internal
	 * task, can view internal content on that board (clients and viewers cannot).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function check_task_view( $request ) {
		if ( ! current_user_can( 'kanbanwp_access' ) ) {
			return KanbanWP_Capabilities::access_error();
		}
		$task = self::get_task_or_error( (int) $request['id'] );
		if ( is_wp_error( $task ) ) {
			return $task;
		}
		if ( ! current_user_can( 'kanbanwp_view_board', (int) $task->board_id ) ) {
			return KanbanWP_Capabilities::board_error( (int) $task->board_id );
		}
		return self::guard_internal( $task );
	}

	/**
	 * Refuse internal tasks to users who cannot view internal content on the
	 * task's board.
	 *
	 * @param object $task Task row.
	 * @return true|WP_Error
	 */
	protected static function guard_internal( $task ) {
		if ( self::is_hidden_internal( $task ) ) {
			return new WP_Error( 'kanbanwp_forbidden', __( 'You do not have permission to view this task.', 'kanbanwp' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * Whether a task is internal and the current user may not see it.
	 *
	 * @param object $task Task row.
	 * @return bool
	 */
	protected static function is_hidden_internal( $task ) {
		$task = kanbanwp_d_obj( $task );
		return ! empty( $task->internal ) && ! current_user_can( 'kanbanwp_view_internal', (int) $task->board_id );
	}

	/**
	 * Permission for post-side routes: user must be able to edit the post and,
	 * when a board is targeted, have edit rights on that board.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function check_post_task( $request ) {
		if ( ! current_user_can( 'kanbanwp_access' ) ) {
			return KanbanWP_Capabilities::access_error();
		}
		$post = get_post( (int) $request['id'] );
		if ( ! $post ) {
			return new WP_Error( 'kanbanwp_post_not_found', __( 'Post not found.', 'kanbanwp' ), array( 'status' => 404 ) );
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) || ! self::linkable_type( $post->post_type ) ) {
			return new WP_Error( 'kanbanwp_forbidden', __( 'You cannot edit this post.', 'kanbanwp' ), array( 'status' => 403 ) );
		}
		$board_id = (int) $request->get_param( 'board_id' );
		if ( $board_id ) {
			if ( current_user_can( 'kanbanwp_edit_board', $board_id ) ) {
				return true;
			}
			return KanbanWP_Capabilities::board_error( $board_id );
		}
		return true;
	}

	/**
	 * Fetch a task object or return a WP_Error.
	 *
	 * @param int $task_id Task ID.
	 * @return object|WP_Error
	 */
	protected static function get_task_or_error( $task_id ) {
		if ( ! is_callable( array( 'KanbanWP_Task', 'get' ) ) ) {
			return new WP_Error( 'kanbanwp_unavailable', __( 'Tasks are unavailable.', 'kanbanwp' ), array( 'status' => 500 ) );
		}
		$task = KanbanWP_Task::get( (int) $task_id );
		if ( ! $task ) {
			return new WP_Error( 'kanbanwp_task_not_found', __( 'Task not found.', 'kanbanwp' ), array( 'status' => 404 ) );
		}
		return $task;
	}

	/**
	 * Board link for the editor sidebar's "Open board" button. Empty when the
	 * current user can't open the wp-admin board (no kanbanwp_manage) and no
	 * 'kanbanwp_board_url_for_user' filter gives a front-end page.
	 *
	 * @param int $board_id Board ID.
	 * @param int $task_id  Task ID.
	 * @return string
	 */
	protected static function board_url( $board_id, $task_id ) {
		return KanbanWP_Notifications::board_url_for_user( (int) $board_id, (int) $task_id, get_current_user_id(), '' );
	}

	/**
	 * POST /tasks/{id}/link-post
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_link_post( $request ) {
		$task_id = (int) $request['id'];
		$task    = kanbanwp_d_obj( KanbanWP_Task::get( $task_id ) );
		$post_id = absint( $request['post_id'] );
		$post    = get_post( $post_id );
		if ( ! $post ) {
			return new WP_Error( 'kanbanwp_post_not_found', __( 'Post not found.', 'kanbanwp' ), array( 'status' => 404 ) );
		}
		// Linking writes post meta and lets board moves change the post's status.
		if ( ! current_user_can( 'edit_post', $post_id ) || ! self::linkable_type( $post->post_type ) ) {
			return new WP_Error( 'kanbanwp_forbidden', __( 'You cannot edit this post.', 'kanbanwp' ), array( 'status' => 403 ) );
		}
		$check = self::check_link_change( $task_id, $post_id );
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		self::set_link( $task_id, $post_id );
		self::log_activity( (int) $task->board_id, $task_id, 'task_linked_post', array( 'post_id' => $post_id ) );

		return rest_ensure_response(
			array(
				'task_id'   => $task_id,
				'post_id'   => $post_id,
				'edit_link' => get_edit_post_link( $post_id, '' ),
				'permalink' => get_permalink( $post_id ),
			)
		);
	}

	/**
	 * POST /tasks/{id}/unlink-post
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_unlink_post( $request ) {
		$task_id = (int) $request['id'];
		$task    = kanbanwp_d_obj( KanbanWP_Task::get( $task_id ) );
		// Unlinking deletes post meta, so the user must be able to edit the post.
		$check = self::check_link_change( $task_id, 0 );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		self::set_link( $task_id, 0 );
		self::log_activity( (int) $task->board_id, $task_id, 'task_unlinked_post', array() );
		return rest_ensure_response(
			array(
				'task_id'  => $task_id,
				'unlinked' => true,
			)
		);
	}

	/**
	 * POST /tasks/{id}/create-draft — creates a draft post linked to the task.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_create_draft( $request ) {
		$task_id   = (int) $request['id'];
		$task      = kanbanwp_d_obj( KanbanWP_Task::get( $task_id ) );
		$post_type = sanitize_key( $request->get_param( 'post_type' ) );
		if ( ! $post_type ) {
			$post_type = 'post';
		}
		if ( ! post_type_exists( $post_type ) || ! self::linkable_type( $post_type ) ) {
			return new WP_Error( 'kanbanwp_bad_post_type', __( 'Invalid post type.', 'kanbanwp' ), array( 'status' => 400 ) );
		}
		$pto = get_post_type_object( $post_type );
		if ( ! current_user_can( $pto->cap->create_posts ) ) {
			return new WP_Error( 'kanbanwp_forbidden', __( 'You cannot create this post type.', 'kanbanwp' ), array( 'status' => 403 ) );
		}
		$title = sanitize_text_field( (string) $request->get_param( 'post_title' ) );
		if ( '' === $title ) {
			$title = isset( $task->title ) ? $task->title : __( 'Untitled', 'kanbanwp' );
		}

		// Reuse an existing linked post instead of duplicating.
		$existing = self::get_task_post_id( $task_id, $task );
		if ( $existing && get_post( $existing ) ) {
			return rest_ensure_response( self::post_info( $existing, $task_id ) );
		}

		$post_id = wp_insert_post(
			array(
				'post_title'   => $title,
				'post_type'    => $post_type,
				'post_status'  => 'draft',
				'post_author'  => get_current_user_id(),
				'post_content' => isset( $task->description ) ? $task->description : '',
			),
			true
		);
		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}
		self::set_link( $task_id, $post_id );
		self::log_activity( (int) $task->board_id, $task_id, 'task_created_draft', array( 'post_id' => $post_id ) );

		return rest_ensure_response( self::post_info( $post_id, $task_id ) );
	}

	/**
	 * GET /tasks/{id}/post — linked post info.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function rest_get_post( $request ) {
		$task_id = (int) $request['id'];
		$task    = kanbanwp_d_obj( KanbanWP_Task::get( $task_id ) );
		$post_id = self::get_task_post_id( $task_id, $task );
		if ( ! $post_id || ! get_post( $post_id ) ) {
			return rest_ensure_response(
				array(
					'task_id' => $task_id,
					'linked'  => false,
					'post_id' => 0,
				)
			);
		}
		$info           = self::post_info( $post_id, $task_id );
		$info['linked'] = true;
		return rest_ensure_response( $info );
	}

	/**
	 * GET /post/{id}/task — task linked to a post (for the editor sidebar).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function rest_get_task_for_post( $request ) {
		$post_id = (int) $request['id'];
		$task_id = self::linked_task_id( $post_id );
		if ( ! $task_id ) {
			// Clear a stale link. check_post_task() made sure the user can edit the post.
			delete_post_meta( $post_id, '_kanbanwp_task_id' );
			return rest_ensure_response(
				array(
					'post_id' => $post_id,
					'linked'  => false,
					'task_id' => 0,
				)
			);
		}
		$task = kanbanwp_d_obj( KanbanWP_Task::get( $task_id ) );
		if ( ! KanbanWP_Capabilities::user_can_board( get_current_user_id(), (int) $task->board_id, 'view' ) || self::is_hidden_internal( $task ) ) {
			return rest_ensure_response(
				array(
					'post_id' => $post_id,
					'linked'  => false,
					'task_id' => 0,
				)
			);
		}
		return rest_ensure_response(
			array(
				'post_id'   => $post_id,
				'linked'    => true,
				'task_id'   => $task_id,
				'title'     => isset( $task->title ) ? $task->title : '',
				'board_id'  => (int) $task->board_id,
				'board_url' => self::board_url( (int) $task->board_id, $task_id ),
			)
		);
	}

	/**
	 * POST /post/{id}/create-task — create a task from a post and link it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_create_task_for_post( $request ) {
		$post_id  = (int) $request['id'];
		$post     = get_post( $post_id );
		$board_id = absint( $request->get_param( 'board_id' ) );
		if ( ! $board_id || ! is_callable( array( 'KanbanWP_Board', 'get' ) ) || ! KanbanWP_Board::get( $board_id ) ) {
			return new WP_Error( 'kanbanwp_bad_board', __( 'Invalid board.', 'kanbanwp' ), array( 'status' => 400 ) );
		}
		if ( self::linked_task_id( $post_id ) ) {
			return new WP_Error( 'kanbanwp_already_linked', __( 'This post is already linked to a task.', 'kanbanwp' ), array( 'status' => 409 ) );
		}
		$stage_id = absint( $request->get_param( 'stage_id' ) );
		if ( ! $stage_id ) {
			$stage_id = self::first_stage_id( $board_id );
		}
		if ( ! $stage_id ) {
			return new WP_Error( 'kanbanwp_no_stage', __( 'Board has no stages.', 'kanbanwp' ), array( 'status' => 400 ) );
		}
		$title = sanitize_text_field( (string) $request->get_param( 'title' ) );
		if ( '' === $title ) {
			$title = $post->post_title;
		}
		$result = KanbanWP_Task::create(
			array(
				'board_id'    => $board_id,
				'stage_id'    => $stage_id,
				'title'       => $title,
				'description' => has_excerpt( $post_id ) ? get_the_excerpt( $post ) : wp_trim_words( wp_strip_all_tags( $post->post_content ), 55 ),
				'created_by'  => get_current_user_id(),
			)
		);
		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => 500 ) );
			return $result;
		}
		$task_id = (int) $result;
		self::set_link( $task_id, $post_id );
		self::log_activity( $board_id, $task_id, 'task_created_from_post', array( 'post_id' => $post_id ) );
		// Same event as a task made on the board: notifications, Slack/Discord, webhooks.
		do_action( 'kanbanwp_task_created', $task_id, KanbanWP_Task::get( $task_id ) );
		return rest_ensure_response(
			array(
				'task_id'   => $task_id,
				'post_id'   => $post_id,
				'board_id'  => $board_id,
				'board_url' => self::board_url( $board_id, $task_id ),
			)
		);
	}

	/**
	 * Task a post is linked to: the post's _kanbanwp_task_id meta, but only
	 * when that task exists and its post_id points back at the post. Meta
	 * left behind by a deleted or relinked task (or a reused task ID) is not
	 * a link.
	 *
	 * @param int $post_id Post ID.
	 * @return int Task ID, or 0.
	 */
	public static function linked_task_id( $post_id ) {
		$post_id = (int) $post_id;
		$task_id = $post_id ? (int) get_post_meta( $post_id, '_kanbanwp_task_id', true ) : 0;
		if ( ! $task_id ) {
			return 0;
		}
		$task = kanbanwp_d_obj( KanbanWP_Task::get( $task_id ) );
		return ( ! empty( $task->id ) && isset( $task->post_id ) && (int) $task->post_id === $post_id ) ? $task_id : 0;
	}

	/**
	 * IDs of posts whose _kanbanwp_task_id meta names a task, of any post
	 * type and status.
	 *
	 * @param int $task_id Task ID.
	 * @return int[]
	 */
	public static function meta_post_ids( $task_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reverse lookup by meta value; get_posts( 'any' ) skips non-public types and trash.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT post_id FROM %i WHERE meta_key = %s AND meta_value = %s',
				$wpdb->postmeta,
				'_kanbanwp_task_id',
				(string) (int) $task_id
			)
		);
		return array_values( array_unique( array_map( 'intval', $ids ) ) );
	}

	/**
	 * Check that the current user may change a task's post link.
	 *
	 * Changing the link deletes the _kanbanwp_task_id meta of the post linked
	 * now and writes it on the new post, so the user must be able to edit both.
	 * A post that is already linked to a different task is refused, so a link
	 * is never taken from a task the user may not be able to edit.
	 *
	 * @param int $task_id     Task ID (0 for a task not created yet).
	 * @param int $new_post_id Post to link, or 0 to unlink.
	 * @return true|WP_Error
	 */
	public static function check_link_change( $task_id, $new_post_id ) {
		$task_id     = (int) $task_id;
		$new_post_id = (int) $new_post_id;
		$task        = $task_id ? kanbanwp_d_obj( KanbanWP_Task::get( $task_id ) ) : null;
		$old_post_id = ! empty( $task->post_id ) ? (int) $task->post_id : 0;
		if ( $old_post_id && $old_post_id !== $new_post_id && get_post( $old_post_id ) && ! current_user_can( 'edit_post', $old_post_id ) ) {
			return new WP_Error( 'kanbanwp_forbidden', __( 'You cannot edit the post this task is linked to, so you cannot change the link.', 'kanbanwp' ), array( 'status' => 403 ) );
		}
		if ( $new_post_id ) {
			if ( ! current_user_can( 'edit_post', $new_post_id ) || ! self::linkable_type( get_post_type( $new_post_id ) ) ) {
				return new WP_Error( 'kanbanwp_forbidden', __( 'You cannot edit this post.', 'kanbanwp' ), array( 'status' => 403 ) );
			}
			$other = self::linked_task_id( $new_post_id );
			if ( $other && $other !== $task_id ) {
				return new WP_Error( 'kanbanwp_already_linked', __( 'This post is already linked to another task. Unlink it there first.', 'kanbanwp' ), array( 'status' => 409 ) );
			}
		}
		return true;
	}

	/**
	 * Link a task to a post (or unlink it with 0), writing both sides.
	 *
	 * Callers check rights first with check_link_change().
	 *
	 * @param int $task_id Task ID.
	 * @param int $post_id Post ID, or 0 to unlink.
	 */
	public static function set_link( $task_id, $post_id ) {
		$task_id = (int) $task_id;
		$post_id = (int) $post_id;
		self::unlink_task_posts( $task_id );
		if ( $post_id ) {
			update_post_meta( $post_id, '_kanbanwp_task_id', $task_id );
		}
		$task = kanbanwp_d_obj( KanbanWP_Task::get( $task_id ) );
		if ( ! empty( $task->id ) && ( isset( $task->post_id ) ? (int) $task->post_id : 0 ) !== $post_id ) {
			KanbanWP_Task::update( $task_id, array( 'post_id' => $post_id ) );
		}
	}

	/**
	 * Remove a task's _kanbanwp_task_id meta from the posts that carry it.
	 *
	 * A logged-in user only changes posts they can edit. Meta left on other
	 * posts is not a link any more (see linked_task_id()). Without a user
	 * (cron, WP-CLI, MCP token requests) every post is cleared.
	 *
	 * @param int $task_id Task ID.
	 */
	public static function unlink_task_posts( $task_id ) {
		$user_id = get_current_user_id();
		foreach ( self::meta_post_ids( $task_id ) as $pid ) {
			if ( ! $user_id || current_user_can( 'edit_post', $pid ) ) {
				delete_post_meta( $pid, '_kanbanwp_task_id', (string) (int) $task_id );
			}
		}
	}

	/**
	 * Resolve the post ID linked to a task.
	 *
	 * @param int         $task_id Task ID.
	 * @param object|null $task    Task object (optional).
	 * @return int Post ID or 0.
	 */
	public static function get_task_post_id( $task_id, $task = null ) {
		$task = $task ? kanbanwp_d_obj( $task ) : kanbanwp_d_obj( KanbanWP_Task::get( (int) $task_id ) );
		return ! empty( $task->post_id ) ? (int) $task->post_id : 0;
	}

	/**
	 * Shape for linked-post info responses.
	 *
	 * @param int $post_id Post ID.
	 * @param int $task_id Task ID.
	 * @return array
	 */
	protected static function post_info( $post_id, $task_id ) {
		$post = get_post( $post_id );
		// Board access does not grant access to the post: only show what the
		// current user may read (title, status, permalink) or edit (links).
		$can_read = $post && current_user_can( 'read_post', $post_id );
		$can_edit = $post && current_user_can( 'edit_post', $post_id );
		return array(
			'task_id'   => (int) $task_id,
			'post_id'   => (int) $post_id,
			'title'     => $can_read ? $post->post_title : '',
			'status'    => $can_read ? $post->post_status : '',
			'post_type' => $can_read ? $post->post_type : '',
			'edit_link' => $can_edit ? get_edit_post_link( $post_id, '' ) : '',
			'permalink' => $can_read ? get_permalink( $post_id ) : '',
			'preview'   => $can_edit ? get_preview_post_link( $post_id ) : '',
		);
	}

	/**
	 * First stage ID of a board (by position).
	 *
	 * @param int $board_id Board ID.
	 * @return int
	 */
	protected static function first_stage_id( $board_id ) {
		if ( ! is_callable( array( 'KanbanWP_Stage', 'for_board' ) ) ) {
			return 0;
		}
		$stages = KanbanWP_Stage::for_board( (int) $board_id );
		if ( ! $stages ) {
			return 0;
		}
		$first = kanbanwp_d_obj( $stages[0] );
		return (int) $first->id;
	}

	/**
	 * Log an activity entry (best-effort). Action keys use underscores.
	 *
	 * @param int    $board_id Board ID.
	 * @param int    $task_id  Task ID.
	 * @param string $action   Action key, e.g. 'task_linked_post'.
	 * @param array  $details  Extra details.
	 */
	protected static function log_activity( $board_id, $task_id, $action, $details = array() ) {
		if ( is_callable( array( 'KanbanWP_Activity', 'log' ) ) ) {
			KanbanWP_Activity::log(
				array(
					'action'   => sanitize_key( $action ),
					'board_id' => (int) $board_id,
					'task_id'  => (int) $task_id,
					'user_id'  => get_current_user_id(),
					'details'  => $details,
				)
			);
		}
	}

	/*
	--------------------------------------------------------------------- */
	/*
	Stage <-> post_status sync                                            */
	/* --------------------------------------------------------------------- */

	/**
	 * On kanbanwp_task_moved: push the mapped post_status to the linked post.
	 *
	 * @param int   $task_id      Task ID.
	 * @param mixed $task         Task object (or array).
	 * @param int   $old_stage_id Old stage ID.
	 * @param int   $new_stage_id New stage ID.
	 */
	public static function sync_stage_to_post( $task_id, $task, $old_stage_id, $new_stage_id ) {
		if ( self::$syncing ) {
			return;
		}
		$task = kanbanwp_d_obj( $task );
		if ( empty( $task->board_id ) ) {
			return;
		}
		$post_id = self::get_task_post_id( (int) $task_id, $task );
		if ( ! $post_id || ! get_post( $post_id ) ) {
			return;
		}
		// WooCommerce order tasks keep the order ID; never change an order's status.
		if ( 0 === strpos( (string) get_post_type( $post_id ), 'shop_order' ) ) {
			return;
		}
		$map = self::stage_sync_map( (int) $task->board_id );
		$key = (int) $new_stage_id;
		if ( ! isset( $map[ $key ] ) && ! isset( $map[ (string) $key ] ) ) {
			return;
		}
		$status = isset( $map[ $key ] ) ? $map[ $key ] : $map[ (string) $key ];
		$status = sanitize_key( $status );
		if ( '' === $status || get_post_status( $post_id ) === $status || ! self::syncable_status( $status ) ) {
			return;
		}
		if ( ! self::user_can_set_status( $post_id, $status ) ) {
			return;
		}
		self::$syncing = true;
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => $status,
			)
		);
		self::$syncing = false;
	}

	/**
	 * Whether the acting user may give a post this status. Without a logged-in
	 * user (cron, MCP token requests) the post is never changed.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $status  Target post status.
	 * @return bool
	 */
	protected static function user_can_set_status( $post_id, $status ) {
		if ( ! get_current_user_id() || ! current_user_can( 'edit_post', $post_id ) || ! self::linkable_type( get_post_type( $post_id ) ) ) {
			return false;
		}
		if ( 'trash' === $status ) {
			return current_user_can( 'delete_post', $post_id );
		}
		if ( in_array( $status, array( 'publish', 'private', 'future' ), true ) ) {
			$pto = get_post_type_object( get_post_type( $post_id ) );
			return $pto && current_user_can( $pto->cap->publish_posts );
		}
		return true;
	}

	/**
	 * On transition_post_status: move the linked task to the mapped stage.
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Old status.
	 * @param WP_Post $post       Post object.
	 */
	public static function sync_post_to_stage( $new_status, $old_status, $post ) {
		if ( self::$syncing ) {
			return;
		}
		if ( ! ( $post instanceof WP_Post ) ) {
			return;
		}
		if ( in_array( $post->post_type, array( 'revision', 'attachment' ), true ) ) {
			return;
		}
		if ( $new_status === $old_status ) {
			return;
		}
		$task_id = self::linked_task_id( $post->ID );
		if ( ! $task_id ) {
			return;
		}
		$task = kanbanwp_d_obj( KanbanWP_Task::get( $task_id ) );
		if ( empty( $task->board_id ) ) {
			return;
		}
		$map      = self::stage_sync_map( (int) $task->board_id );
		$stage_id = 0;
		foreach ( $map as $sid => $status ) {
			if ( sanitize_key( $status ) === $new_status ) {
				$stage_id = (int) $sid;
				break;
			}
		}
		if ( ! $stage_id || (int) $task->stage_id === $stage_id ) {
			return;
		}
		// Moving the task changes the board (stage automation, notifications,
		// webhooks), so a logged-in user needs edit rights on that board too.
		// Cron (scheduled posts) can run inside a visitor's request, so it is
		// not checked against that visitor.
		$user_id = wp_doing_cron() ? 0 : get_current_user_id();
		if ( $user_id && ! KanbanWP_Capabilities::user_can_board( $user_id, (int) $task->board_id, 'edit' ) ) {
			return;
		}
		self::$syncing = true;
		// Same path as a board move: renumbering, activity, kanbanwp_task_moved and stage automation.
		KanbanWP_REST_Tasks::perform_move( $task_id, $stage_id, null );
		self::$syncing = false;
	}

	/**
	 * Read the stage_post_sync map for a board.
	 *
	 * @param int $board_id Board ID.
	 * @return array stage_id => post_status.
	 */
	protected static function stage_sync_map( $board_id ) {
		$settings = kanbanwp_d_board_settings( $board_id );
		$map      = isset( $settings['stage_post_sync'] ) ? $settings['stage_post_sync'] : array();
		return is_array( $map ) ? $map : array();
	}

	/*
	--------------------------------------------------------------------- */
	/*
	Block editor sidebar                                                  */
	/* --------------------------------------------------------------------- */

	/**
	 * Enqueue the block editor sidebar script.
	 *
	 * Post editor only. enqueue_block_editor_assets also fires on the
	 * Widgets screen, the Customizer and the Site Editor, where loading
	 * wp-edit-post (and with it wp-editor) triggers a _doing_it_wrong notice.
	 */
	public static function enqueue_sidebar() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'post' !== $screen->base ) {
			return;
		}
		wp_enqueue_script(
			'kanbanwp-sidebar',
			kanbanwp_d_asset_url( 'assets/js/kanbanwp-sidebar.js' ),
			array( 'wp-plugins', 'wp-editor', 'wp-edit-post', 'wp-data', 'wp-element', 'wp-components', 'wp-api-fetch', 'wp-i18n' ),
			KANBANWP_VERSION,
			true
		);
		$boards = array();
		if ( is_callable( array( 'KanbanWP_Board', 'all' ) ) ) {
			foreach ( (array) KanbanWP_Board::all() as $board ) {
				$board = kanbanwp_d_obj( $board );
				if ( KanbanWP_Capabilities::user_can_board( get_current_user_id(), (int) $board->id, 'edit' ) ) {
					$boards[] = array(
						'id'    => (int) $board->id,
						/* translators: %d: board ID. */
						'title' => isset( $board->name ) && '' !== $board->name ? $board->name : sprintf( __( 'Board %d', 'kanbanwp' ), (int) $board->id ),
					);
				}
			}
		}
		wp_localize_script(
			'kanbanwp-sidebar',
			'kanbanwpSidebar',
			array(
				'restUrl' => esc_url_raw( rest_url( 'kanbanwp/v1' ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'boards'  => $boards,
			)
		);
	}

	/*
	--------------------------------------------------------------------- */
	/*
	Import Drafts admin tool                                              */
	/* --------------------------------------------------------------------- */

	/**
	 * Register the Import Drafts submenu.
	 */
	public static function register_menu() {
		$parent = apply_filters( 'kanbanwp_admin_parent_slug', 'kanbanwp' );
		add_submenu_page(
			$parent,
			__( 'Import Drafts', 'kanbanwp' ),
			__( 'Import Drafts', 'kanbanwp' ),
			'kanbanwp_manage',
			'kanbanwp-import-drafts',
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Render the Import Drafts page.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'kanbanwp_manage' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'kanbanwp' ) );
		}
		$boards = array();
		if ( is_callable( array( 'KanbanWP_Board', 'all' ) ) ) {
			foreach ( (array) KanbanWP_Board::all() as $board ) {
				$boards[] = kanbanwp_d_obj( $board );
			}
		}
		$board_id = isset( $_GET['board_id'] ) ? absint( $_GET['board_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only board selector for display.
		if ( ! $board_id && $boards ) {
			$board_id = (int) $boards[0]->id;
		}
		$stages = array();
		if ( $board_id && is_callable( array( 'KanbanWP_Stage', 'for_board' ) ) ) {
			foreach ( (array) KanbanWP_Stage::for_board( $board_id ) as $stage ) {
				$stages[] = kanbanwp_d_obj( $stage );
			}
		}

		$post_types = apply_filters( 'kanbanwp_import_drafts_post_types', array( 'post', 'page' ) );
		$query      = new WP_Query(
			array(
				'post_type'      => $post_types,
				'post_status'    => array( 'draft', 'pending' ),
				'posts_per_page' => 200,
				'orderby'        => 'modified',
				'order'          => 'DESC',
				'fields'         => 'ids',
			)
		);
		// Only drafts this user can import: not linked, and editable by them.
		$draft_ids = array();
		foreach ( $query->posts as $pid ) {
			if ( count( $draft_ids ) < 50 && ! self::linked_task_id( $pid ) && current_user_can( 'edit_post', $pid ) ) {
				$draft_ids[] = (int) $pid;
			}
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Import Drafts as Tasks', 'kanbanwp' ); ?></h1>
			<p><?php esc_html_e( 'Turn draft or pending posts into KanbanWP tasks. The post and the task stay linked in both directions.', 'kanbanwp' ); ?></p>

			<?php if ( isset( $_GET['kanbanwp_imported'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only count after redirect. ?>
				<div class="notice notice-success is-dismissible"><p>
					<?php
					printf(
						/* translators: %d: number of imported tasks */
						esc_html__( '%d draft(s) imported as tasks.', 'kanbanwp' ),
						absint( $_GET['kanbanwp_imported'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only count after redirect.
					);
					?>
				</p></div>
			<?php endif; ?>

			<form method="get" action="">
				<input type="hidden" name="page" value="kanbanwp-import-drafts" />
				<label for="kanbanwp-draft-board"><?php esc_html_e( 'Target board:', 'kanbanwp' ); ?></label>
				<select name="board_id" id="kanbanwp-draft-board" data-kanbanwp-autosubmit>
					<?php foreach ( $boards as $board ) : ?>
						<option value="<?php echo esc_attr( $board->id ); ?>" <?php selected( $board_id, (int) $board->id ); ?>>
							<?php echo esc_html( isset( $board->name ) && '' !== $board->name ? $board->name : $board->id ); ?>
						</option>
					<?php endforeach; ?>
				</select>
			</form>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="kanbanwp_import_draft" />
				<?php wp_nonce_field( 'kanbanwp_import_draft', 'kanbanwp_import_draft_nonce' ); ?>
				<input type="hidden" name="board_id" value="<?php echo esc_attr( $board_id ); ?>" />
				<p>
					<label for="kanbanwp-draft-stage"><?php esc_html_e( 'Target stage:', 'kanbanwp' ); ?></label>
					<select name="stage_id" id="kanbanwp-draft-stage">
						<?php foreach ( $stages as $stage ) : ?>
							<option value="<?php echo esc_attr( $stage->id ); ?>">
								<?php echo esc_html( isset( $stage->name ) ? $stage->name : $stage->id ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				</p>
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Title', 'kanbanwp' ); ?></th>
							<th><?php esc_html_e( 'Type', 'kanbanwp' ); ?></th>
							<th><?php esc_html_e( 'Status', 'kanbanwp' ); ?></th>
							<th><?php esc_html_e( 'Modified', 'kanbanwp' ); ?></th>
							<th></th>
						</tr>
					</thead>
					<tbody>
						<?php if ( $draft_ids ) : ?>
							<?php foreach ( $draft_ids as $pid ) : ?>
								<tr>
									<td><strong><?php echo esc_html( get_the_title( $pid ) ); ?></strong></td>
									<td><?php echo esc_html( get_post_type( $pid ) ); ?></td>
									<td><?php echo esc_html( get_post_status( $pid ) ); ?></td>
									<td><?php echo esc_html( get_the_modified_date( '', $pid ) ); ?></td>
									<td>
										<button type="submit" name="post_id" value="<?php echo esc_attr( $pid ); ?>" class="button button-secondary">
											<?php esc_html_e( 'Import as task', 'kanbanwp' ); ?>
										</button>
									</td>
								</tr>
							<?php endforeach; ?>
						<?php else : ?>
							<tr><td colspan="5"><?php esc_html_e( 'No unlinked drafts found.', 'kanbanwp' ); ?></td></tr>
						<?php endif; ?>
					</tbody>
				</table>
			</form>
		</div>
		<?php
	}

	/**
	 * Handle the admin-post "import draft" action.
	 */
	public static function handle_import_draft() {
		check_admin_referer( 'kanbanwp_import_draft', 'kanbanwp_import_draft_nonce' );
		if ( ! current_user_can( 'kanbanwp_manage' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'kanbanwp' ) );
		}
		$post_id  = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		$board_id = isset( $_POST['board_id'] ) ? absint( $_POST['board_id'] ) : 0;
		$stage_id = isset( $_POST['stage_id'] ) ? absint( $_POST['stage_id'] ) : 0;
		$post     = get_post( $post_id );

		$redirect = add_query_arg(
			array(
				'page'     => 'kanbanwp-import-drafts',
				'board_id' => $board_id,
			),
			admin_url( 'admin.php' )
		);

		$check      = KanbanWP_Capabilities::require_board( $board_id, 'edit' );
		$post_types = (array) apply_filters( 'kanbanwp_import_drafts_post_types', array( 'post', 'page' ) );
		if ( is_wp_error( $check ) || ! $post || self::linked_task_id( $post_id )
			|| ! current_user_can( 'edit_post', $post_id )
			|| ! in_array( $post->post_type, $post_types, true )
			|| ! in_array( $post->post_status, array( 'draft', 'pending' ), true ) ) {
			wp_safe_redirect( $redirect );
			exit;
		}
		if ( ! $stage_id ) {
			$stage_id = self::first_stage_id( $board_id );
		}
		if ( ! $stage_id ) {
			wp_safe_redirect( $redirect );
			exit;
		}

		$result = KanbanWP_Task::create(
			array(
				'board_id'    => $board_id,
				'stage_id'    => $stage_id,
				'title'       => $post->post_title,
				'description' => has_excerpt( $post_id ) ? get_the_excerpt( $post ) : wp_trim_words( wp_strip_all_tags( $post->post_content ), 55 ),
				'post_id'     => $post_id,
				'created_by'  => get_current_user_id(),
			)
		);
		if ( is_wp_error( $result ) ) {
			wp_safe_redirect( $redirect );
			exit;
		}
		$task_id = (int) $result;
		self::set_link( $task_id, $post_id );
		self::log_activity( $board_id, $task_id, 'task_imported_draft', array( 'post_id' => $post_id ) );
		do_action( 'kanbanwp_task_created', $task_id, KanbanWP_Task::get( $task_id ) );
		$redirect = add_query_arg( 'kanbanwp_imported', 1, $redirect );
		wp_safe_redirect( $redirect );
		exit;
	}
}

KanbanWP_Post_Link::init();
