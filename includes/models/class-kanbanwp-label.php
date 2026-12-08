<?php
/**
 * Label model.
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * CRUD and helpers for board labels.
 */
class KanbanWP_Label {

	/**
	 * Color for labels created without one (AI text-to-tasks, CSV import).
	 */
	const DEFAULT_COLOR = '#64748b';

	/**
	 * A hex color, or the default when the value is empty or not a hex color.
	 * The color is printed into a style attribute, so nothing else is kept.
	 *
	 * @param mixed $color Raw value.
	 * @return string
	 */
	public static function clean_color( $color ) {
		$hex = is_string( $color ) ? sanitize_hex_color( trim( $color ) ) : '';
		return $hex ? $hex : self::DEFAULT_COLOR;
	}

	/**
	 * Create a label.
	 *
	 * @param array $data Label fields (board_id and name required).
	 * @return int|WP_Error New label ID or WP_Error.
	 */
	public static function create( $data ) {
		global $wpdb;

		$board_id = isset( $data['board_id'] ) ? absint( $data['board_id'] ) : 0;
		$name     = isset( $data['name'] ) ? sanitize_text_field( $data['name'] ) : '';

		if ( ! $board_id || ! KanbanWP_Board::get( $board_id ) ) {
			return new WP_Error( 'kanbanwp_label_no_board', __( 'A valid board is required.', 'kanbanwp' ) );
		}
		if ( '' === $name ) {
			return new WP_Error( 'kanbanwp_label_no_name', __( 'Label name is required.', 'kanbanwp' ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table.
		$inserted = $wpdb->insert(
			KanbanWP_DB::table( 'labels' ),
			array(
				'board_id' => $board_id,
				'name'     => $name,
				'color'    => self::clean_color( isset( $data['color'] ) ? $data['color'] : '' ),
			),
			array( '%d', '%s', '%s' )
		);

		if ( false === $inserted ) {
			return new WP_Error( 'kanbanwp_label_create_failed', __( 'Could not create the label.', 'kanbanwp' ) );
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Get a label by ID.
	 *
	 * @param int $id Label ID.
	 * @return stdClass|null
	 */
	public static function get( $id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		return $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d',
				KanbanWP_DB::table( 'labels' ),
				absint( $id )
			)
		);
	}

	/**
	 * Update a label.
	 *
	 * @param int   $id   Label ID.
	 * @param array $data Fields to update.
	 * @return bool|WP_Error
	 */
	public static function update( $id, $data ) {
		global $wpdb;

		$id = absint( $id );
		if ( ! self::get( $id ) ) {
			return new WP_Error( 'kanbanwp_label_not_found', __( 'Label not found.', 'kanbanwp' ) );
		}

		$fields  = array();
		$formats = array();

		if ( isset( $data['name'] ) ) {
			$fields['name'] = sanitize_text_field( $data['name'] );
			$formats[]      = '%s';
		}
		if ( isset( $data['color'] ) && is_string( $data['color'] ) && sanitize_hex_color( $data['color'] ) ) {
			$fields['color'] = sanitize_hex_color( $data['color'] );
			$formats[]       = '%s';
		}

		if ( empty( $fields ) ) {
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$updated = $wpdb->update(
			KanbanWP_DB::table( 'labels' ),
			$fields,
			array( 'id' => $id ),
			$formats,
			array( '%d' )
		);

		return false !== $updated;
	}

	/**
	 * Delete a label.
	 *
	 * @param int $id Label ID.
	 * @return bool
	 */
	public static function delete( $id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$deleted = $wpdb->delete(
			KanbanWP_DB::table( 'labels' ),
			array( 'id' => absint( $id ) ),
			array( '%d' )
		);

		return false !== $deleted;
	}

	/**
	 * Get all labels for a board.
	 *
	 * @param int $board_id Board ID.
	 * @return array
	 */
	public static function for_board( $board_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE board_id = %d ORDER BY name ASC',
				KanbanWP_DB::table( 'labels' ),
				absint( $board_id )
			)
		);
	}
}
