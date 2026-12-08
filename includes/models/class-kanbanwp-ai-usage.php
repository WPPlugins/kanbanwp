<?php
/**
 * AI usage tracking model.
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Log and summarize AI token usage per user.
 */
class KanbanWP_AI_Usage {

	/**
	 * Log an AI usage entry.
	 *
	 * @param int    $user_id  User ID.
	 * @param int    $board_id Board ID (0 when not board-scoped).
	 * @param string $feature  Feature key, e.g. 'task_summary'.
	 * @param string $provider Provider slug, e.g. 'openai'.
	 * @param string $model    Model name.
	 * @param int    $tokens_in  Input tokens.
	 * @param int    $tokens_out Output tokens.
	 * @return int|WP_Error New row ID or WP_Error.
	 */
	public static function log( $user_id, $board_id, $feature, $provider, $model, $tokens_in, $tokens_out ) {
		global $wpdb;

		$user_id = absint( $user_id );
		if ( ! $user_id ) {
			return new WP_Error( 'kanbanwp_ai_usage_no_user', __( 'A valid user is required.', 'kanbanwp' ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table.
		$inserted = $wpdb->insert(
			KanbanWP_DB::table( 'ai_usage' ),
			array(
				'user_id'    => $user_id,
				'board_id'   => absint( $board_id ),
				'feature'    => sanitize_key( $feature ),
				'provider'   => sanitize_key( $provider ),
				'model'      => sanitize_text_field( $model ),
				'tokens_in'  => max( 0, (int) $tokens_in ),
				'tokens_out' => max( 0, (int) $tokens_out ),
				'created_at' => KanbanWP_DB::now(),
			),
			array( '%d', '%d', '%s', '%s', '%s', '%d', '%d', '%s' )
		);

		if ( false === $inserted ) {
			return new WP_Error( 'kanbanwp_ai_usage_log_failed', __( 'Could not log AI usage.', 'kanbanwp' ) );
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Set the token counts of a logged entry, e.g. to replace a reservation
	 * with the provider's real counts.
	 *
	 * @param int $id         Row ID.
	 * @param int $tokens_in  Input tokens.
	 * @param int $tokens_out Output tokens.
	 * @param string $model   Model name, or '' to keep it.
	 */
	public static function set_tokens( $id, $tokens_in, $tokens_out, $model = '' ) {
		global $wpdb;

		$fields  = array(
			'tokens_in'  => max( 0, (int) $tokens_in ),
			'tokens_out' => max( 0, (int) $tokens_out ),
		);
		$formats = array( '%d', '%d' );
		if ( '' !== $model ) {
			$fields['model'] = sanitize_text_field( $model );
			$formats[]       = '%s';
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$wpdb->update( KanbanWP_DB::table( 'ai_usage' ), $fields, array( 'id' => absint( $id ) ), $formats, array( '%d' ) );
	}

	/**
	 * Delete a logged entry.
	 *
	 * @param int $id Row ID.
	 */
	public static function delete( $id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$wpdb->delete( KanbanWP_DB::table( 'ai_usage' ), array( 'id' => absint( $id ) ), array( '%d' ) );
	}

	/**
	 * Total tokens used by a user in the current calendar month.
	 *
	 * @param int $user_id User ID.
	 * @return array Array with 'in', 'out' and 'total' keys.
	 */
	public static function month_total( $user_id ) {
		global $wpdb;

		$month_start = gmdate( 'Y-m-01 00:00:00', strtotime( KanbanWP_DB::now() ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT COALESCE(SUM(tokens_in), 0) AS tokens_in, COALESCE(SUM(tokens_out), 0) AS tokens_out
				FROM %i
				WHERE user_id = %d AND created_at >= %s',
				KanbanWP_DB::table( 'ai_usage' ),
				absint( $user_id ),
				$month_start
			)
		);

		$in  = $row ? (int) $row->tokens_in : 0;
		$out = $row ? (int) $row->tokens_out : 0;

		return array(
			'in'    => $in,
			'out'   => $out,
			'total' => $in + $out,
		);
	}

	/**
	 * Recent AI usage entries for a user, newest first.
	 *
	 * @param int $user_id User ID.
	 * @param int $limit   Max entries. Default 100.
	 * @return array
	 */
	public static function for_user( $user_id, $limit = 100 ) {
		global $wpdb;

		$limit = max( 1, (int) $limit );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE user_id = %d ORDER BY created_at DESC, id DESC LIMIT %d',
				KanbanWP_DB::table( 'ai_usage' ),
				absint( $user_id ),
				$limit
			)
		);
	}
}
