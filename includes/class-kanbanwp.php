<?php
/**
 * Main plugin class.
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * KanbanWP singleton.
 */
final class KanbanWP {

	/**
	 * Singleton instance.
	 *
	 * @var KanbanWP|null
	 */
	private static $instance = null;

	/**
	 * Private constructor — use KanbanWP::instance().
	 */
	private function __construct() {}

	/**
	 * Prevent cloning.
	 */
	private function __clone() {}

	/**
	 * Prevent unserializing.
	 */
	public function __wakeup() {}

	/**
	 * Get the singleton instance.
	 *
	 * @return KanbanWP
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Default plugin settings (option 'kanbanwp_settings').
	 *
	 * @return array
	 */
	public static function default_settings() {
		return array(
			'general'       => array(
				'default_board_template'   => 'blank',
				'default_wip_limit'        => 0,
				'allow_public_links'       => 0,
				'delete_data_on_uninstall' => 0,
			),
			'ai'            => array(
				'ai_provider'          => 'openai',
				'ai_api_key'           => '',
				'ai_base_url'          => '',
				'ai_model'             => '',
				'ai_monthly_token_cap' => 1000000,
				'ai_allowed_roles'     => array( 'administrator', 'editor' ),
			),
			'ai_prompts'    => array(),
			'notifications' => array(
				'email_notifications' => 1,
				'digest_frequency'    => 'daily',
				'digest_time'         => '08:00',
				'slack_webhook'       => '',
				'discord_webhook'     => '',
				'notify_on_assign'    => 1,
				'notify_on_mention'   => 1,
				'notify_on_comment'   => 1,
			),
			'mcp'           => array(
				'mcp_enabled' => 0,
				'mcp_token'   => '',
			),
			'portal'        => array(
				'portal_enabled' => 1,
			),
			'integrations'  => array(
				'wc_order_board'   => 0,
				'wc_order_stage'   => 0,
				'wc_product_board' => 0,
				'wc_product_stage' => 0,
			),
		);
	}

	/**
	 * Get all settings merged over defaults.
	 *
	 * @return array
	 */
	public function settings() {
		$settings = get_option( 'kanbanwp_settings', array() );
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}
		return self::merge_settings( self::default_settings(), $settings );
	}

	/**
	 * Merge saved settings over defaults.
	 *
	 * Associative arrays (sections) merge key by key. List values such as
	 * ai_allowed_roles are replaced as a whole, so a saved list (including an
	 * empty one) is never padded with default entries.
	 *
	 * @param array $defaults Default values.
	 * @param array $saved    Saved values.
	 * @return array
	 */
	public static function merge_settings( $defaults, $saved ) {
		foreach ( $saved as $key => $value ) {
			if (
				is_array( $value )
				&& isset( $defaults[ $key ] )
				&& is_array( $defaults[ $key ] )
				&& ! self::is_list( $defaults[ $key ] )
				&& ! self::is_list( $value )
			) {
				$defaults[ $key ] = self::merge_settings( $defaults[ $key ], $value );
			} else {
				$defaults[ $key ] = $value;
			}
		}
		return $defaults;
	}

	/**
	 * Whether an array is a non-empty list (sequential 0..n-1 keys).
	 *
	 * @param array $value Array to test.
	 * @return bool
	 */
	protected static function is_list( $value ) {
		return array() !== $value && array_keys( $value ) === range( 0, count( $value ) - 1 );
	}

	/**
	 * Get a single setting value.
	 *
	 * Supports dot notation (e.g. 'ai.ai_provider') or a flat key that is
	 * searched across all setting sections.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Default value when the key is missing.
	 * @return mixed
	 */
	public function get_setting( $key, $default = null ) {
		$settings = $this->settings();

		if ( false !== strpos( $key, '.' ) ) {
			$value = $settings;
			foreach ( explode( '.', $key ) as $part ) {
				if ( is_array( $value ) && array_key_exists( $part, $value ) ) {
					$value = $value[ $part ];
				} else {
					return $default;
				}
			}
			return $value;
		}

		if ( array_key_exists( $key, $settings ) ) {
			return $settings[ $key ];
		}

		foreach ( $settings as $section ) {
			if ( is_array( $section ) && array_key_exists( $key, $section ) ) {
				return $section[ $key ];
			}
		}

		return $default;
	}

	/**
	 * Save one setting section.
	 *
	 * @param string $section Section key.
	 * @param array  $values  Values to merge into the section.
	 * @return bool
	 */
	public function update_settings_section( $section, $values ) {
		$settings = get_option( 'kanbanwp_settings', array() );
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}
		if ( ! isset( $settings[ $section ] ) || ! is_array( $settings[ $section ] ) ) {
			$settings[ $section ] = array();
		}
		$settings[ $section ] = array_merge( $settings[ $section ], $values );
		return update_option( 'kanbanwp_settings', $settings );
	}

	/**
	 * Fired on plugins_loaded. Fires kanbanwp_init so all workstreams can
	 * hook in from their own files. Translations load just in time from
	 * WordPress.org language packs (WP 4.6+), so no load_plugin_textdomain().
	 */
	public function plugins_loaded() {
		// Updates replace the files without re-running activation, so upgrade here.
		if ( get_option( 'kanbanwp_db_version' ) !== KANBANWP_DB_VERSION ) {
			KanbanWP_Activator::activate();
		}

		/**
		 * Fires after KanbanWP core is loaded.
		 *
		 * Other plugin modules hook here to register menus, REST routes, etc.
		 */
		do_action( 'kanbanwp_init' );
	}
}
