<?php
/**
 * Plugin activation / deactivation.
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles install-time setup: database tables, capabilities, defaults.
 */
class KanbanWP_Activator {

	/**
	 * Run on plugin activation.
	 */
	public static function activate() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();

		// The schema version this site had before this run ('0' on a first install).
		$from_version = (string) get_option( 'kanbanwp_db_version', '0' );

		foreach ( self::table_schemas( $wpdb->prefix, $charset_collate ) as $sql ) {
			dbDelta( $sql );
		}

		// Grant the management capability to administrators.
		$admin_role = get_role( 'administrator' );
		if ( $admin_role && ! $admin_role->has_cap( 'kanbanwp_manage' ) ) {
			$admin_role->add_cap( 'kanbanwp_manage' );
		}

		// Merge defaults with any existing settings (never clobber).
		$defaults = KanbanWP::default_settings();
		$existing = get_option( 'kanbanwp_settings', array() );
		if ( ! is_array( $existing ) ) {
			$existing = array();
		}
		// Lists (e.g. ai_allowed_roles) replace the default instead of merging.
		$merged = KanbanWP::merge_settings( $defaults, $existing );

		// Generate the MCP token when empty (48-char random hex).
		if ( empty( $merged['mcp']['mcp_token'] ) ) {
			$merged['mcp']['mcp_token'] = bin2hex( random_bytes( 24 ) );
		}

		// Encrypt an API key saved in plain text by an earlier version.
		if ( ! empty( $merged['ai']['ai_api_key'] ) && 0 !== strpos( $merged['ai']['ai_api_key'], 'enc:' ) ) {
			$merged['ai']['ai_api_key'] = KanbanWP_AI::encrypt_key( $merged['ai']['ai_api_key'] );
		}
		update_option( 'kanbanwp_settings', $merged );

		self::backfill_board_admins();

		// 1.0.4 added the activity table's internal column. Fill it once, on
		// the upgrade: later runs must not mark entries written while a task
		// was public.
		if ( version_compare( $from_version, '1.0.4', '<' ) ) {
			self::backfill_activity_internal();
			self::backfill_sitewide_webhook_entries();
		}

		// Before 1.0.11 assignees were also copied into one site-wide option.
		// They are now read from each task, so the copy goes.
		delete_option( 'kanbanwp_task_assignees' );

