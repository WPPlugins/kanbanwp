<?php
/**
 * Task model.
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * CRUD and helpers for tasks (cards), including subtasks.
 *
 * Multi-value ID fields (assignees, labels, watchers) are stored as JSON
 * arrays of string-cast IDs so LIKE-based filtering is reliable.
 */
class KanbanWP_Task {

	/**
	 * JSON-encoded fields decoded on read.
	 *
	 * @var array
	 */
	protected static $json_fields = array(
		'assignees',
		'labels',
		'checklist',
		'attachments',
		'custom_fields',
		'dependencies',
		'recurring',
		'watchers',
	);

	/**
	 * Valid priority values.
	 *
	 * @var array
	 */
	protected static $priorities = array( 'low', 'normal', 'high', 'urgent' );

	/**
	 * Create a task.
	 *
	 * @param array $data Task fields (board_id and title required).
	 * @return int|WP_Error New task ID or WP_Error.
	 */
	public static function create( $data ) {
		global $wpdb;

		$board_id = isset( $data['board_id'] ) ? absint( $data['board_id'] ) : 0;
		$title    = isset( $data['title'] ) ? sanitize_text_field( $data['title'] ) : '';

		if ( ! $board_id || ! KanbanWP_Board::get( $board_id ) ) {
			return new WP_Error( 'kanbanwp_task_no_board', __( 'A valid board is required.', 'kanbanwp' ) );
		}
		if ( '' === $title ) {
			return new WP_Error( 'kanbanwp_task_no_title', __( 'Task title is required.', 'kanbanwp' ) );
		}

		$stage_id = isset( $data['stage_id'] ) ? absint( $data['stage_id'] ) : 0;
		// A stage from another board is never stored; the task goes to this
		// board's first stage instead, at the end of it.
		if ( $stage_id && ! self::stage_on_board( $stage_id, $board_id ) ) {
			$stage_id = 0;
			unset( $data['position'] );
		}
		if ( ! $stage_id ) {
			$stages = KanbanWP_Stage::for_board( $board_id );
			if ( ! empty( $stages ) ) {
				$stage_id = (int) $stages[0]->id;
			}
		}

		$priority = isset( $data['priority'] ) ? sanitize_key( $data['priority'] ) : 'normal';
		if ( ! in_array( $priority, self::$priorities, true ) ) {
			$priority = 'normal';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table.
		$inserted = $wpdb->insert(
			KanbanWP_DB::table( 'tasks' ),
			array(
				'board_id'       => $board_id,
				'stage_id'       => $stage_id,
				'parent_id'      => isset( $data['parent_id'] ) ? absint( $data['parent_id'] ) : 0,
				'title'          => $title,
				'description'    => isset( $data['description'] ) ? wp_kses_post( $data['description'] ) : '',
				'priority'       => $priority,
				'position'       => isset( $data['position'] ) ? (int) $data['position'] : self::next_position( $stage_id ),
				'swimlane'       => isset( $data['swimlane'] ) ? sanitize_text_field( $data['swimlane'] ) : '',
				'assignees'      => KanbanWP_DB::maybe_json_encode( self::id_list( isset( $data['assignees'] ) ? $data['assignees'] : array() ) ),
				'start_date'     => self::sanitize_date( isset( $data['start_date'] ) ? $data['start_date'] : null ),
				'due_date'       => self::sanitize_date( isset( $data['due_date'] ) ? $data['due_date'] : null ),
				'labels'         => KanbanWP_DB::maybe_json_encode( self::id_list( isset( $data['labels'] ) ? $data['labels'] : array() ) ),
				'checklist'      => KanbanWP_DB::maybe_json_encode( isset( $data['checklist'] ) && is_array( $data['checklist'] = self::maybe_decode( $data['checklist'] ) ) ? array_values( $data['checklist'] ) : array() ),
				'attachments'    => KanbanWP_DB::maybe_json_encode( isset( $data['attachments'] ) && is_array( $data['attachments'] = self::maybe_decode( $data['attachments'] ) ) ? array_values( $data['attachments'] ) : array() ),
				'custom_fields'  => KanbanWP_DB::maybe_json_encode( isset( $data['custom_fields'] ) && is_array( $data['custom_fields'] = self::maybe_decode( $data['custom_fields'] ) ) ? $data['custom_fields'] : array() ),
				'dependencies'   => KanbanWP_DB::maybe_json_encode( self::int_list( isset( $data['dependencies'] ) ? $data['dependencies'] : array() ) ),
				'cover_image_id' => isset( $data['cover_image_id'] ) ? absint( $data['cover_image_id'] ) : 0,
				'post_id'        => isset( $data['post_id'] ) ? absint( $data['post_id'] ) : 0,
				'recurring'      => KanbanWP_DB::maybe_json_encode( isset( $data['recurring'] ) && is_array( $data['recurring'] = self::maybe_decode( $data['recurring'] ) ) ? $data['recurring'] : array() ),
				'watchers'       => KanbanWP_DB::maybe_json_encode( self::id_list( isset( $data['watchers'] ) ? $data['watchers'] : array() ) ),
				'internal'       => isset( $data['internal'] ) ? (int) (bool) $data['internal'] : 0,
				'archived'       => isset( $data['archived'] ) ? (int) (bool) $data['archived'] : 0,
				'created_by'     => isset( $data['created_by'] ) ? absint( $data['created_by'] ) : get_current_user_id(),
				'created_at'     => KanbanWP_DB::now(),
				'updated_at'     => KanbanWP_DB::now(),
				'completed_at'   => self::is_done_stage( $board_id, $stage_id ) ? KanbanWP_DB::now() : null,
			),
			array( '%d', '%d', '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%s' )
		);

		if ( false === $inserted ) {
			return new WP_Error( 'kanbanwp_task_create_failed', __( 'Could not create the task.', 'kanbanwp' ) );
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Remove _kanbanwp_task_id from the posts linked to a deleted task.
	 *
	 * @param int $id Task ID.
	 */
	protected static function unlink_posts( $id ) {
		if ( class_exists( 'KanbanWP_Post_Link' ) ) {
			// Logged-in users only change posts they can edit; meta left on
			// other posts no longer counts as a link (linked_task_id()).
			KanbanWP_Post_Link::unlink_task_posts( (int) $id );
		}
	}

	/**
	 * Get a task by ID.
	 *
	 * @param int $id Task ID.
	 * @return stdClass|null Task row with decoded JSON fields, or null.
	 */
	public static function get( $id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d',
				KanbanWP_DB::table( 'tasks' ),
				absint( $id )
			)
		);

		return self::decode_row( $row );
	}

	/**
	 * Update a task.
	 *
	 * @param int   $id   Task ID.
	 * @param array $data Fields to update.
	 * @return bool|WP_Error
	 */
	public static function update( $id, $data ) {
		global $wpdb;

		$id   = absint( $id );
		$task = self::get( $id );
		if ( ! $task ) {
			return new WP_Error( 'kanbanwp_task_not_found', __( 'Task not found.', 'kanbanwp' ) );
		}

		// The stage must be on the task's own board.
		if ( isset( $data['stage_id'] ) && (int) $data['stage_id'] !== (int) $task->stage_id && ! self::stage_on_board( (int) $data['stage_id'], (int) $task->board_id ) ) {
			return new WP_Error( 'kanbanwp_task_bad_stage', __( 'Target stage is not on the same board.', 'kanbanwp' ) );
		}

		$fields  = array();
		$formats = array();

		// Entering the board's last stage completes a task; leaving it reopens the task.
		if ( isset( $data['stage_id'] ) && (int) $data['stage_id'] !== (int) $task->stage_id ) {
			$done = self::is_done_stage( (int) $task->board_id, (int) $data['stage_id'] );
			if ( $done && empty( $task->completed_at ) ) {
				$fields['completed_at'] = KanbanWP_DB::now();
				$formats[]              = '%s';
			} elseif ( ! $done && ! empty( $task->completed_at ) ) {
				$fields['completed_at'] = null;
				$formats[]              = '%s';
			}
		}

		$map_string = array(
			'title'    => 'sanitize_text_field',
			'swimlane' => 'sanitize_text_field',
		);
		foreach ( $map_string as $key => $sanitizer ) {
			if ( isset( $data[ $key ] ) ) {
				$fields[ $key ] = call_user_func( $sanitizer, $data[ $key ] );
				$formats[]      = '%s';
			}
		}

		if ( isset( $data['description'] ) ) {
			$fields['description'] = wp_kses_post( (string) $data['description'] );
			$formats[]             = '%s';
		}
		if ( isset( $data['priority'] ) ) {
			$priority = sanitize_key( $data['priority'] );
			if ( in_array( $priority, self::$priorities, true ) ) {
				$fields['priority'] = $priority;
				$formats[]          = '%s';
			}
		}
		foreach ( array( 'stage_id', 'parent_id', 'position', 'cover_image_id', 'post_id' ) as $key ) {
			if ( isset( $data[ $key ] ) ) {
				$fields[ $key ] = (int) $data[ $key ];
				$formats[]      = '%d';
			}
		}
		foreach ( array( 'assignees', 'labels', 'watchers', 'checklist', 'attachments', 'custom_fields', 'recurring', 'dependencies' ) as $key ) {
			if ( isset( $data[ $key ] ) && is_string( $data[ $key ] ) ) {
				$data[ $key ] = self::decode_list( $data[ $key ] );
			}
		}
		foreach ( array( 'assignees', 'labels', 'watchers' ) as $key ) {
			if ( isset( $data[ $key ] ) && is_array( $data[ $key ] ) ) {
				$fields[ $key ] = KanbanWP_DB::maybe_json_encode( self::id_list( $data[ $key ] ) );
				$formats[]      = '%s';
			}
		}
		foreach ( array( 'checklist', 'attachments', 'custom_fields', 'recurring' ) as $key ) {
			if ( isset( $data[ $key ] ) && is_array( $data[ $key ] ) ) {
				$fields[ $key ] = KanbanWP_DB::maybe_json_encode( $data[ $key ] );
				$formats[]      = '%s';
			}
		}
		if ( isset( $data['dependencies'] ) && is_array( $data['dependencies'] ) ) {
			$fields['dependencies'] = KanbanWP_DB::maybe_json_encode( self::int_list( $data['dependencies'] ) );
			$formats[]              = '%s';
		}
		if ( array_key_exists( 'start_date', $data ) ) {
			$fields['start_date'] = self::sanitize_date( $data['start_date'] );
			$formats[]            = '%s';
		}
		if ( array_key_exists( 'due_date', $data ) ) {
			$fields['due_date'] = self::sanitize_date( $data['due_date'] );
			$formats[]          = '%s';
		}
		foreach ( array( 'internal', 'archived' ) as $key ) {
			if ( isset( $data[ $key ] ) ) {
				$fields[ $key ] = (int) (bool) $data[ $key ];
				$formats[]      = '%d';
			}
		}

		if ( empty( $fields ) ) {
			return true;
		}

		$fields['updated_at'] = KanbanWP_DB::now();
		$formats[]            = '%s';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$updated = $wpdb->update(
			KanbanWP_DB::table( 'tasks' ),
			$fields,
			array( 'id' => $id ),
			$formats,
			array( '%d' )
		);

		return false !== $updated;
	}

	/**
	 * Delete a task, its subtasks, comments and activity entries.
	 *
	 * @param int $id Task ID.
	 * @return bool
	 */
	public static function delete( $id ) {
		global $wpdb;

		$id = absint( $id );
		if ( ! self::get( $id ) ) {
			return false;
		}

		// Delete the row first, so a parent loop (A under B, B under A) ends
		// the recursion below instead of running forever.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom tables.
		$wpdb->delete( KanbanWP_DB::table( 'tasks' ), array( 'id' => $id ), array( '%d' ) );
		$wpdb->delete( KanbanWP_DB::table( 'comments' ), array( 'task_id' => $id ), array( '%d' ) );
		$wpdb->delete( KanbanWP_DB::table( 'activity' ), array( 'task_id' => $id ), array( '%d' ) );
		// phpcs:enable

		// Delete subtasks recursively.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$subtasks = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE parent_id = %d',
				KanbanWP_DB::table( 'tasks' ),
				$id
			)
		);
		foreach ( $subtasks as $subtask_id ) {
			self::delete( (int) $subtask_id );
		}

