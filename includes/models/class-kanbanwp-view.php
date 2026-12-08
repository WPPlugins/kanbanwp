<?php
/**
 * Saved view model.
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * CRUD and helpers for saved board views (filters, layouts).
 */
class KanbanWP_View {

	/**
	 * Create a saved view.
	 *
	 * @param array $data View fields (board_id, user_id and name required).
	 * @return int|WP_Error New view ID or WP_Error.
	 */
	public static function create( $data ) {
		global $wpdb;

		$board_id = isset( $data['board_id'] ) ? absint( $data['board_id'] ) : 0;
		$user_id  = isset( $data['user_id'] ) ? absint( $data['user_id'] ) : get_current_user_id();
		$name     = isset( $data['name'] ) ? sanitize_text_field( $data['name'] ) : '';

		if ( ! $board_id || ! KanbanWP_Board::get( $board_id ) ) {
			return new WP_Error( 'kanbanwp_view_no_board', __( 'A valid board is required.', 'kanbanwp' ) );
		}
		if ( '' === $name ) {
			return new WP_Error( 'kanbanwp_view_no_name', __( 'View name is required.', 'kanbanwp' ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table.
		$inserted = $wpdb->insert(
			KanbanWP_DB::table( 'views' ),
			array(
				'board_id'  => $board_id,
				'user_id'   => $user_id,
				'name'      => $name,
				'view_type' => isset( $data['view_type'] ) ? sanitize_key( $data['view_type'] ) : '',
				'filters'   => isset( $data['filters'] ) && is_array( $data['filters'] )
					? KanbanWP_DB::maybe_json_encode( $data['filters'] )
					: KanbanWP_DB::maybe_json_encode( array() ),
				'shared'    => isset( $data['shared'] ) ? (int) (bool) $data['shared'] : 0,
			),
			array( '%d', '%d', '%s', '%s', '%s', '%d' )
		);

		if ( false === $inserted ) {
			return new WP_Error( 'kanbanwp_view_create_failed', __( 'Could not create the view.', 'kanbanwp' ) );
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Get a view by ID.
	 *
	 * @param int $id View ID.
	 * @return stdClass|null
	 */
	public static function get( $id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d',
				KanbanWP_DB::table( 'views' ),
				absint( $id )
			)
		);

		return self::decode_row( $row );
	}

	/**
	 * Update a view.
	 *
	 * @param int   $id   View ID.
	 * @param array $data Fields to update.
	 * @return bool|WP_Error
	 */
	public static function update( $id, $data ) {
		global $wpdb;

		$id = absint( $id );
		if ( ! self::get( $id ) ) {
			return new WP_Error( 'kanbanwp_view_not_found', __( 'View not found.', 'kanbanwp' ) );
		}

		$fields  = array();
		$formats = array();

		if ( isset( $data['name'] ) ) {
			$fields['name'] = sanitize_text_field( $data['name'] );
			$formats[]      = '%s';
		}
		if ( isset( $data['view_type'] ) ) {
			$fields['view_type'] = sanitize_key( $data['view_type'] );
			$formats[]           = '%s';
		}
		if ( isset( $data['filters'] ) && is_array( $data['filters'] ) ) {
			$fields['filters'] = KanbanWP_DB::maybe_json_encode( $data['filters'] );
			$formats[]         = '%s';
		}
		if ( isset( $data['shared'] ) ) {
			$fields['shared'] = (int) (bool) $data['shared'];
			$formats[]        = '%d';
		}

		if ( empty( $fields ) ) {
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$updated = $wpdb->update(
			KanbanWP_DB::table( 'views' ),
			$fields,
			array( 'id' => $id ),
			$formats,
			array( '%d' )
		);

		return false !== $updated;
	}

	/**
	 * Delete a view.
	 *
	 * @param int $id View ID.
	 * @return bool
	 */
	public static function delete( $id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$deleted = $wpdb->delete(
			KanbanWP_DB::table( 'views' ),
			array( 'id' => absint( $id ) ),
			array( '%d' )
		);

		return false !== $deleted;
	}

	/**
	 * Get views visible to a user on a board: their own plus shared views.
	 *
	 * @param int $board_id Board ID.
	 * @param int $user_id  User ID. Defaults to the current user.
	 * @return array
	 */
	public static function for_board_user( $board_id, $user_id = 0 ) {
		global $wpdb;

		$user_id = $user_id ? absint( $user_id ) : get_current_user_id();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE board_id = %d AND ( user_id = %d OR shared = 1 ) ORDER BY name ASC',
				KanbanWP_DB::table( 'views' ),
				absint( $board_id ),
				$user_id
			)
		);

		$views = array();
		foreach ( (array) $rows as $row ) {
			$views[] = self::decode_row( $row );
		}
		return $views;
	}

	/**
	 * Decode JSON fields on a view row.
	 *
	 * @param stdClass|null $row View row.
	 * @return stdClass|null
	 */
	protected static function decode_row( $row ) {
		if ( ! $row ) {
			return null;
		}
		$filters      = KanbanWP_DB::maybe_json_decode( $row->filters );
		$row->filters = is_array( $filters ) ? $filters : array();
		return $row;
	}
}
