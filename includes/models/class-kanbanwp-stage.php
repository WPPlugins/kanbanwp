<?php
/**
 * Stage model.
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * CRUD and helpers for board stages (columns).
 */
class KanbanWP_Stage {

	/**
	 * Create a stage.
	 *
	 * @param array $data Stage fields (board_id and name required).
	 * @return int|WP_Error New stage ID or WP_Error.
	 */
	public static function create( $data ) {
		global $wpdb;

		$board_id = isset( $data['board_id'] ) ? absint( $data['board_id'] ) : 0;
		$name     = isset( $data['name'] ) ? sanitize_text_field( $data['name'] ) : '';

		if ( ! $board_id || ! KanbanWP_Board::get( $board_id ) ) {
			return new WP_Error( 'kanbanwp_stage_no_board', __( 'A valid board is required.', 'kanbanwp' ) );
		}
		if ( '' === $name ) {
			return new WP_Error( 'kanbanwp_stage_no_name', __( 'Stage name is required.', 'kanbanwp' ) );
		}

		$position = isset( $data['position'] ) ? (int) $data['position'] : self::next_position( $board_id );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table.
		$inserted = $wpdb->insert(
			KanbanWP_DB::table( 'stages' ),
			array(
				'board_id'   => $board_id,
				'name'       => $name,
				'position'   => $position,
				'wip_limit'  => isset( $data['wip_limit'] ) ? absint( $data['wip_limit'] ) : 0,
				'color'      => isset( $data['color'] ) ? sanitize_text_field( $data['color'] ) : '',
				'automation' => isset( $data['automation'] ) && is_array( $data['automation'] )
					? KanbanWP_DB::maybe_json_encode( $data['automation'] )
					: KanbanWP_DB::maybe_json_encode( array() ),
				'archived'   => 0,
			),
			array( '%d', '%s', '%d', '%d', '%s', '%s', '%d' )
		);

		if ( false === $inserted ) {
			return new WP_Error( 'kanbanwp_stage_create_failed', __( 'Could not create the stage.', 'kanbanwp' ) );
		}

		$stage_id = (int) $wpdb->insert_id;

		// A new last stage becomes the done stage.
		KanbanWP_Task::recompute_completed( $board_id );

		return $stage_id;
	}

