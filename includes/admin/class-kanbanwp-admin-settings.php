<?php
/**
 * Plugin settings page.
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the KanbanWP settings screen and handles saving.
 */
class KanbanWP_Admin_Settings {

	/**
	 * Hook into WordPress from kanbanwp_init.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ) );
		add_action( 'admin_post_kanbanwp_export_data', array( __CLASS__, 'handle_export' ) );
		add_action( 'wp_ajax_kanbanwp_ai_test', array( __CLASS__, 'ajax_ai_test' ) );
		add_action( 'admin_notices', array( __CLASS__, 'key_reentry_notice' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_scripts' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_common_script' ) );
	}

	/**
	 * Load the shared admin script (confirm prompts, select-on-click,
	 * auto-submitting selects) on the KanbanWP screens that use it.
	 */
	public static function enqueue_common_script() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks the admin screen to load assets on.
		$page  = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$pages = array( 'kanbanwp', 'kanbanwp-settings', 'kanbanwp-import-export', 'kanbanwp-import-drafts', 'kanbanwp-reports', 'kanbanwp-webhooks' );
		if ( ! in_array( $page, $pages, true ) ) {
			return;
		}
		wp_enqueue_script( 'kanbanwp-admin-common', KANBANWP_URL . 'assets/js/kanbanwp-admin-common.js', array(), KANBANWP_VERSION, true );
	}

	/**
	 * Load the settings screen script (AI provider toggle and connection test)
	 * on the KanbanWP Settings page only.
	 */
	public static function enqueue_scripts() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks the admin screen to load assets on.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 'kanbanwp-settings' !== $page ) {
			return;
		}
		wp_enqueue_script( 'kanbanwp-admin-settings', KANBANWP_URL . 'assets/js/kanbanwp-admin-settings.js', array(), KANBANWP_VERSION, true );
		wp_localize_script(
			'kanbanwp-admin-settings',
			'kanbanwpSettings',
			array(
				'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
				'nonce'         => wp_create_nonce( 'kanbanwp_ai_test' ),
				'testing'       => __( 'Testing…', 'kanbanwp' ),
				'requestFailed' => __( 'Request failed.', 'kanbanwp' ),
			)
		);
	}

	/**
	 * Warn plugin admins when the saved AI key can no longer be decrypted
	 * (security keys changed or the site was migrated).
	 */
	public static function key_reentry_notice() {
		if ( ! current_user_can( 'kanbanwp_manage' ) || ! class_exists( 'KanbanWP_AI' ) || ! KanbanWP_AI::key_needs_reentry() ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		// Only on KanbanWP's own screens, not across the dashboard.
		if ( ! $screen || false === strpos( (string) $screen->id, 'kanbanwp' ) ) {
			return;
		}
		printf(
			'<div class="notice notice-warning is-dismissible"><p>%s <a href="%s">%s</a></p></div>',
			esc_html__( 'KanbanWP: the saved AI API key can no longer be read, usually because the site was moved or its security keys changed. AI features are off until you enter the key again.', 'kanbanwp' ),
			esc_url( admin_url( 'admin.php?page=kanbanwp-settings&tab=ai' ) ),
			esc_html__( 'Enter the API key', 'kanbanwp' )
		);
	}

	/**
	 * Register the Settings submenu.
	 */
	public static function admin_menu() {
		add_submenu_page(
			'kanbanwp',
			__( 'Settings', 'kanbanwp' ),
			__( 'Settings', 'kanbanwp' ),
			'kanbanwp_manage',
			'kanbanwp-settings',
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Available settings tabs.
	 *
	 * @return array
	 */
	protected static function tabs() {
		return array(
			'general'       => __( 'General', 'kanbanwp' ),
			'ai'            => __( 'AI', 'kanbanwp' ),
			'ai_prompts'    => __( 'AI Prompts', 'kanbanwp' ),
			'notifications' => __( 'Notifications', 'kanbanwp' ),
			'mcp'           => __( 'MCP', 'kanbanwp' ),
			'integrations'  => __( 'Integrations', 'kanbanwp' ),
			'data'          => __( 'Data', 'kanbanwp' ),
		);
	}

	/**
	 * Render the settings page.
	 */
	public static function render() {
		if ( ! current_user_can( 'kanbanwp_manage' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'kanbanwp' ) );
		}

		$tabs        = self::tabs();
		$current_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'general'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab selector for display.
		if ( ! isset( $tabs[ $current_tab ] ) ) {
			$current_tab = 'general';
		}

		$settings = kanbanwp()->settings();
		?>
		<div class="wrap kanbanwp-admin kanbanwp-settings">
			<h1><?php esc_html_e( 'KanbanWP Settings', 'kanbanwp' ); ?></h1>

			<?php KanbanWP_Admin::render_notices(); ?>

			<h2 class="nav-tab-wrapper">
				<?php foreach ( $tabs as $tab_key => $tab_label ) : ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=kanbanwp-settings&tab=' . $tab_key ) ); ?>" class="nav-tab <?php echo $tab_key === $current_tab ? 'nav-tab-active' : ''; ?>">
						<?php echo esc_html( $tab_label ); ?>
					</a>
				<?php endforeach; ?>
			</h2>

			<form method="post" action="">
				<?php wp_nonce_field( 'kanbanwp_settings_save' ); ?>
				<input type="hidden" name="kanbanwp_settings_tab" value="<?php echo esc_attr( $current_tab ); ?>">

				<?php
				switch ( $current_tab ) {
					case 'ai':
						self::render_ai_tab( $settings );
						break;
					case 'ai_prompts':
						self::render_ai_prompts_tab();
						break;
					case 'notifications':
						self::render_notifications_tab( $settings );
						break;
					case 'mcp':
						self::render_mcp_tab( $settings );
						break;
					case 'integrations':
						self::render_integrations_tab( $settings );
						break;
					case 'data':
						self::render_data_tab( $settings );
						break;
					default:
						self::render_general_tab( $settings );
						break;
				}
				?>

				<?php if ( 'data' !== $current_tab ) : ?>
					<p class="submit">
						<input type="submit" name="kanbanwp_settings_save" class="button button-primary" value="<?php esc_attr_e( 'Save settings', 'kanbanwp' ); ?>">
					</p>
				<?php endif; ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Render the General tab.
	 *
	 * @param array $settings Current settings.
	 */
	protected static function render_general_tab( $settings ) {
		$general   = $settings['general'];
		$templates = KanbanWP_Board::templates();
		?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="default_board_template"><?php esc_html_e( 'Default board template', 'kanbanwp' ); ?></label></th>
				<td>
					<select name="kanbanwp_settings[general][default_board_template]" id="default_board_template">
						<?php foreach ( $templates as $key => $template ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $general['default_board_template'], $key ); ?>><?php echo esc_html( $template['label'] ); ?></option>
						<?php endforeach; ?>
					</select>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="default_wip_limit"><?php esc_html_e( 'Default WIP limit', 'kanbanwp' ); ?></label></th>
				<td>
					<input type="number" min="0" name="kanbanwp_settings[general][default_wip_limit]" id="default_wip_limit" value="<?php echo esc_attr( $general['default_wip_limit'] ); ?>" class="small-text">
					<p class="description"><?php esc_html_e( 'Applied to new stages. 0 means no limit.', 'kanbanwp' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Allow public links', 'kanbanwp' ); ?></th>
				<td>
					<label><input type="checkbox" name="kanbanwp_settings[general][allow_public_links]" value="1" <?php checked( $general['allow_public_links'], 1 ); ?>> <?php esc_html_e( 'Allow boards to be shared via public links', 'kanbanwp' ); ?></label>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * AJAX: test AI credentials using the form's current values.
	 */
	public static function ajax_ai_test() {
		check_ajax_referer( 'kanbanwp_ai_test', 'nonce' );
		if ( ! current_user_can( 'kanbanwp_manage' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'kanbanwp' ) ), 403 );
		}
		$provider = isset( $_POST['provider'] ) ? sanitize_key( wp_unslash( $_POST['provider'] ) ) : 'openai';
		$key      = isset( $_POST['api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) : '';
		// clean_base_url() runs esc_url_raw(). Not sanitize_text_field(): it strips %XX from URLs.
		$base_url = isset( $_POST['base_url'] ) ? KanbanWP_AI_Custom::clean_base_url( wp_unslash( $_POST['base_url'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by clean_base_url() (esc_url_raw).
		if ( '' === $key ) {
			// Empty field means "keep the saved key", so test that one, but
			// only against the saved provider and address. The saved key is
			// never sent to an address typed into the form.
			$saved_provider = sanitize_key( (string) kanbanwp_get_setting( 'ai_provider', 'openai' ) );
			$saved_base     = KanbanWP_AI_Custom::clean_base_url( (string) kanbanwp_get_setting( 'ai_base_url', '' ) );
			// Only the custom provider sends requests to the base URL.
			$moved = 'custom' === $provider && $base_url !== $saved_base;
			if ( $provider !== $saved_provider || $moved ) {
				wp_send_json_error( array( 'message' => __( 'Save the new provider or address first, or enter the API key to test it.', 'kanbanwp' ) ) );
			}
			if ( KanbanWP_AI::key_needs_reentry() ) {
				wp_send_json_error( array( 'message' => __( 'The saved API key can no longer be read. Enter the key again.', 'kanbanwp' ) ) );
			}
			$key = KanbanWP_AI::api_key();
		}
		$model = isset( $_POST['model'] ) ? sanitize_text_field( wp_unslash( $_POST['model'] ) ) : '';

		$result = KanbanWP_AI::test_connection( $provider, $key, $model, (string) $base_url );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		wp_send_json_success(
			array(
				/* translators: %s: model name */
				'message' => sprintf( __( 'Connection works. Model: %s', 'kanbanwp' ), $result['model'] ),
			)
		);
	}

	/**
	 * Render the AI tab.
	 *
	 * @param array $settings Current settings.
	 */
	protected static function render_ai_tab( $settings ) {
		$ai       = $settings['ai'];
		$roles    = get_editable_roles();
		$allowed  = is_array( $ai['ai_allowed_roles'] ) ? $ai['ai_allowed_roles'] : array();
		$key_lost = KanbanWP_AI::key_needs_reentry();
		if ( $ai['ai_api_key'] && $key_lost ) {
			$key_placeholder = __( '(saved key can no longer be read — enter it again)', 'kanbanwp' );
		} elseif ( $ai['ai_api_key'] ) {
			$key_placeholder = __( '(saved — leave empty to keep)', 'kanbanwp' );
		} else {
			$key_placeholder = '';
		}
		?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="ai_provider"><?php esc_html_e( 'AI provider', 'kanbanwp' ); ?></label></th>
				<td>
					<select name="kanbanwp_settings[ai][ai_provider]" id="ai_provider">
						<?php
						foreach ( array(
							'openai'    => 'OpenAI',
							'anthropic' => 'Anthropic',
							'gemini'    => 'Google Gemini',
							'custom'    => __( 'Custom (OpenAI-compatible, e.g. OpenRouter)', 'kanbanwp' ),
						) as $value => $label ) :
							?>
							<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $ai['ai_provider'], $value ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'AI runs on your own API key — no payment gateway needed.', 'kanbanwp' ); ?></p>
				</td>
			</tr>
			<tr id="kwp-ai-base-url-row" <?php echo 'custom' === $ai['ai_provider'] ? '' : 'style="display:none"'; ?>>
				<th scope="row"><label for="ai_base_url"><?php esc_html_e( 'Base URL', 'kanbanwp' ); ?></label></th>
				<td>
					<input type="url" name="kanbanwp_settings[ai][ai_base_url]" id="ai_base_url" class="regular-text" value="<?php echo esc_attr( $ai['ai_base_url'] ); ?>" placeholder="https://openrouter.ai/api/v1">
					<p class="description"><?php esc_html_e( 'Any OpenAI-compatible API. Requests go to {base URL}/chat/completions. A model name is required for a custom provider, e.g. openai/gpt-6-luna on OpenRouter.', 'kanbanwp' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="ai_api_key"><?php esc_html_e( 'API key', 'kanbanwp' ); ?></label></th>
				<td>
					<input type="password" name="kanbanwp_settings[ai][ai_api_key]" id="ai_api_key" class="regular-text" value="" autocomplete="new-password" placeholder="<?php echo esc_attr( $key_placeholder ); ?>">
					<?php if ( $key_lost ) : ?>
						<p class="description" style="color:#d63638;"><?php esc_html_e( 'The saved key was encrypted with security keys this site no longer has (site moved, or the keys in wp-config.php changed). Enter the API key again to turn AI back on.', 'kanbanwp' ); ?></p>
					<?php endif; ?>
					<p class="description"><?php esc_html_e( 'Stored on your site only. Leave empty to keep the current key.', 'kanbanwp' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="ai_model"><?php esc_html_e( 'Model', 'kanbanwp' ); ?></label></th>
				<td>
					<input type="text" name="kanbanwp_settings[ai][ai_model]" id="ai_model" class="regular-text" value="<?php echo esc_attr( $ai['ai_model'] ); ?>" placeholder="<?php esc_attr_e( 'Default model for the provider', 'kanbanwp' ); ?>">
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Test connection', 'kanbanwp' ); ?></th>
				<td>
					<button type="button" class="button" id="kwp-ai-test"><?php esc_html_e( 'Test connection', 'kanbanwp' ); ?></button>
					<span id="kwp-ai-test-result" style="margin-left:10px;" role="status"></span>
					<p class="description"><?php esc_html_e( 'Sends a tiny request using the values above (no need to save first). An empty API key field tests the saved key.', 'kanbanwp' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="ai_monthly_token_cap"><?php esc_html_e( 'Monthly token cap', 'kanbanwp' ); ?></label></th>
				<td>
					<input type="number" min="0" name="kanbanwp_settings[ai][ai_monthly_token_cap]" id="ai_monthly_token_cap" value="<?php echo esc_attr( $ai['ai_monthly_token_cap'] ); ?>" class="regular-text">
					<p class="description"><?php esc_html_e( 'Total input + output tokens allowed per user per month. 0 means unlimited.', 'kanbanwp' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Allowed roles', 'kanbanwp' ); ?></th>
				<td>
					<?php foreach ( $roles as $role_key => $role_data ) : ?>
						<label style="display:block;margin-bottom:4px;">
							<input type="checkbox" name="kanbanwp_settings[ai][ai_allowed_roles][]" value="<?php echo esc_attr( $role_key ); ?>" <?php checked( in_array( $role_key, $allowed, true ) ); ?>>
							<?php echo esc_html( translate_user_role( $role_data['name'] ) ); ?>
						</label>
					<?php endforeach; ?>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Render the AI Prompts tab.
	 */
	protected static function render_ai_prompts_tab() {
		$features = KanbanWP_AI_Prompts::features();
		$saved    = KanbanWP_AI_Prompts::saved();
		$gkey     = KanbanWP_AI_Prompts::GLOBAL_KEY;
		?>
		<p class="description" style="max-width:760px;">
			<?php esc_html_e( 'Add your own preferences (tone, language, style, length) for each AI feature. They are added to the built-in prompt. The required output format, such as JSON, stays built in and cannot be changed here. The grey text in each box is an example; leave a box empty to use no extra preference.', 'kanbanwp' ); ?>
		</p>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="kwp_prompt_global"><?php esc_html_e( 'All AI features', 'kanbanwp' ); ?></label></th>
				<td>
					<textarea name="kanbanwp_settings[ai_prompts][<?php echo esc_attr( $gkey ); ?>]" id="kwp_prompt_global" rows="3" class="large-text" placeholder="<?php esc_attr_e( 'e.g. Always write in British English. Our brand voice is friendly and plain-spoken.', 'kanbanwp' ); ?>"><?php echo esc_textarea( isset( $saved[ $gkey ] ) ? $saved[ $gkey ] : '' ); ?></textarea>
					<p class="description"><?php esc_html_e( 'Added to every feature below.', 'kanbanwp' ); ?></p>
				</td>
			</tr>
			<?php foreach ( $features as $key => $feature ) : ?>
				<tr>
					<th scope="row">
						<label for="kwp_prompt_<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $feature['label'] ); ?></label>
					</th>
					<td>
						<textarea name="kanbanwp_settings[ai_prompts][<?php echo esc_attr( $key ); ?>]" id="kwp_prompt_<?php echo esc_attr( $key ); ?>" rows="3" class="large-text" placeholder="<?php echo esc_attr( $feature['placeholder'] ); ?>"><?php echo esc_textarea( isset( $saved[ $key ] ) ? $saved[ $key ] : '' ); ?></textarea>
						<p class="description">
							<?php echo esc_html( $feature['description'] ); ?>
							<?php if ( ! empty( $feature['json'] ) ) : ?>
								<em><?php esc_html_e( 'The JSON output format is fixed.', 'kanbanwp' ); ?></em>
							<?php endif; ?>
						</p>
					</td>
				</tr>
			<?php endforeach; ?>
		</table>
		<?php
	}

	/**
	 * Render the Notifications tab.
	 *
	 * @param array $settings Current settings.
	 */
	protected static function render_notifications_tab( $settings ) {
		$n = $settings['notifications'];
		?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Email notifications', 'kanbanwp' ); ?></th>
				<td><label><input type="checkbox" name="kanbanwp_settings[notifications][email_notifications]" value="1" <?php checked( $n['email_notifications'], 1 ); ?>> <?php esc_html_e( 'Send email notifications', 'kanbanwp' ); ?></label></td>
			</tr>
			<tr>
				<th scope="row"><label for="digest_frequency"><?php esc_html_e( 'Digest frequency', 'kanbanwp' ); ?></label></th>
				<td>
					<select name="kanbanwp_settings[notifications][digest_frequency]" id="digest_frequency">
						<?php
						foreach ( array(
							'daily'  => __( 'Daily', 'kanbanwp' ),
							'weekly' => __( 'Weekly', 'kanbanwp' ),
							'none'   => __( 'None', 'kanbanwp' ),
						) as $value => $label ) :
							?>
							<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $n['digest_frequency'], $value ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="digest_time"><?php esc_html_e( 'Digest time', 'kanbanwp' ); ?></label></th>
				<td><input type="time" name="kanbanwp_settings[notifications][digest_time]" id="digest_time" value="<?php echo esc_attr( $n['digest_time'] ); ?>"></td>
			</tr>
			<tr>
				<th scope="row"><label for="slack_webhook"><?php esc_html_e( 'Slack webhook URL', 'kanbanwp' ); ?></label></th>
				<td><input type="url" name="kanbanwp_settings[notifications][slack_webhook]" id="slack_webhook" class="regular-text" value="<?php echo esc_attr( $n['slack_webhook'] ); ?>"></td>
			</tr>
			<tr>
				<th scope="row"><label for="discord_webhook"><?php esc_html_e( 'Discord webhook URL', 'kanbanwp' ); ?></label></th>
				<td><input type="url" name="kanbanwp_settings[notifications][discord_webhook]" id="discord_webhook" class="regular-text" value="<?php echo esc_attr( $n['discord_webhook'] ); ?>"></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Notify on', 'kanbanwp' ); ?></th>
				<td>
					<label style="display:block;margin-bottom:4px;"><input type="checkbox" name="kanbanwp_settings[notifications][notify_on_assign]" value="1" <?php checked( $n['notify_on_assign'], 1 ); ?>> <?php esc_html_e( 'Task assignment', 'kanbanwp' ); ?></label>
					<label style="display:block;margin-bottom:4px;"><input type="checkbox" name="kanbanwp_settings[notifications][notify_on_mention]" value="1" <?php checked( $n['notify_on_mention'], 1 ); ?>> <?php esc_html_e( 'Mentions in comments', 'kanbanwp' ); ?></label>
					<label style="display:block;"><input type="checkbox" name="kanbanwp_settings[notifications][notify_on_comment]" value="1" <?php checked( $n['notify_on_comment'], 1 ); ?>> <?php esc_html_e( 'New comments', 'kanbanwp' ); ?></label>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Render the MCP tab.
	 *
	 * @param array $settings Current settings.
	 */
	protected static function render_mcp_tab( $settings ) {
		$mcp = $settings['mcp'];
		?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Enable MCP server', 'kanbanwp' ); ?></th>
				<td><label><input type="checkbox" name="kanbanwp_settings[mcp][mcp_enabled]" value="1" <?php checked( $mcp['mcp_enabled'], 1 ); ?>> <?php esc_html_e( 'Allow AI agents to access boards via MCP', 'kanbanwp' ); ?></label></td>
			</tr>
			<tr>
				<th scope="row"><label for="mcp_token"><?php esc_html_e( 'MCP token', 'kanbanwp' ); ?></label></th>
				<td>
					<input type="text" id="mcp_token" class="regular-text code" readonly value="<?php echo esc_attr( $mcp['mcp_token'] ); ?>" data-kanbanwp-select>
					<p class="description"><?php esc_html_e( 'Bearer token AI agents use to authenticate with the MCP server. Keep it secret.', 'kanbanwp' ); ?></p>
					<p><input type="submit" name="kanbanwp_regenerate_token" class="button button-secondary" value="<?php esc_attr_e( 'Regenerate token', 'kanbanwp' ); ?>"></p>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Render the Integrations tab.
	 *
	 * @param array $settings Current settings.
	 */
	protected static function render_integrations_tab( $settings ) {
		$integrations = $settings['integrations'];
		$boards       = KanbanWP_Board::all(
			array(
				'archived' => 'all',
				'limit'    => 200,
				'orderby'  => 'name',
				'order'    => 'ASC',
			)
		);
		?>
		<p><?php esc_html_e( 'Map WooCommerce events to boards and stages.', 'kanbanwp' ); ?></p>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="wc_order_board"><?php esc_html_e( 'WooCommerce orders', 'kanbanwp' ); ?></label></th>
				<td>
					<?php self::render_board_stage_selects( 'wc_order_board', 'wc_order_stage', (int) $integrations['wc_order_board'], (int) $integrations['wc_order_stage'], $boards ); ?>
					<p class="description"><?php esc_html_e( 'New orders create a task on the selected board and stage.', 'kanbanwp' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="wc_product_board"><?php esc_html_e( 'WooCommerce products', 'kanbanwp' ); ?></label></th>
				<td>
					<?php self::render_board_stage_selects( 'wc_product_board', 'wc_product_stage', (int) $integrations['wc_product_board'], (int) $integrations['wc_product_stage'], $boards ); ?>
					<p class="description"><?php esc_html_e( 'New products create a task on the selected board and stage.', 'kanbanwp' ); ?></p>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Render board + stage dropdowns for an integration mapping.
	 *
	 * @param string $board_field  Board field name.
	 * @param string $stage_field  Stage field name.
	 * @param int    $board_value  Selected board ID.
	 * @param int    $stage_value  Selected stage ID.
	 * @param array  $boards       Board rows.
	 */
	protected static function render_board_stage_selects( $board_field, $stage_field, $board_value, $stage_value, $boards ) {
		?>
		<select name="kanbanwp_settings[integrations][<?php echo esc_attr( $board_field ); ?>]" id="<?php echo esc_attr( $board_field ); ?>">
			<option value="0"><?php esc_html_e( '— Disabled —', 'kanbanwp' ); ?></option>
			<?php foreach ( $boards as $board ) : ?>
				<option value="<?php echo esc_attr( $board->id ); ?>" <?php selected( $board_value, (int) $board->id ); ?>><?php echo esc_html( $board->name ); ?></option>
			<?php endforeach; ?>
		</select>
		<select name="kanbanwp_settings[integrations][<?php echo esc_attr( $stage_field ); ?>]" id="<?php echo esc_attr( $stage_field ); ?>">
			<option value="0"><?php esc_html_e( '— First stage —', 'kanbanwp' ); ?></option>
			<?php foreach ( $boards as $board ) : ?>
				<optgroup label="<?php echo esc_attr( $board->name ); ?>">
					<?php foreach ( KanbanWP_Stage::for_board( $board->id ) as $stage ) : ?>
						<option value="<?php echo esc_attr( $stage->id ); ?>" <?php selected( $stage_value, (int) $stage->id ); ?>><?php echo esc_html( $stage->name ); ?></option>
					<?php endforeach; ?>
				</optgroup>
			<?php endforeach; ?>
		</select>
		<?php
	}

	/**
	 * Render the Data tab.
	 *
	 * @param array $settings Current settings.
	 */
	protected static function render_data_tab( $settings ) {
		$general    = $settings['general'];
		$export_url = wp_nonce_url( admin_url( 'admin-post.php?action=kanbanwp_export_data' ), 'kanbanwp_export_data' );
		?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Export data', 'kanbanwp' ); ?></th>
				<td>
					<a href="<?php echo esc_url( $export_url ); ?>" class="button button-secondary"><?php esc_html_e( 'Download all data (JSON)', 'kanbanwp' ); ?></a>
					<p class="description"><?php esc_html_e( 'Exports all boards, tasks, comments and settings as JSON.', 'kanbanwp' ); ?></p>
				</td>
			</tr>
		</table>

		<h2><?php esc_html_e( 'Uninstall', 'kanbanwp' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Delete data on uninstall', 'kanbanwp' ); ?></th>
				<td>
					<label><input type="checkbox" name="kanbanwp_settings[general][delete_data_on_uninstall]" value="1" <?php checked( $general['delete_data_on_uninstall'], 1 ); ?>> <?php esc_html_e( 'Remove all KanbanWP tables and settings when the plugin is deleted', 'kanbanwp' ); ?></label>
				</td>
			</tr>
		</table>
		<p class="submit">
			<input type="submit" name="kanbanwp_settings_save" class="button button-primary" value="<?php esc_attr_e( 'Save settings', 'kanbanwp' ); ?>">
		</p>
		<?php
	}

	/**
	 * Handle settings form submission.
	 *
	 * Called on admin_init (before headers are sent) via KanbanWP_Admin::handle_actions().
	 */
	public static function handle_save() {
		check_admin_referer( 'kanbanwp_settings_save' );

		if ( ! current_user_can( 'kanbanwp_manage' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'kanbanwp' ) );
		}

		$tab   = isset( $_POST['kanbanwp_settings_tab'] ) ? sanitize_key( wp_unslash( $_POST['kanbanwp_settings_tab'] ) ) : 'general';
		$input = isset( $_POST['kanbanwp_settings'] ) ? wp_unslash( $_POST['kanbanwp_settings'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nested settings array; each field is sanitized individually below.
		if ( ! is_array( $input ) ) {
			$input = array();
		}

		$kanbanwp = kanbanwp();

		switch ( $tab ) {
			case 'general':
				$g         = isset( $input['general'] ) ? (array) $input['general'] : array();
				$templates = KanbanWP_Board::templates();
				$template  = isset( $g['default_board_template'] ) ? sanitize_key( $g['default_board_template'] ) : 'blank';
				if ( ! isset( $templates[ $template ] ) ) {
					$template = 'blank';
				}
				$kanbanwp->update_settings_section(
					'general',
					array(
						'default_board_template' => $template,
						'default_wip_limit'      => isset( $g['default_wip_limit'] ) ? absint( $g['default_wip_limit'] ) : 0,
						'allow_public_links'     => isset( $g['allow_public_links'] ) ? 1 : 0,
					)
				);
				break;

			case 'ai':
				$a        = isset( $input['ai'] ) ? (array) $input['ai'] : array();
				$provider = isset( $a['ai_provider'] ) ? sanitize_key( $a['ai_provider'] ) : 'openai';
				if ( ! in_array( $provider, array( 'openai', 'anthropic', 'gemini', 'custom' ), true ) ) {
					$provider = 'openai';
				}
				$values = array(
					'ai_provider'          => $provider,
					'ai_model'             => isset( $a['ai_model'] ) ? sanitize_text_field( $a['ai_model'] ) : '',
					'ai_base_url'          => isset( $a['ai_base_url'] ) ? KanbanWP_AI_Custom::clean_base_url( $a['ai_base_url'] ) : '',
					'ai_monthly_token_cap' => isset( $a['ai_monthly_token_cap'] ) ? absint( $a['ai_monthly_token_cap'] ) : 0,
					'ai_allowed_roles'     => array(),
				);
				if ( isset( $a['ai_api_key'] ) && '' !== $a['ai_api_key'] ) {
					$values['ai_api_key'] = KanbanWP_AI::encrypt_key( sanitize_text_field( $a['ai_api_key'] ) );
				}
				if ( isset( $a['ai_allowed_roles'] ) && is_array( $a['ai_allowed_roles'] ) ) {
					$editable = array_keys( get_editable_roles() );
					foreach ( $a['ai_allowed_roles'] as $role_key ) {
						$role_key = sanitize_key( $role_key );
						if ( in_array( $role_key, $editable, true ) ) {
							$values['ai_allowed_roles'][] = $role_key;
						}
					}
				}
				$kanbanwp->update_settings_section( 'ai', $values );
				break;

			case 'ai_prompts':
				$p       = isset( $input['ai_prompts'] ) ? (array) $input['ai_prompts'] : array();
				$allowed = array_merge( array( KanbanWP_AI_Prompts::GLOBAL_KEY ), array_keys( KanbanWP_AI_Prompts::features() ) );
				$prompts = array();
				foreach ( $allowed as $pkey ) {
					$prompts[ $pkey ] = isset( $p[ $pkey ] ) ? KanbanWP_AI_Prompts::sanitize( $p[ $pkey ] ) : '';
				}
				$kanbanwp->update_settings_section( 'ai_prompts', $prompts );
				break;

			case 'notifications':
				$n         = isset( $input['notifications'] ) ? (array) $input['notifications'] : array();
				$frequency = isset( $n['digest_frequency'] ) ? sanitize_key( $n['digest_frequency'] ) : 'daily';
				if ( ! in_array( $frequency, array( 'daily', 'weekly', 'none' ), true ) ) {
					$frequency = 'daily';
				}
				$digest_time = isset( $n['digest_time'] ) ? sanitize_text_field( $n['digest_time'] ) : '08:00';
				if ( ! preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $digest_time ) ) {
					$digest_time = '08:00';
				}
				$kanbanwp->update_settings_section(
					'notifications',
					array(
						'email_notifications' => isset( $n['email_notifications'] ) ? 1 : 0,
						'digest_frequency'    => $frequency,
						'digest_time'         => $digest_time,
						'slack_webhook'       => isset( $n['slack_webhook'] ) ? esc_url_raw( $n['slack_webhook'] ) : '',
						'discord_webhook'     => isset( $n['discord_webhook'] ) ? esc_url_raw( $n['discord_webhook'] ) : '',
						'notify_on_assign'    => isset( $n['notify_on_assign'] ) ? 1 : 0,
						'notify_on_mention'   => isset( $n['notify_on_mention'] ) ? 1 : 0,
						'notify_on_comment'   => isset( $n['notify_on_comment'] ) ? 1 : 0,
					)
				);
				break;

			case 'mcp':
				$m      = isset( $input['mcp'] ) ? (array) $input['mcp'] : array();
				$values = array(
					'mcp_enabled' => isset( $m['mcp_enabled'] ) ? 1 : 0,
				);
				if ( isset( $_POST['kanbanwp_regenerate_token'] ) ) {
					$values['mcp_token'] = bin2hex( random_bytes( 24 ) );
				}
				$kanbanwp->update_settings_section( 'mcp', $values );
				$tab_msg = isset( $_POST['kanbanwp_regenerate_token'] ) ? 'token_regenerated' : 'settings_saved';
				wp_safe_redirect( add_query_arg( array( 'kanbanwp_msg' => $tab_msg ), admin_url( 'admin.php?page=kanbanwp-settings&tab=mcp' ) ) );
				exit;

			case 'integrations':
				$i      = isset( $input['integrations'] ) ? (array) $input['integrations'] : array();
				$values = array();
				foreach ( array( 'wc_order', 'wc_product' ) as $prefix ) {
					$board_id = isset( $i[ $prefix . '_board' ] ) ? absint( $i[ $prefix . '_board' ] ) : 0;
					$stage_id = isset( $i[ $prefix . '_stage' ] ) ? absint( $i[ $prefix . '_stage' ] ) : 0;
					// Keep the stage only when it belongs to the chosen board; 0 means its first stage.
					if ( $stage_id ) {
						$stage = $board_id ? KanbanWP_Stage::get( $stage_id ) : null;
						if ( ! $stage || (int) $stage->board_id !== $board_id ) {
							$stage_id = 0;
						}
					}
					$values[ $prefix . '_board' ] = $board_id;
					$values[ $prefix . '_stage' ] = $stage_id;
				}
				$kanbanwp->update_settings_section( 'integrations', $values );
				break;

			case 'data':
				$g = isset( $input['general'] ) ? (array) $input['general'] : array();
				$kanbanwp->update_settings_section(
					'general',
					array(
						'delete_data_on_uninstall' => isset( $g['delete_data_on_uninstall'] ) ? 1 : 0,
					)
				);
				break;
		}

		wp_safe_redirect( add_query_arg( 'kanbanwp_msg', 'settings_saved', admin_url( 'admin.php?page=kanbanwp-settings&tab=' . $tab ) ) );
		exit;
	}

	/**
	 * Handle the JSON export download (admin-post).
	 */
	public static function handle_export() {
		if ( ! current_user_can( 'kanbanwp_manage' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'kanbanwp' ) );
		}

		check_admin_referer( 'kanbanwp_export_data' );

		global $wpdb;

		$export = array(
			'plugin'   => 'kanbanwp',
			'version'  => KANBANWP_VERSION,
			'exported' => KanbanWP_DB::now(),
			'settings' => kanbanwp()->settings(),
			'data'     => array(),
		);

		// Never put credentials in a download.
		unset(
			$export['settings']['ai']['ai_api_key'],
			$export['settings']['mcp']['mcp_token'],
			$export['settings']['notifications']['slack_webhook'],
			$export['settings']['notifications']['discord_webhook']
		);

		foreach ( array( 'boards', 'stages', 'tasks', 'comments', 'activity', 'board_members', 'labels', 'notifications', 'views', 'ai_usage', 'webhooks' ) as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
			$export['data'][ $table ] = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', KanbanWP_DB::table( $table ) ), ARRAY_A );
		}

		// Webhook signing secrets are credentials too.
		foreach ( (array) $export['data']['webhooks'] as $i => $row ) {
			unset( $export['data']['webhooks'][ $i ]['secret'] );
		}

		// Public share tokens give read access to a board; drop them from board settings.
		foreach ( (array) $export['data']['boards'] as $i => $row ) {
			if ( empty( $row['settings'] ) ) {
				continue;
			}
			$board_settings = json_decode( (string) $row['settings'], true );
			if ( is_array( $board_settings ) && array_key_exists( 'public_token', $board_settings ) ) {
				unset( $board_settings['public_token'] );
				$export['data']['boards'][ $i ]['settings'] = wp_json_encode( $board_settings );
			}
		}

		$filename = 'kanbanwp-export-' . gmdate( 'Ymd-His' ) . '.json';

		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=' . $filename );
		echo wp_json_encode( $export, JSON_PRETTY_PRINT );
		exit;
	}
}

add_action( 'kanbanwp_init', array( 'KanbanWP_Admin_Settings', 'init' ) );
