<?php
/**
 * KanbanWP — REST import / export.
 *
 * Routes (namespace kanbanwp/v1):
 *  - POST /import/trello  — Trello JSON export (multipart file 'file' or JSON body)
 *  - POST /import/csv     — CSV file ('file') or { "csv": "..." } body
 *  - POST /import/json    — KanbanWP JSON export (file 'file' or JSON body)
 *  - POST /import/legacy  — legacy importer; { "dry_run": true } supported
 *  - GET  /export/board/{id} — JSON download of a full board export:
 *           { version, exported_at, board, stages, tasks (with comments),
 *             labels, members, views }
 *
 * Import routes require the 'kanbanwp_manage' capability. Request data is
 * always passed to the importers as content, never as a file path. Export requires
 * board 'view'; internal tasks/comments are excluded unless the user can view
 * internal content on that board (enforced via the model's own filters).
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class KanbanWP_REST_Import_Export {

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
			'/import/trello',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'import_trello' ),
				'permission_callback' => array( __CLASS__, 'check_manage' ),
			)
		);
		register_rest_route(
			'kanbanwp/v1',
			'/import/csv',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'import_csv' ),
				'permission_callback' => array( __CLASS__, 'check_manage' ),
			)
		);
		register_rest_route(
			'kanbanwp/v1',
			'/import/json',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'import_json' ),
				'permission_callback' => array( __CLASS__, 'check_manage' ),
			)
		);
		register_rest_route(
			'kanbanwp/v1',
			'/import/legacy',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'import_legacy' ),
				'permission_callback' => array( __CLASS__, 'check_manage' ),
				'args'                => array(
					'dry_run' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
		register_rest_route(
			'kanbanwp/v1',
			'/export/board/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'export_board' ),
				'permission_callback' => array( __CLASS__, 'check_export' ),
			)
		);
	}

	/**
	 * Import capability check.
	 *
	 * @return bool
	 */
	public static function check_manage() {
		return current_user_can( 'kanbanwp_manage' );
	}

	/**
	 * Export permission: board 'view' for the current user.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function check_export( $request ) {
		$board_id = (int) $request['id'];
		if ( current_user_can( 'kanbanwp_view_board', $board_id ) ) {
			return true;
		}
		return KanbanWP_Capabilities::board_error( $board_id );
	}

	/**
	 * POST /import/trello
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function import_trello( $request ) {
		$input = self::uploaded_or_body( $request, 'file', 'data' );
		if ( is_wp_error( $input ) ) {
			return $input;
		}
		$result = KanbanWP_Importer_Trello::import( $input['data'], array( 'board_title' => $request->get_param( 'board_title' ) ) );
		return self::import_response( $result );
	}

	/**
	 * POST /import/csv
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function import_csv( $request ) {
		$input = self::uploaded_or_body( $request, 'file', 'csv' );
		if ( is_wp_error( $input ) ) {
			return $input;
		}
		$result = KanbanWP_Importer_CSV::import(
			$input['data'],
			array(
				'board_id'    => absint( $request->get_param( 'board_id' ) ),
				'board_title' => $request->get_param( 'board_title' ),
			)
		);
		return self::import_response( $result );
	}

	/**
	 * POST /import/json
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function import_json( $request ) {
		$input = self::uploaded_or_body( $request, 'file', 'data' );
		if ( is_wp_error( $input ) ) {
			return $input;
		}
		$result = KanbanWP_Importer_JSON::import(
			$input['data'],
			array(
				'board_title'   => $request->get_param( 'board_title' ),
				// Off unless asked for: the file can name any user and role.
				'restore_users' => rest_sanitize_boolean( $request->get_param( 'restore_users' ) ),
			)
		);
		return self::import_response( $result );
	}

	/**
	 * POST /import/legacy
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function import_legacy( $request ) {
		$result = KanbanWP_Importer_Legacy::import(
			null,
			array( 'dry_run' => (bool) $request->get_param( 'dry_run' ) )
		);
		return self::import_response( $result );
	}

	/**
	 * Shape an importer result for REST.
	 *
	 * @param array|WP_Error $result Importer result.
	 * @return WP_REST_Response|WP_Error
	 */
	protected static function import_response( $result ) {
		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => 400 ) );
			return $result;
		}
		return rest_ensure_response( $result );
	}

	/**
	 * Get import input from an uploaded file or a JSON body field.
	 *
	 * @param WP_REST_Request $request   Request.
	 * @param string          $file_key  $_FILES key.
	 * @param string          $body_key  JSON body key.
	 * @return array|WP_Error {data: mixed}
	 */
	protected static function uploaded_or_body( $request, $file_key, $body_key ) {
		$files = $request->get_file_params();
		if ( ! empty( $files[ $file_key ]['tmp_name'] ) && is_uploaded_file( $files[ $file_key ]['tmp_name'] ) ) {
			$tmp = $files[ $file_key ]['tmp_name'];
			if ( ! empty( $files[ $file_key ]['error'] ) ) {
				return new WP_Error( 'kanbanwp_upload_error', __( 'File upload failed.', 'kanbanwp' ), array( 'status' => 400 ) );
			}
			$contents = file_get_contents( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads the PHP upload temp file, checked with is_uploaded_file() above.
			if ( false === $contents ) {
				return new WP_Error( 'kanbanwp_upload_read', __( 'Could not read the uploaded file.', 'kanbanwp' ), array( 'status' => 400 ) );
			}
			return array( 'data' => $contents );
		}
		$params = $request->get_json_params();
		if ( is_array( $params ) && isset( $params[ $body_key ] ) ) {
			return array( 'data' => $params[ $body_key ] );
		}
		// Also accept raw JSON bodies directly (for the JSON importer).
		if ( is_array( $params ) && isset( $params['board'] ) ) {
			return array( 'data' => $params );
		}
		return new WP_Error( 'kanbanwp_import_missing', __( 'No import data supplied. Upload a file or send the data in the request body.', 'kanbanwp' ), array( 'status' => 400 ) );
	}

	/**
	 * GET /export/board/{id} — full board export as a JSON download.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function export_board( $request ) {
		$board_id = (int) $request['id'];
		$user_id  = get_current_user_id();
		$payload  = self::build_board_export( $board_id, $user_id, KanbanWP_Capabilities::can_view_internal( $user_id, $board_id ) );
		if ( is_wp_error( $payload ) ) {
			return $payload;
		}

		$filename = sprintf( 'kanbanwp-board-%d-export-%s.json', $board_id, gmdate( 'Ymd-His' ) );
		$response = new WP_REST_Response( $payload, 200 );
		$response->header( 'Content-Type', 'application/json; charset=' . get_option( 'blog_charset' ) );
		$response->header( 'Content-Disposition', 'attachment; filename="' . $filename . '"' );
		return $response;
	}

	/**
	 * Build a board export (used by the REST route and WP-CLI).
	 *
	 * Never includes member emails or the board's public share token. The
	 * 'site' key lets the JSON importer tell whether user IDs belong to the
	 * site it imports into.
	 *
	 * @param int  $board_id         Board ID.
	 * @param int  $user_id          User whose saved views are exported.
	 * @param bool $include_internal Whether internal tasks and comments are included. When false,
	 *                               references to them (dependencies, reactions) are removed too.
	 * @return array|WP_Error
	 */
	public static function build_board_export( $board_id, $user_id, $include_internal ) {
		$board_id = (int) $board_id;
		$board    = KanbanWP_Board::get( $board_id );
		if ( ! $board ) {
			return new WP_Error( 'kanbanwp_board_not_found', __( 'Board not found.', 'kanbanwp' ), array( 'status' => 404 ) );
		}
		$can_internal = (bool) $include_internal;

		$stages = is_callable( array( 'KanbanWP_Stage', 'for_board' ) ) ? (array) KanbanWP_Stage::for_board( $board_id ) : array();

		// The task model's own 'internal' filter excludes internal tasks
		// when the user may not see them.
		// Archived tasks are exported too (with their flag) so an
		// export -> import round trip keeps them.
		$task_args = $can_internal ? array( 'archived' => 'all' ) : array(
			'archived' => 'all',
			'internal' => 0,
		);
		$tasks     = is_callable( array( 'KanbanWP_Task', 'for_board' ) ) ? (array) KanbanWP_Task::for_board( $board_id, $task_args ) : array();

		$export_tasks = array();
		foreach ( $tasks as $task ) {
			$comments = array();
			if ( is_callable( array( 'KanbanWP_Comment', 'for_task' ) ) ) {
				// for_task()'s $include_internal flag filters internal comments.
				foreach ( (array) KanbanWP_Comment::for_task( (int) $task->id, $can_internal ) as $comment ) {
					$comments[] = $comment;
				}
			}
			$task_array             = (array) $task;
			$task_array['comments'] = $comments;
			if ( ! $can_internal ) {
				// No internal task IDs in dependencies or internal comment IDs in reactions.
				$task_array = KanbanWP_Rest::hide_internal_refs( $task_array, $board_id );
			}
			$export_tasks[] = $task_array;
		}

		$labels = array();
		if ( class_exists( 'KanbanWP_Label' ) && is_callable( array( 'KanbanWP_Label', 'for_board' ) ) ) {
			foreach ( (array) KanbanWP_Label::for_board( $board_id ) as $label ) {
				$labels[] = (array) $label;
			}
		}
		$members = array();
		if ( is_callable( array( 'KanbanWP_Member', 'for_board' ) ) ) {
			foreach ( (array) KanbanWP_Member::for_board( $board_id ) as $member ) {
				$member = (array) $member;
				unset( $member['user_email'] ); // Never export emails.
				$members[] = $member;
			}
		}
		$views = array();
		if ( class_exists( 'KanbanWP_View' ) && is_callable( array( 'KanbanWP_View', 'for_board_user' ) ) ) {
			foreach ( (array) KanbanWP_View::for_board_user( $board_id, (int) $user_id ) as $view ) {
				$views[] = (array) $view;
			}
		}

		// Never export the public share token.
		$board_array = (array) $board;
		if ( isset( $board_array['settings'] ) && is_array( $board_array['settings'] ) ) {
			unset( $board_array['settings']['public_token'] );
		}

		return array(
			'version'     => '1.0.0',
			'exported_at' => current_time( 'mysql' ),
			'site'        => home_url(),
			'board'       => $board_array,
			'stages'      => array_map(
				function ( $s ) {
					return (array) $s;
				},
				$stages
			),
			'tasks'       => $export_tasks,
			'labels'      => $labels,
			'members'     => $members,
			'views'       => $views,
		);
	}
}

KanbanWP_REST_Import_Export::init();
