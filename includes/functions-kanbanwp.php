<?php
/**
 * Small helpers shared by the portal, post-link, notifications and reports code.
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Normalize a model row to an object (models return objects, but event
 * payloads may occasionally be arrays).
 *
 * @param mixed $row Object or array.
 * @return object
 */
function kanbanwp_d_obj( $row ) {
	if ( is_object( $row ) ) {
		return $row;
	}
	if ( is_array( $row ) ) {
		return (object) $row;
	}
	return new stdClass();
}

/**
 * URL for a file inside this plugin (e.g. 'assets/js/foo.js').
 *
 * @param string $rel Relative path inside the plugin directory.
 * @return string
 */
function kanbanwp_d_asset_url( $rel ) {
	return KANBANWP_URL . ltrim( $rel, '/' );
}

/**
 * Read a board's settings as an array (handles array or JSON string).
 *
 * @param int $board_id Board ID.
 * @return array
 */
function kanbanwp_d_board_settings( $board_id ) {
	if ( ! is_callable( array( 'KanbanWP_Board', 'get' ) ) ) {
		return array();
	}
	$board    = kanbanwp_d_obj( KanbanWP_Board::get( (int) $board_id ) );
	$settings = isset( $board->settings ) ? $board->settings : array();
	if ( is_string( $settings ) ) {
		$decoded = json_decode( $settings, true );
		return is_array( $decoded ) ? $decoded : array();
	}
	return is_array( $settings ) ? $settings : array();
}

/**
 * Persist a board's settings array.
 *
 * @param int   $board_id Board ID.
 * @param array $settings Settings array.
 * @return bool
 */
function kanbanwp_d_update_board_settings( $board_id, $settings ) {
	if ( ! is_callable( array( 'KanbanWP_Board', 'update' ) ) ) {
		return false;
	}
	$res = KanbanWP_Board::update( (int) $board_id, array( 'settings' => $settings ) );
	return ! is_wp_error( $res ) && false !== $res;
}

/**
 * Admin URL for a board. Filterable via 'kanbanwp_board_url'.
 *
 * @param int      $board_id Board ID.
 * @param int|null $task_id  Optional task ID to deep-link.
 * @return string
 */
function kanbanwp_d_board_url( $board_id, $task_id = null ) {
	$url = admin_url( 'admin.php?page=kanbanwp-board&board=' . (int) $board_id );
	if ( $task_id ) {
		$url = add_query_arg( 'task', (int) $task_id, $url );
	}
	return apply_filters( 'kanbanwp_board_url', $url, (int) $board_id, $task_id ? (int) $task_id : null );
}

/**
 * Normalize a JSON ID-list column to an array of unique string IDs.
 * Accepts a JSON string ('["3","7"]'), a PHP array, or anything else.
 *
 * @param mixed $value Column value.
 * @return string[]
 */
function kanbanwp_d_json_id_list( $value ) {
	if ( is_string( $value ) ) {
		$decoded = json_decode( $value, true );
		$value   = is_array( $decoded ) ? $decoded : array();
	}
	if ( ! is_array( $value ) ) {
		return array();
	}
	$out = array();
	foreach ( $value as $v ) {
		if ( is_scalar( $v ) && '' !== (string) $v ) {
			$out[] = (string) $v;
		}
	}
	return array_values( array_unique( $out ) );
}

/**
 * User IDs assigned to a task.
 *
 * @param int $task_id Task ID.
 * @return int[]
 */
function kanbanwp_d_get_task_assignees( $task_id ) {
	$task = KanbanWP_Task::get( absint( $task_id ) );
	$ids  = kanbanwp_d_json_id_list( $task ? $task->assignees : null );
	return array_values( array_unique( array_map( 'absint', $ids ) ) );
}
