<?php
/**
 * Webhook model.
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * CRUD and helpers for outgoing board webhooks.
 */
class KanbanWP_Webhook {

	/**
	 * Create a webhook.
	 *
	 * @param array $data Webhook fields (board_id and url required).
	 * @return int|WP_Error New webhook ID or WP_Error.
	 */
	public static function create( $data ) {
		global $wpdb;

		$board_id = isset( $data['board_id'] ) ? absint( $data['board_id'] ) : 0;
		$url      = isset( $data['url'] ) ? esc_url_raw( $data['url'] ) : '';

		// board_id 0 is a site-wide webhook: it gets events from every board.
		// Only plugin admins may create one.
		$site_wide = ( 0 === $board_id && current_user_can( 'kanbanwp_manage' ) );
		if ( ! $site_wide && ( ! $board_id || ! KanbanWP_Board::get( $board_id ) ) ) {
			return new WP_Error( 'kanbanwp_webhook_no_board', __( 'A valid board is required.', 'kanbanwp' ) );
		}
		if ( '' === $url ) {
			return new WP_Error( 'kanbanwp_webhook_no_url', __( 'A valid webhook URL is required.', 'kanbanwp' ) );
		}

		$events = array();
		if ( isset( $data['events'] ) && is_array( $data['events'] ) ) {
			foreach ( $data['events'] as $event ) {
				$event = '*' === $event ? '*' : sanitize_key( $event );
				if ( '' !== $event ) {
					$events[] = $event;
				}
			}
			$events = array_values( array_unique( $events ) );
		}

		// Every event is sent to every webhook of the board, so keep the
		// number per board small and don't send the same URL twice.
		$existing = self::for_board( $board_id );
		if ( count( $existing ) >= self::max_per_board() ) {
			return new WP_Error(
				'kanbanwp_webhook_limit',
				/* translators: %d: maximum number of webhooks per board. */
				sprintf( __( 'A board can have at most %d webhooks.', 'kanbanwp' ), self::max_per_board() ),
				array( 'status' => 400 )
			);
		}
		foreach ( $existing as $hook ) {
			if ( $hook->url === $url ) {
				return new WP_Error( 'kanbanwp_webhook_duplicate', __( 'This board already has a webhook for that URL.', 'kanbanwp' ), array( 'status' => 400 ) );
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table.
		$inserted = $wpdb->insert(
			KanbanWP_DB::table( 'webhooks' ),
			array(
				'board_id'   => $board_id,
				'url'        => $url,
				'events'     => KanbanWP_DB::maybe_json_encode( $events ),
				'secret'     => isset( $data['secret'] ) ? preg_replace( '/[^\x21-\x7E]/', '', (string) $data['secret'] ) : '',
				'active'     => isset( $data['active'] ) ? (int) (bool) $data['active'] : 1,
				// The person who chose the URL. Deliveries stop when they
				// lose the right to manage the board.
				'created_by' => get_current_user_id(),
			),
			array( '%d', '%s', '%s', '%s', '%d', '%d' )
		);

		if ( false === $inserted ) {
			return new WP_Error( 'kanbanwp_webhook_create_failed', __( 'Could not create the webhook.', 'kanbanwp' ) );
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Get a webhook by ID.
	 *
	 * @param int $id Webhook ID.
	 * @return stdClass|null
	 */
	public static function get( $id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d',
				KanbanWP_DB::table( 'webhooks' ),
				absint( $id )
			)
		);

		return self::decode_row( $row );
	}

	/**
	 * Update a webhook.
	 *
	 * @param int   $id   Webhook ID.
	 * @param array $data Fields to update.
	 * @return bool|WP_Error
	 */
	public static function update( $id, $data ) {
		global $wpdb;

		$id = absint( $id );
		if ( ! self::get( $id ) ) {
			return new WP_Error( 'kanbanwp_webhook_not_found', __( 'Webhook not found.', 'kanbanwp' ) );
		}

		$fields  = array();
		$formats = array();

		if ( isset( $data['board_id'] ) ) {
			$board_id = absint( $data['board_id'] );
			// Board 0 = site-wide, for plugin admins only.
			$site_wide = ( 0 === $board_id && current_user_can( 'kanbanwp_manage' ) );
			if ( ! $site_wide && ( ! $board_id || ! KanbanWP_Board::get( $board_id ) ) ) {
				return new WP_Error( 'kanbanwp_webhook_no_board', __( 'A valid board is required.', 'kanbanwp' ) );
			}
			$fields['board_id'] = $board_id;
			$formats[]          = '%d';
		}
		if ( isset( $data['url'] ) ) {
			$fields['url'] = esc_url_raw( $data['url'] );
			$formats[]     = '%s';
		}
		if ( isset( $data['events'] ) && is_array( $data['events'] ) ) {
			$events = array();
			foreach ( $data['events'] as $event ) {
				$event = '*' === $event ? '*' : sanitize_key( $event );
				if ( '' !== $event ) {
					$events[] = $event;
				}
			}
			$fields['events'] = KanbanWP_DB::maybe_json_encode( array_values( array_unique( $events ) ) );
			$formats[]        = '%s';
		}
		if ( isset( $data['secret'] ) ) {
			$fields['secret'] = preg_replace( '/[^\x21-\x7E]/', '', (string) $data['secret'] );
			$formats[]        = '%s';
		}
		if ( isset( $data['active'] ) ) {
			$fields['active'] = (int) (bool) $data['active'];
			$formats[]        = '%d';
		}

		if ( empty( $fields ) ) {
			return true;
		}

		// Whoever sets the URL or turns the webhook on now owns it, so a
		// webhook turned off because its owner lost access can be turned on
		// again by a current board admin.
		if ( get_current_user_id() && ( isset( $fields['url'] ) || ! empty( $fields['active'] ) ) ) {
			$fields['created_by'] = get_current_user_id();
			$formats[]            = '%d';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$updated = $wpdb->update(
			KanbanWP_DB::table( 'webhooks' ),
			$fields,
			array( 'id' => $id ),
			$formats,
			array( '%d' )
		);

		return false !== $updated;
	}

	/**
	 * Delete a webhook.
	 *
	 * @param int $id Webhook ID.
	 * @return bool
	 */
	public static function delete( $id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$deleted = $wpdb->delete(
			KanbanWP_DB::table( 'webhooks' ),
			array( 'id' => absint( $id ) ),
			array( '%d' )
		);

		return false !== $deleted;
	}

	/**
	 * Get all webhooks for a board.
	 *
	 * @param int $board_id Board ID.
	 * @return array
	 */
	public static function for_board( $board_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE board_id = %d ORDER BY id ASC',
				KanbanWP_DB::table( 'webhooks' ),
				absint( $board_id )
			)
		);

		$webhooks = array();
		foreach ( (array) $rows as $row ) {
			$webhooks[] = self::decode_row( $row );
		}
		return $webhooks;
	}

	/**
	 * Most webhooks one board (or the site-wide list) may have.
	 *
	 * @return int
	 */
	public static function max_per_board() {
		/**
		 * Filters the most webhooks a board may have.
		 *
		 * @param int $max Default 10.
		 */
		return max( 1, absint( apply_filters( 'kanbanwp_max_webhooks_per_board', 10 ) ) );
	}

	/**
	 * Whether the person who added a webhook may still manage its board.
	 *
	 * Webhooks saved before 1.0.11 have no owner (created_by 0) and keep
	 * working.
	 *
	 * @param object $hook Webhook row.
	 * @return bool
	 */
	public static function owner_still_allowed( $hook ) {
		$owner = isset( $hook->created_by ) ? absint( $hook->created_by ) : 0;
		if ( ! $owner ) {
			return true;
		}
		if ( ! get_userdata( $owner ) ) {
			return false;
		}
		if ( 0 === (int) $hook->board_id ) {
			return user_can( $owner, 'kanbanwp_manage' );
		}
		return KanbanWP_Capabilities::user_can_board( $owner, (int) $hook->board_id, 'manage' );
	}

	/**
	 * Turn off the webhooks a user added, optionally on one board only.
	 *
	 * @param int $user_id  User ID.
	 * @param int $board_id Board ID, or 0 for all boards.
	 */
	public static function deactivate_for_user( $user_id, $board_id = 0 ) {
		global $wpdb;

		$user_id = absint( $user_id );
		if ( ! $user_id ) {
			return;
		}
		$where = array( 'created_by' => $user_id );
		if ( $board_id ) {
			$where['board_id'] = absint( $board_id );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$wpdb->update( KanbanWP_DB::table( 'webhooks' ), array( 'active' => 0 ), $where, array( '%d' ), array_fill( 0, count( $where ), '%d' ) );
	}

	/**
	 * Get active webhooks subscribed to an event.
	 *
	 * @param string $event    Event key, e.g. 'task_created'.
	 * @param int    $board_id Optional board ID to scope the lookup.
	 * @return array
	 */
	public static function active_for_event( $event, $board_id = 0 ) {
		global $wpdb;

		$event = '*' === $event ? '*' : sanitize_key( $event );
		if ( '' === $event ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// With a board, only that board's and site-wide (board_id 0) webhooks match.
				'SELECT * FROM %i WHERE active = 1 AND events LIKE %s AND ( %d = 0 OR board_id IN (0, %d) ) ORDER BY id ASC',
				KanbanWP_DB::table( 'webhooks' ),
				'%"' . $wpdb->esc_like( $event ) . '"%',
				$board_id ? 1 : 0,
				absint( $board_id )
			)
		);

		$webhooks = array();
		foreach ( (array) $rows as $row ) {
			$webhooks[] = self::decode_row( $row );
		}
		return $webhooks;
	}

	/**
	 * Decode JSON fields on a webhook row.
	 *
	 * @param stdClass|null $row Webhook row.
	 * @return stdClass|null
	 */
	protected static function decode_row( $row ) {
		if ( ! $row ) {
			return null;
		}
		$events      = KanbanWP_DB::maybe_json_decode( $row->events );
		$row->events = is_array( $events ) ? $events : array();
		return $row;
	}
}
