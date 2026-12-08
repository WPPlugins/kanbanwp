<?php
/**
 * KanbanWP uninstall.
 *
 * Always removes the kanbanwp_manage capability and the plugin's cron
 * hooks (neither is user data). Tables, options and post meta are removed
 * only on sites where the user opted in via Settings → Data → "Delete data
 * on uninstall". On multisite every site is handled, each with its own
 * setting.
 *
 * @package KanbanWP
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Clean up the current site.
 */
function kanbanwp_uninstall_site() {
	global $wpdb;

	// Remove the management capability from all roles.
	$kanbanwp_roles = wp_roles();
	foreach ( array_keys( $kanbanwp_roles->roles ) as $kanbanwp_role_name ) {
		$kanbanwp_roles->remove_cap( $kanbanwp_role_name, 'kanbanwp_manage' );
	}

	// Clear scheduled hooks owned by the plugin.
	wp_clear_scheduled_hook( 'kanbanwp_daily_digest' );
	wp_clear_scheduled_hook( 'kanbanwp_weekly_digest' );
	wp_clear_scheduled_hook( 'kanbanwp_recurring_tasks' );

	$kanbanwp_settings = get_option( 'kanbanwp_settings', array() );
	if ( ! is_array( $kanbanwp_settings ) || empty( $kanbanwp_settings['general']['delete_data_on_uninstall'] ) ) {
		return;
	}

	// Drop all plugin tables.
	$kanbanwp_tables = array(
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
	foreach ( $kanbanwp_tables as $kanbanwp_table ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Drops the plugin's own custom tables on opted-in uninstall.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'kwp_' . $kanbanwp_table ) );
	}

	// Delete options.
	delete_option( 'kanbanwp_settings' );
	delete_option( 'kanbanwp_db_version' );
	delete_option( 'kanbanwp_task_assignees' );

	// Remove task links stored in post meta.
	delete_post_meta_by_key( '_kanbanwp_task_id' );

	// WooCommerce order links, when orders use their own tables (HPOS).
	$kanbanwp_orders_meta = $wpdb->prefix . 'wc_orders_meta';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time cleanup on opted-in uninstall.
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $kanbanwp_orders_meta ) ) ) === $kanbanwp_orders_meta ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time cleanup on opted-in uninstall.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key = %s', $kanbanwp_orders_meta, '_kanbanwp_task_id' ) );
	}
}

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $kanbanwp_site_id ) {
		switch_to_blog( (int) $kanbanwp_site_id );
		kanbanwp_uninstall_site();
		restore_current_blog();
	}
} else {
	kanbanwp_uninstall_site();
}
