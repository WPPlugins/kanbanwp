<?php
/**
 * KanbanWP — Recurring tasks.
 *
 * Finds tasks whose recurring schedule is due (next_run <= today) and
 * duplicates them with shifted dates, then advances the schedule.
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Daily cron job that copies due recurring tasks and moves their schedule on.
 */
class KanbanWP_Recurring {

	const CRON_HOOK = 'kanbanwp_recurring_tasks';

	/**
	 * Schedule the daily run. Runs on init, not plugins_loaded: scheduling
	 * reads the cron_schedules filter, and other plugins (e.g. WooCommerce)
	 * translate their schedule labels there, which must not happen before init.
	 */
	public static function maybe_schedule() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time(), 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Interval string for a frequency.
	 *
	 * @param string $frequency daily|weekly|monthly
	 * @return string strtotime-compatible interval, e.g. '+1 day'.
	 */
	public static function interval_for( $frequency ) {
		switch ( $frequency ) {
			case 'weekly':
				return '+1 week';
			case 'monthly':
				return '+1 month';
			case 'daily':
			default:
				return '+1 day';
		}
	}

	/**
	 * All non-archived tasks whose recurring next_run is today or earlier.
	 *
	 * @return array List of task rows (assoc).
	 */
	public static function due_tasks() {
		global $wpdb;
		$table = $wpdb->prefix . 'kwp_tasks';
		// Task::create() stores '[]' when a task has no schedule; a schedule is
		// stored as JSON with a "frequency" key, so only load those rows.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE archived = %d AND recurring LIKE %s',
				$table,
				0,
				'%' . $wpdb->esc_like( '"frequency"' ) . '%'
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) ) {
			return array();
		}
		$today = current_time( 'Y-m-d' );
		$due   = array();
		foreach ( $rows as $row ) {
			$rec = json_decode( $row['recurring'], true );
			if ( ! is_array( $rec ) || empty( $rec['frequency'] ) || empty( $rec['next_run'] ) ) {
				continue;
			}
			if ( ! in_array( $rec['frequency'], array( 'daily', 'weekly', 'monthly' ), true ) ) {
				continue;
			}
			if ( substr( $rec['next_run'], 0, 10 ) <= $today ) {
				$due[] = $row;
			}
		}
		return $due;
	}

	/**
	 * Cron handler: duplicate due recurring tasks and advance their schedules.
	 */
	public static function run() {
		foreach ( self::due_tasks() as $task ) {
			self::spawn_next( (int) $task['id'], $task );
		}
	}

	/**
	 * Duplicate a recurring task and advance the original's next_run.
	 *
	 * @param int   $task_id Task id.
	 * @param array $task    Task row (assoc).
	 * @return int|false New task id or false on failure.
	 */
	public static function spawn_next( $task_id, $task = null ) {
		if ( null === $task ) {
			$task = KanbanWP_Task::get( absint( $task_id ) );
		}
		// Task::get() returns an object with decoded JSON fields; the cron
		// passes a raw row array. Work on a raw row array either way.
		if ( is_object( $task ) ) {
			$task = (array) $task;
		}
		if ( ! is_array( $task ) || ! empty( $task['archived'] ) ) {
			return false;
		}
		foreach ( array( 'recurring', 'checklist' ) as $json_key ) {
			if ( isset( $task[ $json_key ] ) && is_array( $task[ $json_key ] ) ) {
				$task[ $json_key ] = wp_json_encode( $task[ $json_key ] );
			}
		}
		if ( empty( $task['board_id'] ) ) {
			return false;
		}
		$rec = json_decode( isset( $task['recurring'] ) ? $task['recurring'] : '', true );
		if ( ! is_array( $rec ) || empty( $rec['frequency'] ) || empty( $rec['next_run'] ) ) {
			return false;
		}
		$interval = self::interval_for( $rec['frequency'] );

		// Build the duplicate: same fields, fresh identity, checklist reset,
		// dates shifted forward by the interval.
		// The copy is a plain task: the original keeps the schedule (otherwise
		// every copy would spawn its own copies), and post links stay on the
		// original.
		$copy = $task;
		unset( $copy['id'], $copy['created_at'], $copy['updated_at'], $copy['completed_at'], $copy['recurring'], $copy['post_id'] );
		$copy['archived'] = 0;

		$checklist = json_decode( isset( $task['checklist'] ) ? $task['checklist'] : '', true );
		if ( is_array( $checklist ) ) {
			foreach ( $checklist as &$item ) {
				if ( is_array( $item ) ) {
					$item['done'] = 0;
					$item['id']   = uniqid( 'cl' );
				}
			}
			unset( $item );
			$copy['checklist'] = wp_json_encode( array_values( $checklist ) );
		}

		// The original keeps its own dates, so copy number N (counting from 1)
		// is due N intervals after it. 'copies' counts the intervals passed so far.
		$copies = isset( $rec['copies'] ) ? max( 0, (int) $rec['copies'] ) : 0;
		foreach ( array( 'due_date', 'start_date' ) as $field ) {
			if ( ! empty( $task[ $field ] ) && ( $ts = strtotime( $task[ $field ] ) ) ) {
				for ( $i = 0; $i <= $copies; $i++ ) {
					$ts = strtotime( $interval, $ts );
				}
				$copy[ $field ] = gmdate( 'Y-m-d', $ts );
			}
		}

		$copy['position'] = KanbanWP_Task::next_position( (int) $task['stage_id'] );

		$result = KanbanWP_Task::create( $copy );
		// create() returns int|WP_Error; absint() of a WP_Error would be 1.
		$new_id = is_wp_error( $result ) ? 0 : absint( $result );
		if ( ! $new_id ) {
			return false;
		}

		// Advance the schedule past today (catch up if several runs were missed).
		$today = current_time( 'Y-m-d' );
		$next  = substr( $rec['next_run'], 0, 10 );
		$steps = 0;
		while ( $next <= $today && $steps < 366 ) {
			$next = gmdate( 'Y-m-d', strtotime( $interval, strtotime( $next ) ) );
			++$steps;
		}
		$rec['next_run'] = $next;
		$rec['copies']   = $copies + max( 1, $steps );
		KanbanWP_Task::update( $task_id, array( 'recurring' => wp_json_encode( $rec ) ) );

		$board_id = (int) $task['board_id'];
		if ( class_exists( 'KanbanWP_Rest' ) ) {
			KanbanWP_Rest::log_activity(
				$board_id,
				'task.recurring',
				$new_id,
				array(
					'from_task' => $task_id,
					'frequency' => $rec['frequency'],
				)
			);
		}
		$new_task = KanbanWP_Task::get( $new_id );
		do_action( 'kanbanwp_task_created', $new_id, $new_task ? $new_task : array( 'id' => $new_id ) );

		return $new_id;
	}
}

add_action( 'init', array( 'KanbanWP_Recurring', 'maybe_schedule' ) );
add_action( KanbanWP_Recurring::CRON_HOOK, array( 'KanbanWP_Recurring', 'run' ) );