	/**
	 * Get a stage by ID.
	 *
	 * @param int $id Stage ID.
	 * @return stdClass|null
	 */
	public static function get( $id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d',
				KanbanWP_DB::table( 'stages' ),
				absint( $id )
			)
		);

		return self::decode_row( $row );
	}

	/**
	 * Update a stage.
	 *
	 * @param int   $id   Stage ID.
	 * @param array $data Fields to update.
	 * @return bool|WP_Error
	 */
	public static function update( $id, $data ) {
		global $wpdb;

		$id    = absint( $id );
		$stage = self::get( $id );
		if ( ! $stage ) {
			return new WP_Error( 'kanbanwp_stage_not_found', __( 'Stage not found.', 'kanbanwp' ) );
		}

		$fields  = array();
		$formats = array();

		if ( isset( $data['name'] ) ) {
			$fields['name'] = sanitize_text_field( $data['name'] );
			$formats[]      = '%s';
		}
		if ( isset( $data['position'] ) ) {
			$fields['position'] = (int) $data['position'];
			$formats[]          = '%d';
		}
		if ( isset( $data['wip_limit'] ) ) {
			$fields['wip_limit'] = absint( $data['wip_limit'] );
			$formats[]           = '%d';
		}
		if ( isset( $data['color'] ) ) {
			$fields['color'] = sanitize_text_field( $data['color'] );
			$formats[]       = '%s';
		}
		if ( isset( $data['automation'] ) && is_array( $data['automation'] ) ) {
			$fields['automation'] = KanbanWP_DB::maybe_json_encode( $data['automation'] );
			$formats[]            = '%s';
		}
		if ( isset( $data['archived'] ) ) {
			$fields['archived'] = (int) (bool) $data['archived'];
			$formats[]          = '%d';
		}

		if ( empty( $fields ) ) {
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$updated = $wpdb->update(
			KanbanWP_DB::table( 'stages' ),
			$fields,
			array( 'id' => $id ),
			$formats,
			array( '%d' )
		);

		// Position or archive changes can change which stage is the done stage.
		if ( isset( $fields['position'] ) || isset( $fields['archived'] ) ) {
			KanbanWP_Task::recompute_completed( (int) $stage->board_id );
		}

		return false !== $updated;
	}

	/**
	 * Delete a stage.
	 *
	 * Tasks in the deleted stage are moved to the board's first remaining
	 * stage so no data is lost.
	 *
	 * @param int $id Stage ID.
	 * @return bool
	 */
	public static function delete( $id ) {
		global $wpdb;

		$id    = absint( $id );
		$stage = self::get( $id );
		if ( ! $stage ) {
			return false;
		}

		$remaining = array();
		foreach ( self::for_board( (int) $stage->board_id ) as $sibling ) {
			if ( (int) $sibling->id !== $id ) {
				$remaining[] = $sibling;
			}
		}

		if ( ! empty( $remaining ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
			$wpdb->update(
				KanbanWP_DB::table( 'tasks' ),
				array( 'stage_id' => (int) $remaining[0]->id ),
				array( 'stage_id' => $id ),
				array( '%d' ),
				array( '%d' )
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$wpdb->delete( KanbanWP_DB::table( 'stages' ), array( 'id' => $id ), array( '%d' ) );

		// Renumber the remaining stages.
		$ordered = array();
		foreach ( $remaining as $sibling ) {
			$ordered[] = (int) $sibling->id;
		}
		self::reorder( (int) $stage->board_id, $ordered );

		return true;
	}

	/**
	 * Get all stages for a board, ordered by position.
	 *
	 * @param int $board_id Board ID.
	 * @return array
	 */
	public static function for_board( $board_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE board_id = %d AND archived = 0 ORDER BY position ASC, id ASC',
				KanbanWP_DB::table( 'stages' ),
				absint( $board_id )
			)
		);

		$stages = array();
		foreach ( (array) $rows as $row ) {
			$stages[] = self::decode_row( $row );
		}
		return $stages;
	}

	/**
	 * Reorder stages on a board.
	 *
	 * @param int   $board_id    Board ID.
	 * @param array $ordered_ids Stage IDs in the desired order.
	 * @return bool
	 */
	public static function reorder( $board_id, $ordered_ids ) {
		global $wpdb;

		$board_id = absint( $board_id );
		$position = 0;

		foreach ( (array) $ordered_ids as $stage_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
			$wpdb->update(
				KanbanWP_DB::table( 'stages' ),
				array( 'position' => $position ),
				array(
					'id'       => absint( $stage_id ),
					'board_id' => $board_id,
				),
				array( '%d' ),
				array( '%d', '%d' )
			);
			++$position;
		}

		KanbanWP_Task::recompute_completed( $board_id );

		return true;
	}

	/**
	 * Count non-archived tasks in a stage.
	 *
	 * @param int  $stage_id Stage ID.
	 * @param bool $include_internal Whether to count internal tasks.
	 * @return int
	 */
	public static function count_tasks( $stage_id, $include_internal = true ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE stage_id = %d AND archived = 0 AND ( %d = 1 OR internal = 0 )',
				KanbanWP_DB::table( 'tasks' ),
				absint( $stage_id ),
				$include_internal ? 1 : 0
			)
		);
	}

	/**
	 * Next free position value on a board.
	 *
	 * @param int $board_id Board ID.
	 * @return int
	 */
	public static function next_position( $board_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$max = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT MAX(position) FROM %i WHERE board_id = %d',
				KanbanWP_DB::table( 'stages' ),
				absint( $board_id )
			)
		);

		return null === $max ? 0 : (int) $max + 1;
	}

	/**
	 * Decode JSON fields on a stage row.
	 *
	 * @param stdClass|null $row Stage row.
	 * @return stdClass|null
	 */
	protected static function decode_row( $row ) {
		if ( ! $row ) {
			return null;
		}
		$row->automation = KanbanWP_DB::maybe_json_decode( $row->automation );
		if ( ! is_array( $row->automation ) ) {
			$row->automation = array();
		}
		return $row;
	}
}
