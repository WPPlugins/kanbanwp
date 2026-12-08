<?php
/**
 * Database helpers.
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shared database utilities for KanbanWP models.
 */
class KanbanWP_DB {

	/**
	 * Short names of the plugin's tables (KanbanWP_Activator creates them).
	 */
	const TABLES = array(
		'boards',
		'stages',
		'tasks',
		'comments',
		'activity',
		'board_members',
		'labels',
		'notifications',
		'views',
		'ai_usage',
		'webhooks',
	);

	/**
	 * Add a site's KanbanWP tables to the ones WordPress drops when the site
	 * is deleted from a network (filter 'wpmu_drop_tables').
	 *
	 * @param string[] $tables  Tables WordPress will drop.
	 * @param int      $site_id ID of the site being deleted.
	 * @return string[]
	 */
	public static function drop_site_tables( $tables, $site_id ) {
		global $wpdb;
		$prefix = $wpdb->get_blog_prefix( $site_id ) . 'kwp_';
		foreach ( self::TABLES as $name ) {
			$tables[] = $prefix . $name;
		}
		return $tables;
	}

	/**
	 * Get a fully prefixed plugin table name.
	 *
	 * Table prefix is $wpdb->prefix . 'kwp_'.
	 *
	 * @param string $name Short table name, e.g. 'boards'.
	 * @return string
	 */
	public static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'kwp_' . sanitize_key( $name );
	}

	/**
	 * Decode a JSON string into an array when possible.
	 *
	 * Returns the original value unchanged when it is not a JSON string.
	 *
	 * @param mixed $value Value to decode.
	 * @return mixed
	 */
	public static function maybe_json_decode( $value ) {
		if ( ! is_string( $value ) || '' === $value ) {
			return $value;
		}
		$decoded = json_decode( $value, true );
		if ( JSON_ERROR_NONE === json_last_error() ) {
			return $decoded;
		}
		return $value;
	}

	/**
	 * Encode a value as JSON, passing strings through untouched.
	 *
	 * @param mixed $value Value to encode.
	 * @return string
	 */
	public static function maybe_json_encode( $value ) {
		if ( is_string( $value ) ) {
			return $value;
		}
		return (string) wp_json_encode( $value );
	}

	/**
	 * Current time in MySQL datetime format (site timezone).
	 *
	 * @return string
	 */
	public static function now() {
		return current_time( 'mysql' );
	}

	/**
	 * Charset/collation string for CREATE TABLE statements.
	 *
	 * @return string
	 */
	public static function charset_collate() {
		global $wpdb;
		return $wpdb->get_charset_collate();
	}
}