		// Unlink posts so they can be linked or imported again. A logged-in
		// user only changes posts they can edit; a link left on another post
		// points at a missing task and is cleared when that post is opened.
		self::unlink_posts( $id );

		return true;
	}

	/**
	 * Recompute completed_at for every task on a board after its done stage
	 * may have changed (stages reordered, added, archived or deleted).
	 *
	 * Tasks in the done stage (the last active stage) that aren't marked
	 * complete get their last change time (updated_at) as the completion
	 * time, so moving a stage back and forth doesn't stamp them all with
	 * "now". Tasks elsewhere are reopened. updated_at is left alone: the
	 * tasks themselves didn't change.
	 *
	 * @param int $board_id Board ID.
	 * @return void
	 */
	public static function recompute_completed( $board_id ) {
		global $wpdb;

		$board_id = absint( $board_id );
		if ( ! $board_id ) {
			return;
		}
		$table  = KanbanWP_DB::table( 'tasks' );
		$now    = KanbanWP_DB::now();
		$stages = KanbanWP_Stage::for_board( $board_id );
		$done   = 0;
		if ( count( $stages ) >= 2 ) {
			$last = end( $stages );
			$done = (int) $last->id;
		}

		if ( $done ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
			$wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET completed_at = COALESCE(updated_at, %s) WHERE board_id = %d AND stage_id = %d AND completed_at IS NULL',
					$table,
					$now,
					$board_id,
					$done
				)
			);
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
			$wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET completed_at = NULL WHERE board_id = %d AND stage_id <> %d AND completed_at IS NOT NULL',
					$table,
					$board_id,
					$done
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
			$wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET completed_at = NULL WHERE board_id = %d AND completed_at IS NOT NULL',
					$table,
					$board_id
				)
			);
		}
	}

	/**
	 * Default query args for for_board() and count_for_board().
	 *
	 * @return array
	 */
	protected static function query_defaults() {
		return array(
			'stage_id'       => 0,
			'assignee'       => 0,
			'label'          => 0,
			'priority'       => '',
			'search'         => '',
			'due'            => '',
			'archived'       => 0,
			'internal'       => null,
			'modified_since' => '',
			'orderby'        => 'position',
			'order'          => 'ASC',
			'limit'          => 'all', // 'all' (or 0) = no limit. Paginated callers pass their own.
			'offset'         => 0,
		);
	}

	/**
	 * Values for the fixed WHERE clause in for_board() and count_for_board().
	 *
	 * Both queries are fixed strings. Every filter is always in the SQL as
	 * "( %d = 0 OR column = %s )" or "( %s = '' OR column LIKE %s )"; the
	 * first value switches it off. On/off flags are set here from the raw
	 * arguments, and a filter that is off still gets a valid value of the
	 * column's type: MySQL 8 rejects updated_at >= '' even inside an OR.
	 * The order of the values here matches the placeholders in that WHERE
	 * clause, after the tasks table for the %i in FROM.
	 *
	 * @param int   $board_id Board ID.
	 * @param array $args     Parsed query args.
	 * @return array
	 */
	protected static function where_values( $board_id, $args ) {
		global $wpdb;

		$use_stage = $args['stage_id'] ? 1 : 0;
		$stage_id  = absint( $args['stage_id'] );

		$assignee_like = '';
		if ( $args['assignee'] ) {
			$assignee      = 'me' === $args['assignee'] ? get_current_user_id() : absint( $args['assignee'] );
			$assignee_like = '%"' . $wpdb->esc_like( (string) $assignee ) . '"%';
		}

		$label_like   = $args['label'] ? '%"' . $wpdb->esc_like( (string) absint( $args['label'] ) ) . '"%' : '';
		$use_priority = '' !== (string) $args['priority'] ? 1 : 0;
		$priority     = $use_priority ? sanitize_key( $args['priority'] ) : '';
		$search       = '' !== $args['search'] ? '%' . $wpdb->esc_like( $args['search'] ) . '%' : '';

		$due      = in_array( $args['due'], array( 'overdue', 'today', 'week', 'nodate' ), true ) ? $args['due'] : '';
		$today    = current_time( 'Y-m-d' );
		$week_end = gmdate( 'Y-m-d', strtotime( $today . ' +7 days' ) );

		$all_archived = 'all' === $args['archived'] ? 1 : 0;
		$all_internal = null === $args['internal'] ? 1 : 0;

		// A date that can't be read switches the filter off; MySQL 8 would
		// fail the whole query on it.
		$since_ts  = '' !== (string) $args['modified_since'] ? strtotime( (string) $args['modified_since'] ) : false;
		$use_since = false !== $since_ts ? 1 : 0;
		$since     = $use_since ? gmdate( 'Y-m-d H:i:s', $since_ts ) : '1970-01-01 00:00:00';

		return array(
			KanbanWP_DB::table( 'tasks' ),
			absint( $board_id ),
			$use_stage,
			$stage_id,
			$assignee_like,
			$assignee_like,
			$label_like,
			$label_like,
			$use_priority,
			$priority,
			$search,
			$search,
			$search,
			$due,
			$due,
			$today,
			$due,
			$today,
			$due,
			$today,
			$week_end,
			$due,
			$all_archived,
			(int) (bool) $args['archived'],
			$all_internal,
			(int) (bool) $args['internal'],
			$use_since,
			$since,
		);
	}

	/**
	 * List tasks on a board.
	 *
	 * Filtering, ordering and LIMIT/OFFSET all run in SQL, so a paginated
	 * caller never loads the whole board.
	 *
	 * Args: stage_id, assignee (user ID or 'me'), label (label ID),
	 * priority, search, due (overdue|today|week|nodate), archived (0|1|'all'),
	 * internal (0|1), modified_since (MySQL datetime), orderby, order,
	 * limit, offset.
	 *
	 * orderby: position (default), board (stage order, then position),
	 * priority (urgent first), due_date (tasks without a date last),
	 * created_at, updated_at or title.
	 *
	 * The ASC and DESC queries are written out in full so that prepare()
	 * always gets a fixed string. Each ORDER BY term is switched on by the
	 * orderby value; the terms that are off sort every row as NULL.
	 *
	 * @param int   $board_id Board ID.
	 * @param array $args     Query args.
	 * @return array
	 */
	public static function for_board( $board_id, $args = array() ) {
		global $wpdb;

		$args = wp_parse_args( $args, self::query_defaults() );

		$orderby = in_array( $args['orderby'], array( 'position', 'board', 'priority', 'due_date', 'created_at', 'updated_at', 'title' ), true ) ? $args['orderby'] : 'position';
		$limit   = (int) $args['limit'];

		// No limit: every row from the first, as before (the offset only pages a limited list).
		$offset = $limit > 0 ? max( 0, (int) $args['offset'] ) : 0;
		$limit  = $limit > 0 ? $limit : PHP_INT_MAX;

		$values = array_merge(
			self::where_values( $board_id, $args ),
			array( $orderby, KanbanWP_DB::table( 'stages' ), $orderby, $orderby, $orderby, $orderby, $orderby, $orderby, $orderby, $orderby, $limit, $offset )
		);

		if ( 'DESC' === strtoupper( (string) $args['order'] ) ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Custom table. Fixed query; the values come from where_values() plus the ORDER BY and LIMIT values above.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM %i
					WHERE board_id = %d
						AND ( %d = 0 OR stage_id = %d )
						AND ( %s = '' OR assignees LIKE %s )
						AND ( %s = '' OR labels LIKE %s )
						AND ( %d = 0 OR priority = %s )
						AND ( %s = '' OR title LIKE %s OR description LIKE %s )
						AND ( %s = ''
							OR ( %s = 'overdue' AND due_date IS NOT NULL AND due_date < %s AND completed_at IS NULL )
							OR ( %s = 'today' AND due_date = %s )
							OR ( %s = 'week' AND due_date BETWEEN %s AND %s )
							OR ( %s = 'nodate' AND due_date IS NULL ) )
						AND ( %d = 1 OR archived = %d )
						AND ( %d = 1 OR internal = %d )
						AND ( %d = 0 OR updated_at >= %s )
					ORDER BY
						CASE WHEN %s = 'board' THEN COALESCE( ( SELECT s.position FROM %i s WHERE s.id = stage_id AND s.archived = 0 ), 2147483647 ) END DESC,
						CASE WHEN %s = 'board' THEN stage_id END DESC,
						CASE WHEN %s = 'priority' THEN CASE priority WHEN 'urgent' THEN 0 WHEN 'high' THEN 1 WHEN 'low' THEN 3 ELSE 2 END END DESC,
						CASE WHEN %s = 'due_date' THEN ( due_date IS NULL ) END DESC,
						CASE WHEN %s = 'due_date' THEN due_date END DESC,
						CASE WHEN %s = 'created_at' THEN created_at END DESC,
						CASE WHEN %s = 'updated_at' THEN updated_at END DESC,
						CASE WHEN %s = 'title' THEN title END DESC,
						CASE WHEN %s IN ( 'position', 'board' ) THEN position END DESC,
						id DESC
					LIMIT %d OFFSET %d",
					...$values
				)
			);
			// phpcs:enable
		} else {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Custom table. Fixed query; the values come from where_values() plus the ORDER BY and LIMIT values above.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM %i
					WHERE board_id = %d
						AND ( %d = 0 OR stage_id = %d )
						AND ( %s = '' OR assignees LIKE %s )
						AND ( %s = '' OR labels LIKE %s )
						AND ( %d = 0 OR priority = %s )
						AND ( %s = '' OR title LIKE %s OR description LIKE %s )
						AND ( %s = ''
							OR ( %s = 'overdue' AND due_date IS NOT NULL AND due_date < %s AND completed_at IS NULL )
							OR ( %s = 'today' AND due_date = %s )
							OR ( %s = 'week' AND due_date BETWEEN %s AND %s )
							OR ( %s = 'nodate' AND due_date IS NULL ) )
						AND ( %d = 1 OR archived = %d )
						AND ( %d = 1 OR internal = %d )
						AND ( %d = 0 OR updated_at >= %s )
					ORDER BY
						CASE WHEN %s = 'board' THEN COALESCE( ( SELECT s.position FROM %i s WHERE s.id = stage_id AND s.archived = 0 ), 2147483647 ) END ASC,
						CASE WHEN %s = 'board' THEN stage_id END ASC,
						CASE WHEN %s = 'priority' THEN CASE priority WHEN 'urgent' THEN 0 WHEN 'high' THEN 1 WHEN 'low' THEN 3 ELSE 2 END END ASC,
						CASE WHEN %s = 'due_date' THEN ( due_date IS NULL ) END ASC,
						CASE WHEN %s = 'due_date' THEN due_date END ASC,
						CASE WHEN %s = 'created_at' THEN created_at END ASC,
						CASE WHEN %s = 'updated_at' THEN updated_at END ASC,
						CASE WHEN %s = 'title' THEN title END ASC,
						CASE WHEN %s IN ( 'position', 'board' ) THEN position END ASC,
						id ASC
					LIMIT %d OFFSET %d",
					...$values
				)
			);
			// phpcs:enable
		}

		$tasks = array();
		foreach ( (array) $rows as $row ) {
			$tasks[] = self::decode_row( $row );
		}
		return $tasks;
	}

	/**
	 * Count the tasks on a board that match the same filters as for_board().
	 *
	 * @param int   $board_id Board ID.
	 * @param array $args     Query args (orderby, order, limit and offset are ignored).
	 * @return int
	 */
	public static function count_for_board( $board_id, $args = array() ) {
		global $wpdb;

		$args = wp_parse_args( $args, self::query_defaults() );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Custom table. Fixed query; the values come from where_values().
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				WHERE board_id = %d
					AND ( %d = 0 OR stage_id = %d )
					AND ( %s = '' OR assignees LIKE %s )
					AND ( %s = '' OR labels LIKE %s )
					AND ( %d = 0 OR priority = %s )
					AND ( %s = '' OR title LIKE %s OR description LIKE %s )
					AND ( %s = ''
						OR ( %s = 'overdue' AND due_date IS NOT NULL AND due_date < %s AND completed_at IS NULL )
						OR ( %s = 'today' AND due_date = %s )
						OR ( %s = 'week' AND due_date BETWEEN %s AND %s )
						OR ( %s = 'nodate' AND due_date IS NULL ) )
					AND ( %d = 1 OR archived = %d )
					AND ( %d = 1 OR internal = %d )
					AND ( %d = 0 OR updated_at >= %s )",
				...self::where_values( $board_id, $args )
			)
		);
		// phpcs:enable
	}

	/**
	 * Move a task to a stage and position.
	 *
	 * @param int      $id       Task ID.
	 * @param int      $stage_id Target stage ID (must be on the same board).
	 * @param int|null $position Target position. Appends when null.
	 * @return bool|WP_Error
	 */
	public static function move( $id, $stage_id, $position = null ) {
		$id       = absint( $id );
		$stage_id = absint( $stage_id );

		$task = self::get( $id );
		if ( ! $task ) {
			return new WP_Error( 'kanbanwp_task_not_found', __( 'Task not found.', 'kanbanwp' ) );
		}

		$stage = KanbanWP_Stage::get( $stage_id );
		if ( ! $stage || (int) $stage->board_id !== (int) $task->board_id ) {
			return new WP_Error( 'kanbanwp_task_bad_stage', __( 'Target stage is not on the same board.', 'kanbanwp' ) );
		}

		if ( null === $position ) {
			$position = self::next_position( $stage_id );
		}

		return self::update(
			$id,
			array(
				'stage_id' => $stage_id,
				'position' => (int) $position,
			)
		);
	}

	/**
	 * Next free position value in a stage.
	 *
	 * @param int $stage_id Stage ID.
	 * @return int
	 */
	public static function next_position( $stage_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$max = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT MAX(position) FROM %i WHERE stage_id = %d',
				KanbanWP_DB::table( 'tasks' ),
				absint( $stage_id )
			)
		);

		return null === $max ? 0 : (int) $max + 1;
	}

	/**
	 * Get subtasks of a task.
	 *
	 * @param int $id Parent task ID.
	 * @return array
	 */
	public static function subtasks( $id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE parent_id = %d AND archived = 0 ORDER BY position ASC, id ASC',
				KanbanWP_DB::table( 'tasks' ),
				absint( $id )
			)
		);

		$tasks = array();
		foreach ( (array) $rows as $row ) {
			$tasks[] = self::decode_row( $row );
		}
		return $tasks;
	}

	/**
	 * Mark a task complete or incomplete.
	 *
	 * @param int  $id        Task ID.
	 * @param bool $completed Whether the task is complete.
	 * @return bool|WP_Error
	 */
	public static function set_completed( $id, $completed = true ) {
		global $wpdb;

		$id = absint( $id );
		if ( ! self::get( $id ) ) {
			return new WP_Error( 'kanbanwp_task_not_found', __( 'Task not found.', 'kanbanwp' ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$updated = $wpdb->update(
			KanbanWP_DB::table( 'tasks' ),
			array(
				'completed_at' => $completed ? KanbanWP_DB::now() : null,
				'updated_at'   => KanbanWP_DB::now(),
			),
			array( 'id' => $id ),
			array( '%s', '%s' ),
			array( '%d' )
		);

		return false !== $updated;
	}

	/**
	 * Whether a stage is the board's done stage (its last active stage).
	 *
	 * @param int $board_id Board ID.
	 * @param int $stage_id Stage ID.
	 * @return bool
	 */
	public static function is_done_stage( $board_id, $stage_id ) {
		$stages = KanbanWP_Stage::for_board( $board_id );
		if ( count( $stages ) < 2 ) {
			return false;
		}
		$last = end( $stages );
		return (int) $last->id === (int) $stage_id;
	}

	/**
	 * Whether a stage exists and belongs to a board.
	 *
	 * @param int $stage_id Stage ID.
	 * @param int $board_id Board ID.
	 * @return bool
	 */
	public static function stage_on_board( $stage_id, $board_id ) {
		$stage = KanbanWP_Stage::get( $stage_id );
		return $stage && (int) $stage->board_id === (int) $board_id;
	}

	/**
	 * IDs of a board's internal tasks (archived ones included).
	 *
	 * @param int $board_id Board ID.
	 * @return int[]
	 */
	public static function internal_ids( $board_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE board_id = %d AND internal = 1',
				KanbanWP_DB::table( 'tasks' ),
				absint( $board_id )
			)
		);
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Normalize an array of IDs to string-cast values.
	 *
	 * @param mixed $value Raw value.
	 * @return array
	 */
	protected static function id_list( $value ) {
		if ( is_string( $value ) ) {
			$value = self::decode_list( $value );
		}
		if ( ! is_array( $value ) ) {
			$value = array( $value );
		}
		$ids = array();
		foreach ( $value as $id ) {
			$id = absint( $id );
			if ( $id ) {
				$ids[] = (string) $id;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Decode a JSON-encoded list/object string; other strings pass through.
	 *
	 * @param mixed $value Raw value (arrays pass through).
	 * @return mixed Decoded array, or the original string when not JSON.
	 */
	protected static function maybe_decode( $value ) {
		return is_string( $value ) ? self::decode_list( $value ) : $value;
	}

	protected static function decode_list( $value ) {
		$decoded = json_decode( $value, true );
		return is_array( $decoded ) ? $decoded : $value;
	}

	/**
	 * Normalize an array of IDs to integers.
	 *
	 * @param mixed $value Raw value.
	 * @return array
	 */
	protected static function int_list( $value ) {
		if ( is_string( $value ) ) {
			$value = self::decode_list( $value );
		}
		if ( ! is_array( $value ) ) {
			$value = array( $value );
		}
		$ids = array();
		foreach ( $value as $id ) {
			$id = absint( $id );
			if ( $id ) {
				$ids[] = $id;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Sanitize a date value (Y-m-d, or a datetime whose date part is kept) or return null.
	 *
	 * @param mixed $value Raw value.
	 * @return string|null
	 */
	protected static function sanitize_date( $value ) {
		if ( null === $value || '' === $value ) {
			return null;
		}
		if ( ! is_scalar( $value ) ) {
			return null;
		}
		$value = sanitize_text_field( (string) $value );
		// Accept a datetime ("Y-m-d H:i:s" or ISO 8601) and keep the date part.
		if ( preg_match( '/^(\d{4}-\d{2}-\d{2})[ T]\d{2}:\d{2}/', $value, $m ) ) {
			$value = $m[1];
		}
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			$parts = explode( '-', $value );
			if ( checkdate( (int) $parts[1], (int) $parts[2], (int) $parts[0] ) ) {
				return $value;
			}
		}
		return null;
	}

	/**
	 * Decode JSON fields on a task row.
	 *
	 * @param stdClass|null $row Task row.
	 * @return stdClass|null
	 */
	protected static function decode_row( $row ) {
		if ( ! $row ) {
			return null;
		}
		foreach ( self::$json_fields as $field ) {
			$decoded     = KanbanWP_DB::maybe_json_decode( $row->$field );
			$row->$field = is_array( $decoded ) ? $decoded : array();
		}
		return $row;
	}
}
