<?php
/**
 * Plugin Name:       KanbanWP
 * Plugin URI:        https://kanbanwp.com/
 * Description:       Kanban boards for WordPress — tasks, editorial workflows, team collaboration, built-in AI assistance, and MCP access for AI agents.
 * Version:           1.0.14
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            KanbanWP
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       kanbanwp
 * Domain Path:       /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Plugin constants.
define( 'KANBANWP_VERSION', '1.0.14' );
define( 'KANBANWP_DB_VERSION', '1.0.4' );
define( 'KANBANWP_FILE', __FILE__ );
define( 'KANBANWP_PATH', plugin_dir_path( __FILE__ ) );
define( 'KANBANWP_URL', plugin_dir_url( __FILE__ ) );

// Load every PHP file under includes/ recursively, alphabetically.
// (Recursive so nested dirs like includes/ai/providers/ are picked up;
// alphabetical order keeps base classes ahead of subclasses.)
$kanbanwp_php_files = array();
$kanbanwp_iterator  = new RecursiveIteratorIterator(
	new RecursiveDirectoryIterator( KANBANWP_PATH . 'includes', FilesystemIterator::SKIP_DOTS )
);
foreach ( $kanbanwp_iterator as $kanbanwp_fileinfo ) {
	if ( 'php' === strtolower( $kanbanwp_fileinfo->getExtension() ) ) {
		$kanbanwp_php_files[] = $kanbanwp_fileinfo->getPathname();
	}
}
sort( $kanbanwp_php_files );
foreach ( $kanbanwp_php_files as $kanbanwp_php_file ) {
	require_once $kanbanwp_php_file;
}
unset( $kanbanwp_php_files, $kanbanwp_iterator, $kanbanwp_fileinfo, $kanbanwp_php_file );

// Activation / deactivation.
register_activation_hook( __FILE__, array( 'KanbanWP_Activator', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'KanbanWP_Activator', 'deactivate' ) );

// Multisite: drop a site's tables when the site is deleted.
add_filter( 'wpmu_drop_tables', array( 'KanbanWP_DB', 'drop_site_tables' ), 10, 2 );

// Board roles as meta capabilities: current_user_can( 'kanbanwp_edit_board', $board_id ).
// Priority 1, so a site's own map_meta_cap filter at the default priority runs
// after this one and can change the result.
add_filter( 'map_meta_cap', array( 'KanbanWP_Capabilities', 'map_meta_cap' ), 1, 4 );

// A user deleted from the site, or removed from a multisite site, leaves
// every board there and their board webhooks stop.
add_action( 'deleted_user', array( 'KanbanWP_Member', 'forget_user' ) );
add_action( 'remove_user_from_blog', array( 'KanbanWP_Member', 'forget_user_on_site' ), 10, 2 );

/**
 * Main plugin singleton accessor.
 *
 * @return KanbanWP
 */
function kanbanwp() {
	return KanbanWP::instance();
}

/**
 * Get a plugin setting value.
 *
 * Supports dot notation, e.g. kanbanwp_get_setting( 'ai.ai_provider' ),
 * or a flat key that is looked up across setting sections.
 *
 * @param string $key     Setting key.
 * @param mixed  $default Default value when the key is missing.
 * @return mixed
 */
function kanbanwp_get_setting( $key, $default = null ) {
	return KanbanWP::instance()->get_setting( $key, $default );
}

/**
 * Bootstrap the plugin once all plugins are loaded.
 */
function kanbanwp_bootstrap() {
	KanbanWP::instance()->plugins_loaded();
}
add_action( 'plugins_loaded', 'kanbanwp_bootstrap', 10 );
