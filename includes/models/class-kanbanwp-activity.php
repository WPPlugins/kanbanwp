<?php
/**
 * Activity log model.
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Record and read the board activity feed.
 */
class KanbanWP_Activity {

	/**
	 * Log an activity entry.
	 *
	 * @param array $args {
	 *     @type int    $board_id Board ID (required).
	 *     @type int    $task_id  Task ID. Default 0.
	 *     @type int    $user_id  Acting user ID. Defaults to current user.
	 *     @type string $agent    'user', 'ai', or 'mcp:<client name>'. Default 'user'.
	 *     @type string $action   Action key, e.g. 'task_created' (required).
	 *     @type array  $details  Extra details stored as JSON. Default array().
	 * }
	 * @return int|WP_Error New activity ID or WP_Error.
	 */
	public static function log( $args ) {
		global $wpdb;

		$board_id = isset( $args['board_id'] ) ? absint( $args['board_id'] ) : 0;
		// Like sanitize_key(), but keeps the dots in keys such as 'task.created'.
		$action = isset( $args['action'] ) ? preg_replace( '/[^a-z0-9_.\-]/', '', strtolower( (string) $args['action'] ) ) : '';

		if ( ! $board_id ) {
			return new WP_Error( 'kanbanwp_activity_no_board', __( 'A valid board is required.', 'kanbanwp' ) );
		}
		if ( '' === $action ) {
			return new WP_Error( 'kanbanwp_activity_no_action', __( 'An action is required.', 'kanbanwp' ) );
		}

		$agent = isset( $args['agent'] ) ? sanitize_text_field( (string) $args['agent'] ) : 'user';
		if ( 0 === strpos( $agent, 'mcp' ) ) {
			$agent = substr( $agent, 0, 64 );
		} elseif ( ! in_array( $agent, array( 'user', 'ai' ), true ) ) {
			$agent = 'user';
		}

		$details = isset( $args['details'] ) && is_array( $args['details'] )
			? $args['details']
			: array();

		// Mark entries about an internal task when they are written, so the
		// feed can still hide them after the task is gone. The mark has its
		// own column: details.internal stays what the caller stored, which
		// for a comment entry is the comment's own flag.
		$task_id  = isset( $args['task_id'] ) ? absint( $args['task_id'] ) : 0;
		$internal = ! empty( $details['internal'] );
		if ( 'task.deleted' === $action ) {
			// The task is gone, so only an entry that says the task was not
			// internal counts as public.
			$internal = ! ( array_key_exists( 'internal', $details ) && false === $details['internal'] );
		} elseif ( $task_id && ! $internal && class_exists( 'KanbanWP_Task' ) ) {
			$task     = KanbanWP_Task::get( $task_id );
			$internal = $task && ! empty( $task->internal );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table.
		$inserted = $wpdb->insert(
			KanbanWP_DB::table( 'activity' ),
			array(
				'board_id'   => $board_id,
				'task_id'    => $task_id,
				'user_id'    => isset( $args['user_id'] ) ? absint( $args['user_id'] ) : get_current_user_id(),
				'agent'      => $agent,
				'action'     => $action,
				'details'    => KanbanWP_DB::maybe_json_encode( $details ),
				'internal'   => $internal ? 1 : 0,
				'created_at' => KanbanWP_DB::now(),
			),
			array( '%d', '%d', '%d', '%s', '%s', '%s', '%d', '%s' )
		);

		if ( false === $inserted ) {
			return new WP_Error( 'kanbanwp_activity_log_failed', __( 'Could not log the activity.', 'kanbanwp' ) );
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Get recent activity for a board, newest first.
	 *
	 * @param int $board_id Board ID.
	 * @param int $limit    Max entries. Default 100.
	 * @param int $offset   Offset. Default 0.
	 * @return array
	 */
	public static function for_board( $board_id, $limit = 100, $offset = 0 ) {
		global $wpdb;

		$limit  = max( 1, (int) $limit );
		$offset = max( 0, (int) $offset );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE board_id = %d ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d',
				KanbanWP_DB::table( 'activity' ),
				absint( $board_id ),
				$limit,
				$offset
			)
		);

		return self::decode_rows( $rows );
	}

	/**
	 * One page of a board's activity feed, newest first, filtered in SQL.
	 *
	 * Someone who can't see internal items gets no AI entries (they can
	 * quote internal content), no entries marked internal, none about a task
	 * that is internal now, and none about a task that no longer exists,
	 * except the task.deleted entry of a task that was not internal.
	 * Webhook entries (delivery failures) go only to people who manage the
	 * board, and those of site-wide webhooks only to plugin admins.
	 *
	 * @param int   $board_id Board ID.
	 * @param array $args {
	 *     @type int  $limit    Page size, 1 to 200. Default 50.
	 *     @type int  $offset   Rows to skip. Default 0.
	 *     @type int  $task_id  Only entries about this task. Default 0 (every entry).
	 *     @type bool $internal Whether the reader may see internal items. Default false.
	 *     @type bool $webhooks      Whether the reader may see webhook entries. Default false.
	 *     @type bool $site_webhooks Whether the reader may see entries of site-wide webhooks. Default false.
	 * }
	 * @return array
	 */
	public static function feed( $board_id, $args = array() ) {
		global $wpdb;

		$args = self::feed_args( $args );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT a.* FROM %i a
				LEFT JOIN %i t ON t.id = a.task_id
				WHERE a.board_id = %d
				AND ( %d = 0 OR a.task_id = %d )
				AND ( %d = 1 OR a.action NOT LIKE %s )
				AND ( %d = 1 OR a.action <> %s )
				AND ( %d = 1 OR (
					a.internal = 0 AND a.agent <> %s AND a.agent NOT LIKE %s
					AND (
						a.task_id = 0
						OR ( t.id IS NOT NULL AND t.internal = 0 )
						OR ( t.id IS NULL AND a.action = %s )
					)
				) )
				ORDER BY a.created_at DESC, a.id DESC LIMIT %d OFFSET %d',
				KanbanWP_DB::table( 'activity' ),
				KanbanWP_DB::table( 'tasks' ),
				absint( $board_id ),
				$args['task_id'],
				$args['task_id'],
				$args['webhooks'],
				$wpdb->esc_like( 'webhook.' ) . '%',
				$args['site_webhooks'],
				'webhook.sitewide_failed',
				$args['internal'],
				'ai',
				$wpdb->esc_like( 'ai:' ) . '%',
				'task.deleted',
				$args['limit'],
				$args['offset']
			)
		);

