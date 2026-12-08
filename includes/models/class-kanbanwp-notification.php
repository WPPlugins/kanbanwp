<?php
/**
 * Notification model.
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * CRUD and helpers for in-app user notifications.
 */
class KanbanWP_Notification {

	/**
	 * Create a notification.
	 *
	 * @param array $data Notification fields (user_id and title required).
	 * @return int|WP_Error New notification ID or WP_Error.
	 */
	public static function create( $data ) {
		global $wpdb;

		$user_id = isset( $data['user_id'] ) ? absint( $data['user_id'] ) : 0;
		$title   = isset( $data['title'] ) ? sanitize_text_field( $data['title'] ) : '';

		if ( ! $user_id ) {
			return new WP_Error( 'kanbanwp_notification_no_user', __( 'A valid user is required.', 'kanbanwp' ) );
		}
		if ( '' === $title ) {
			return new WP_Error( 'kanbanwp_notification_no_title', __( 'Notification title is required.', 'kanbanwp' ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table.
		$inserted = $wpdb->insert(
			KanbanWP_DB::table( 'notifications' ),
			array(
				'user_id'    => $user_id,
				'type'       => isset( $data['type'] ) ? sanitize_key( $data['type'] ) : '',
				'title'      => $title,
				'body'       => isset( $data['body'] ) ? wp_kses_post( $data['body'] ) : '',
				'link'       => isset( $data['link'] ) ? esc_url_raw( $data['link'] ) : '',
				'seen'       => isset( $data['seen'] ) ? (int) (bool) $data['seen'] : 0,
				'created_at' => KanbanWP_DB::now(),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%d', '%s' )
		);

		if ( false === $inserted ) {
			return new WP_Error( 'kanbanwp_notification_create_failed', __( 'Could not create the notification.', 'kanbanwp' ) );
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Get notifications for a user, newest first.
	 *
	 * Args: seen (0|1|null for all), limit, offset.
	 *
	 * @param int   $user_id User ID.
	 * @param array $args    Query args.
	 * @return array
	 */
	public static function for_user( $user_id, $args = array() ) {
		global $wpdb;

		$args = wp_parse_args(
			$args,
			array(
				'seen'   => null,
				'limit'  => 50,
				'offset' => 0,
			)
		);

		$all_seen = null === $args['seen'] ? 1 : 0;
		$limit    = (int) $args['limit'];

		// No limit: every row from the first, as before (the offset only pages a limited list).
		$offset = $limit > 0 ? max( 0, (int) $args['offset'] ) : 0;
		$limit  = $limit > 0 ? $limit : PHP_INT_MAX;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE user_id = %d AND ( %d = 1 OR seen = %d ) ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d',
				KanbanWP_DB::table( 'notifications' ),
				absint( $user_id ),
				$all_seen,
				(int) (bool) $args['seen'],
				$limit,
				$offset
			)
		);
	}

	/**
	 * Mark a single notification as read.
	 *
	 * @param int $id      Notification ID.
	 * @param int $user_id Owner user ID.
	 * @return bool False when the notification doesn't exist or isn't the user's.
	 */
	public static function mark_read( $id, $user_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$owned = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE id = %d AND user_id = %d',
				KanbanWP_DB::table( 'notifications' ),
				absint( $id ),
				absint( $user_id )
			)
		);
		if ( ! (int) $owned ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$updated = $wpdb->update(
			KanbanWP_DB::table( 'notifications' ),
			array( 'seen' => 1 ),
			array(
				'id'      => absint( $id ),
				'user_id' => absint( $user_id ),
			),
			array( '%d' ),
			array( '%d', '%d' )
		);

		return false !== $updated;
	}

	/**
	 * Mark all of a user's notifications as read.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function mark_all_read( $user_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$updated = $wpdb->update(
			KanbanWP_DB::table( 'notifications' ),
			array( 'seen' => 1 ),
			array( 'user_id' => absint( $user_id ) ),
			array( '%d' ),
			array( '%d' )
		);

		return false !== $updated;
	}

	/**
	 * Count a user's unread notifications.
	 *
	 * @param int $user_id User ID.
	 * @return int
	 */
	public static function unread_count( $user_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE user_id = %d AND seen = 0',
				KanbanWP_DB::table( 'notifications' ),
				absint( $user_id )
			)
		);
	}
}
