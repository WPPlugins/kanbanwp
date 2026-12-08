<?php
/**
 * Comment model.
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * CRUD and helpers for task comments.
 */
class KanbanWP_Comment {

	/**
	 * Create a comment.
	 *
	 * @param array $data Comment fields (task_id and content required).
	 * @return int|WP_Error New comment ID or WP_Error.
	 */
	public static function create( $data ) {
		global $wpdb;

		$task_id = isset( $data['task_id'] ) ? absint( $data['task_id'] ) : 0;
		$content = isset( $data['content'] ) ? wp_kses_post( $data['content'] ) : '';

		if ( ! $task_id || ! KanbanWP_Task::get( $task_id ) ) {
			return new WP_Error( 'kanbanwp_comment_no_task', __( 'A valid task is required.', 'kanbanwp' ) );
		}
		if ( '' === trim( wp_strip_all_tags( $content ) ) ) {
			return new WP_Error( 'kanbanwp_comment_no_content', __( 'Comment content is required.', 'kanbanwp' ) );
		}

		$mentions = array();
		if ( isset( $data['mentions'] ) && is_array( $data['mentions'] ) ) {
			foreach ( $data['mentions'] as $user_id ) {
				$user_id = absint( $user_id );
				if ( $user_id ) {
					$mentions[] = $user_id;
				}
			}
			$mentions = array_values( array_unique( $mentions ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table.
		$inserted = $wpdb->insert(
			KanbanWP_DB::table( 'comments' ),
			array(
				'task_id'    => $task_id,
				'user_id'    => isset( $data['user_id'] ) ? absint( $data['user_id'] ) : get_current_user_id(),
				'content'    => $content,
				'mentions'   => KanbanWP_DB::maybe_json_encode( $mentions ),
				'internal'   => isset( $data['internal'] ) ? (int) (bool) $data['internal'] : 0,
				'created_at' => KanbanWP_DB::now(),
				'updated_at' => KanbanWP_DB::now(),
			),
			array( '%d', '%d', '%s', '%s', '%d', '%s', '%s' )
		);

		if ( false === $inserted ) {
			return new WP_Error( 'kanbanwp_comment_create_failed', __( 'Could not create the comment.', 'kanbanwp' ) );
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Get a comment by ID.
	 *
	 * @param int $id Comment ID.
	 * @return stdClass|null
	 */
	public static function get( $id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d',
				KanbanWP_DB::table( 'comments' ),
				absint( $id )
			)
		);

		return self::decode_row( $row );
	}

	/**
	 * Update a comment.
	 *
	 * @param int   $id   Comment ID.
	 * @param array $data Fields to update (content, mentions, internal).
	 * @return bool|WP_Error
	 */
	public static function update( $id, $data ) {
		global $wpdb;

		$id = absint( $id );
		if ( ! self::get( $id ) ) {
			return new WP_Error( 'kanbanwp_comment_not_found', __( 'Comment not found.', 'kanbanwp' ) );
		}

		$fields  = array();
		$formats = array();

		if ( isset( $data['content'] ) ) {
			$fields['content'] = wp_kses_post( (string) $data['content'] );
			$formats[]         = '%s';
		}
		if ( isset( $data['mentions'] ) && is_array( $data['mentions'] ) ) {
			$mentions = array();
			foreach ( $data['mentions'] as $user_id ) {
				$user_id = absint( $user_id );
				if ( $user_id ) {
					$mentions[] = $user_id;
				}
			}
			$fields['mentions'] = KanbanWP_DB::maybe_json_encode( array_values( array_unique( $mentions ) ) );
			$formats[]          = '%s';
		}
		if ( isset( $data['internal'] ) ) {
			$fields['internal'] = (int) (bool) $data['internal'];
			$formats[]          = '%d';
		}

		if ( empty( $fields ) ) {
			return true;
		}

		$fields['updated_at'] = KanbanWP_DB::now();
		$formats[]            = '%s';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$updated = $wpdb->update(
			KanbanWP_DB::table( 'comments' ),
			$fields,
			array( 'id' => $id ),
			$formats,
			array( '%d' )
		);

		return false !== $updated;
	}

	/**
	 * Delete a comment.
	 *
	 * @param int $id Comment ID.
	 * @return bool
	 */
	public static function delete( $id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$deleted = $wpdb->delete(
			KanbanWP_DB::table( 'comments' ),
			array( 'id' => absint( $id ) ),
			array( '%d' )
		);

		return false !== $deleted;
	}

	/**
	 * Get comments for a task, oldest first.
	 *
	 * @param int  $task_id         Task ID.
	 * @param bool $include_internal Whether to include internal-only comments.
	 * @return array
	 */
	public static function for_task( $task_id, $include_internal = true ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// Internal comments are left out unless $include_internal is set.
				'SELECT * FROM %i WHERE task_id = %d AND ( %d = 1 OR internal = 0 ) ORDER BY created_at ASC, id ASC',
				KanbanWP_DB::table( 'comments' ),
				absint( $task_id ),
				$include_internal ? 1 : 0
			)
		);

		$comments = array();
		foreach ( (array) $rows as $row ) {
			$comments[] = self::decode_row( $row );
		}
		return $comments;
	}

	/**
	 * IDs of internal comments on a board's tasks.
	 *
	 * @param int $board_id Board ID.
	 * @return int[]
	 */
	public static function internal_ids_for_board( $board_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom tables.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT c.id FROM %i c INNER JOIN %i t ON t.id = c.task_id WHERE t.board_id = %d AND c.internal = 1',
				KanbanWP_DB::table( 'comments' ),
				KanbanWP_DB::table( 'tasks' ),
				absint( $board_id )
			)
		);
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Decode JSON fields on a comment row.
	 *
	 * @param stdClass|null $row Comment row.
	 * @return stdClass|null
	 */
	protected static function decode_row( $row ) {
		if ( ! $row ) {
			return null;
		}
		$mentions      = KanbanWP_DB::maybe_json_decode( $row->mentions );
		$row->mentions = is_array( $mentions ) ? $mentions : array();
		return $row;
	}
}