		return self::decode_rows( $rows );
	}

	/**
	 * Number of entries feed() returns over all pages, for the same reader.
	 *
	 * @param int   $board_id Board ID.
	 * @param array $args     See feed(); limit and offset are ignored.
	 * @return int
	 */
	public static function feed_count( $board_id, $args = array() ) {
		global $wpdb;

		$args = self::feed_args( $args );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i a
				LEFT JOIN %i t ON t.id = a.task_id
				WHERE a.board_id = %d
				AND ( %d = 0 OR a.task_id = %d )
				AND ( %d = 1 OR a.action NOT LIKE %s )
				AND ( %d = 1 OR a.action <> %s )
				AND ( %d = 1 OR (
					a.internal = 0 AND a.agent <> %s AND a.agent NOT LIKE %s
					AND (
						a.task_id = 0
						OR ( t.id IS NOT NULL AND t.internal = 0 )
						OR ( t.id IS NULL AND a.action = %s )
					)
				) )',
				KanbanWP_DB::table( 'activity' ),
				KanbanWP_DB::table( 'tasks' ),
				absint( $board_id ),
				$args['task_id'],
				$args['task_id'],
				$args['webhooks'],
				$wpdb->esc_like( 'webhook.' ) . '%',
				$args['site_webhooks'],
				'webhook.sitewide_failed',
				$args['internal'],
				'ai',
				$wpdb->esc_like( 'ai:' ) . '%',
				'task.deleted'
			)
		);
	}

	/**
	 * Normalize feed() arguments to the integers its query takes.
	 *
	 * @param array $args Raw arguments.
	 * @return array
	 */
	protected static function feed_args( $args ) {
		$args = wp_parse_args(
			$args,
			array(
				'limit'         => 50,
				'offset'        => 0,
				'task_id'       => 0,
				'internal'      => false,
				'webhooks'      => false,
				'site_webhooks' => false,
			)
		);
		return array(
			'limit'         => min( 200, max( 1, (int) $args['limit'] ) ),
			'offset'        => max( 0, (int) $args['offset'] ),
			'task_id'       => absint( $args['task_id'] ),
			'internal'      => $args['internal'] ? 1 : 0,
			'webhooks'      => $args['webhooks'] ? 1 : 0,
			'site_webhooks' => $args['site_webhooks'] ? 1 : 0,
		);
	}

	/**
	 * Decode the details JSON of activity rows.
	 *
	 * @param array|null $rows Rows from the activity table.
	 * @return array
	 */
	protected static function decode_rows( $rows ) {
		$entries = array();
		foreach ( (array) $rows as $row ) {
			$details      = KanbanWP_DB::maybe_json_decode( $row->details );
			$row->details = is_array( $details ) ? $details : array();
			$entries[]    = $row;
		}
		return $entries;
	}
}