		update_option( 'kanbanwp_db_version', KANBANWP_DB_VERSION );
	}

	/**
	 * Give every board without members an admin.
	 *
	 * Before 1.0.2, boards created from the admin form, duplicated, imported
	 * or made through WP-CLI had no members, so the members button had
	 * nothing to show. The board's creator becomes its admin; when that user
	 * no longer exists, the first site administrator does.
	 */
	public static function backfill_board_admins() {
		global $wpdb;

		$boards  = $wpdb->prefix . 'kwp_boards';
		$members = $wpdb->prefix . 'kwp_board_members';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table, one-off upgrade backfill.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT b.id, b.created_by FROM %i b
			LEFT JOIN %i m ON m.board_id = b.id
			WHERE m.board_id IS NULL',
				$boards,
				$members
			)
		);
		if ( empty( $rows ) ) {
			return;
		}

		$fallback = 0;
		$admins   = get_users(
			array(
				'role'    => 'administrator',
				'orderby' => 'ID',
				'order'   => 'ASC',
				'number'  => 1,
				'fields'  => 'ID',
			)
		);
		if ( ! empty( $admins ) ) {
			$fallback = (int) $admins[0];
		}

		foreach ( $rows as $row ) {
			$user_id = (int) $row->created_by;
			if ( ! $user_id || ! get_user_by( 'id', $user_id ) ) {
				$user_id = $fallback;
			}
			if ( ! $user_id ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table, one-off upgrade backfill.
			$wpdb->replace(
				$members,
				array(
					'board_id' => (int) $row->id,
					'user_id'  => $user_id,
					'role'     => 'admin',
				),
				array( '%d', '%d', '%s' )
			);
		}
	}

	/**
	 * Fill the activity table's internal column for entries written before
	 * 1.0.14 (DB version 1.0.4). Runs once, on that upgrade.
	 *
	 * An entry is internal when its details say so (1.0.13 kept the mark in
	 * the details JSON). A task.deleted entry is internal unless its details
	 * say the task was not: nothing else shows what a deleted task was.
	 * Entries from before 1.0.13 carry no mark, so every entry of a task that
	 * is internal at the upgrade is marked too.
	 */
	public static function backfill_activity_internal() {
		global $wpdb;

		$activity = $wpdb->prefix . 'kwp_activity';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table, one-off upgrade backfill.
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET internal = 1
				WHERE internal = 0
				AND ( details LIKE %s OR ( action = %s AND ( details IS NULL OR details NOT LIKE %s ) ) )',
				$activity,
				'%' . $wpdb->esc_like( '"internal":true' ) . '%',
				'task.deleted',
				'%' . $wpdb->esc_like( '"internal":false' ) . '%'
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom tables, one-off upgrade backfill.
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i a INNER JOIN %i t ON t.id = a.task_id
				SET a.internal = 1
				WHERE a.internal = 0 AND t.internal = 1',
				$activity,
				$wpdb->prefix . 'kwp_tasks'
			)
		);
	}

	/**
	 * Give delivery failures of site-wide webhooks their own action, as
	 * 1.0.14 logs them, so the feed shows them only to plugin admins. Runs
	 * once, on the upgrade to DB version 1.0.4, for the site-wide webhooks
	 * that still exist.
	 */
	public static function backfill_sitewide_webhook_entries() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table, one-off upgrade backfill.
		$ids = $wpdb->get_col(
			$wpdb->prepare( 'SELECT id FROM %i WHERE board_id = 0', $wpdb->prefix . 'kwp_webhooks' )
		);
		foreach ( (array) $ids as $id ) {
			// The details JSON starts {"webhook_id":3,"event":...}.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table, one-off upgrade backfill.
			$wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET action = %s WHERE action = %s AND details LIKE %s',
					$wpdb->prefix . 'kwp_activity',
					'webhook.sitewide_failed',
					'webhook.delivery_failed',
					'%' . $wpdb->esc_like( '"webhook_id":' . absint( $id ) . ',' ) . '%'
				)
			);
		}
	}

	/**
	 * Run on plugin deactivation.
	 *
	 * Nothing destructive happens here: tables, settings and data are left
	 * intact. Cron jobs owned by other modules are left for those modules
	 * to manage.
	 */
	public static function deactivate() {
		// Intentionally no data destruction — but clear our scheduled crons
		// so nothing keeps running while the plugin is inactive.
		wp_clear_scheduled_hook( 'kanbanwp_recurring_tasks' );
		wp_clear_scheduled_hook( 'kanbanwp_daily_digest' );
		wp_clear_scheduled_hook( 'kanbanwp_weekly_digest' );
	}

	/**
	 * CREATE TABLE statements for all plugin tables.
	 *
	 * @param string $prefix          WordPress table prefix.
	 * @param string $charset_collate Charset/collation clause.
	 * @return array
	 */
	private static function table_schemas( $prefix, $charset_collate ) {
		$t = $prefix . 'kwp_';

		return array(
			"CREATE TABLE {$t}boards (
				id bigint(20) NOT NULL AUTO_INCREMENT,
				name varchar(191) NOT NULL DEFAULT '',
				slug varchar(191) NOT NULL DEFAULT '',
				description text NULL,
				template varchar(32) NOT NULL DEFAULT '',
				settings longtext NULL,
				archived tinyint(1) NOT NULL DEFAULT 0,
				folder varchar(191) NOT NULL DEFAULT '',
				favorite tinyint(1) NOT NULL DEFAULT 0,
				created_by bigint(20) NOT NULL DEFAULT 0,
				created_at datetime NULL DEFAULT NULL,
				updated_at datetime NULL DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY slug (slug),
				KEY archived (archived)
			) {$charset_collate};",

			"CREATE TABLE {$t}stages (
				id bigint(20) NOT NULL AUTO_INCREMENT,
				board_id bigint(20) NOT NULL DEFAULT 0,
				name varchar(191) NOT NULL DEFAULT '',
				position int(11) NOT NULL DEFAULT 0,
				wip_limit int(11) NOT NULL DEFAULT 0,
				color varchar(16) NOT NULL DEFAULT '',
				automation longtext NULL,
				archived tinyint(1) NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY board_id (board_id)
			) {$charset_collate};",

			"CREATE TABLE {$t}tasks (
				id bigint(20) NOT NULL AUTO_INCREMENT,
				board_id bigint(20) NOT NULL DEFAULT 0,
				stage_id bigint(20) NOT NULL DEFAULT 0,
				parent_id bigint(20) NOT NULL DEFAULT 0,
				title varchar(255) NOT NULL DEFAULT '',
				description longtext NULL,
				priority varchar(16) NOT NULL DEFAULT 'normal',
				position int(11) NOT NULL DEFAULT 0,
				swimlane varchar(191) NOT NULL DEFAULT '',
				assignees longtext NULL,
				start_date date NULL DEFAULT NULL,
				due_date date NULL DEFAULT NULL,
				labels longtext NULL,
				checklist longtext NULL,
				attachments longtext NULL,
				custom_fields longtext NULL,
				dependencies longtext NULL,
				cover_image_id bigint(20) NOT NULL DEFAULT 0,
				post_id bigint(20) NOT NULL DEFAULT 0,
				recurring longtext NULL,
				watchers longtext NULL,
				internal tinyint(1) NOT NULL DEFAULT 0,
				archived tinyint(1) NOT NULL DEFAULT 0,
				created_by bigint(20) NOT NULL DEFAULT 0,
				created_at datetime NULL DEFAULT NULL,
				updated_at datetime NULL DEFAULT NULL,
				completed_at datetime NULL DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY board_id (board_id),
				KEY stage_id (stage_id),
				KEY post_id (post_id)
			) {$charset_collate};",

			"CREATE TABLE {$t}comments (
				id bigint(20) NOT NULL AUTO_INCREMENT,
				task_id bigint(20) NOT NULL DEFAULT 0,
				user_id bigint(20) NOT NULL DEFAULT 0,
				content longtext NULL,
				mentions longtext NULL,
				internal tinyint(1) NOT NULL DEFAULT 0,
				created_at datetime NULL DEFAULT NULL,
				updated_at datetime NULL DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY task_id (task_id)
			) {$charset_collate};",

			"CREATE TABLE {$t}activity (
				id bigint(20) NOT NULL AUTO_INCREMENT,
				board_id bigint(20) NOT NULL DEFAULT 0,
				task_id bigint(20) NOT NULL DEFAULT 0,
				user_id bigint(20) NOT NULL DEFAULT 0,
				agent varchar(64) NOT NULL DEFAULT 'user',
				action varchar(64) NOT NULL DEFAULT '',
				details longtext NULL,
				internal tinyint(1) NOT NULL DEFAULT 0,
				created_at datetime NULL DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY board_id (board_id),
				KEY task_id (task_id)
			) {$charset_collate};",

			"CREATE TABLE {$t}board_members (
				board_id bigint(20) NOT NULL DEFAULT 0,
				user_id bigint(20) NOT NULL DEFAULT 0,
				role varchar(16) NOT NULL DEFAULT 'member',
				PRIMARY KEY  (board_id,user_id),
				KEY user_id (user_id)
			) {$charset_collate};",

			"CREATE TABLE {$t}labels (
				id bigint(20) NOT NULL AUTO_INCREMENT,
				board_id bigint(20) NOT NULL DEFAULT 0,
				name varchar(191) NOT NULL DEFAULT '',
				color varchar(16) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				KEY board_id (board_id)
			) {$charset_collate};",

			"CREATE TABLE {$t}notifications (
				id bigint(20) NOT NULL AUTO_INCREMENT,
				user_id bigint(20) NOT NULL DEFAULT 0,
				type varchar(32) NOT NULL DEFAULT '',
				title varchar(255) NOT NULL DEFAULT '',
				body text NULL,
				link varchar(255) NOT NULL DEFAULT '',
				seen tinyint(1) NOT NULL DEFAULT 0,
				created_at datetime NULL DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY user_id (user_id)
			) {$charset_collate};",

			"CREATE TABLE {$t}views (
				id bigint(20) NOT NULL AUTO_INCREMENT,
				board_id bigint(20) NOT NULL DEFAULT 0,
				user_id bigint(20) NOT NULL DEFAULT 0,
				name varchar(191) NOT NULL DEFAULT '',
				view_type varchar(16) NOT NULL DEFAULT '',
				filters longtext NULL,
				shared tinyint(1) NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY board_id (board_id)
			) {$charset_collate};",

			"CREATE TABLE {$t}ai_usage (
				id bigint(20) NOT NULL AUTO_INCREMENT,
				user_id bigint(20) NOT NULL DEFAULT 0,
				board_id bigint(20) NOT NULL DEFAULT 0,
				feature varchar(64) NOT NULL DEFAULT '',
				provider varchar(32) NOT NULL DEFAULT '',
				model varchar(64) NOT NULL DEFAULT '',
				tokens_in int(11) NOT NULL DEFAULT 0,
				tokens_out int(11) NOT NULL DEFAULT 0,
				created_at datetime NULL DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY user_id (user_id)
			) {$charset_collate};",

			"CREATE TABLE {$t}webhooks (
				id bigint(20) NOT NULL AUTO_INCREMENT,
				board_id bigint(20) NOT NULL DEFAULT 0,
				url varchar(255) NOT NULL DEFAULT '',
				events longtext NULL,
				secret varchar(191) NOT NULL DEFAULT '',
				active tinyint(1) NOT NULL DEFAULT 1,
				created_by bigint(20) NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY board_id (board_id)
			) {$charset_collate};",
		);
	}
}
