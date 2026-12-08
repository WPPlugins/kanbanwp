<?php
/**
 * WordPress admin integration: menus and board pages.
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers admin menus, enqueues board-app assets and adds action links.
 */
class KanbanWP_Admin {

	/**
	 * Hook into WordPress from kanbanwp_init.
	 */
	public static function init() {
		// Priority 5 so the parent menu exists before submenus (priority 10) are added.
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ), 5 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_enqueue_scripts' ) );
		add_action( 'admin_init', array( __CLASS__, 'handle_actions' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( KANBANWP_FILE ), array( __CLASS__, 'plugin_action_links' ) );
	}

	/**
	 * Handle form submissions and row actions on admin_init, before headers
	 * are sent, so redirects work reliably.
	 */
	public static function handle_actions() {
		if ( ! is_admin() ) {
			return;
		}

		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Routing only; each handler verifies its own nonce.

		if ( 'kanbanwp' === $page ) {
			if ( ! current_user_can( 'kanbanwp_manage' ) ) {
				return;
			}
			self::handle_board_actions();
		} elseif ( 'kanbanwp-settings' === $page && ( isset( $_POST['kanbanwp_settings_save'] ) || isset( $_POST['kanbanwp_regenerate_token'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Routing only; handle_save() calls check_admin_referer().
			KanbanWP_Admin_Settings::handle_save();
		}
	}

	/**
	 * Register menus.
	 */
	public static function admin_menu() {
		add_menu_page(
			__( 'KanbanWP', 'kanbanwp' ),
			__( 'KanbanWP', 'kanbanwp' ),
			'kanbanwp_manage',
			'kanbanwp',
			array( __CLASS__, 'render_boards_page' ),
			'dashicons-columns',
			30
		);

		add_submenu_page(
			'kanbanwp',
			__( 'Boards', 'kanbanwp' ),
			__( 'Boards', 'kanbanwp' ),
			'kanbanwp_manage',
			'kanbanwp',
			array( __CLASS__, 'render_boards_page' )
		);

		// Hidden board screen (no menu entry).
		$hook = add_submenu_page(
			'', // No parent, so no menu entry. Not null: that gives PHP 8.1 notices on older WordPress.
			__( 'Board', 'kanbanwp' ),
			__( 'Board', 'kanbanwp' ),
			'kanbanwp_manage',
			'kanbanwp-board',
			array( __CLASS__, 'render_board_page' )
		);
		// Pages without a parent menu get no title, which leaves admin-header.php passing null to strip_tags().
		add_action(
			'load-' . $hook,
			function () {
				$GLOBALS['title'] = __( 'Board', 'kanbanwp' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			}
		);
	}

	/**
	 * Enqueue admin assets on KanbanWP screens only.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public static function admin_enqueue_scripts( $hook ) {
		if ( false === strpos( $hook, 'kanbanwp' ) ) {
			return;
		}

		wp_enqueue_style(
			'kanbanwp-admin',
			KANBANWP_URL . 'assets/css/admin.css',
			array(),
			KANBANWP_VERSION
		);
	}

	/**
	 * Add Settings link to the plugin action links.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public static function plugin_action_links( $links ) {
		$settings_link = sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( 'admin.php?page=kanbanwp-settings' ) ),
			esc_html__( 'Settings', 'kanbanwp' )
		);
		array_unshift( $links, $settings_link );
		return $links;
	}

	/**
	 * Handle board row actions and the create-board form.
	 */
	protected static function handle_board_actions() {
		// Row actions (GET).
		if ( isset( $_GET['action'], $_GET['board'], $_GET['_wpnonce'] ) ) {
			$nonce = sanitize_key( wp_unslash( $_GET['_wpnonce'] ) );
			if ( ! wp_verify_nonce( $nonce, 'kanbanwp_board_action' ) ) {
				wp_die( esc_html__( 'Security check failed.', 'kanbanwp' ) );
			}

			$action   = sanitize_key( wp_unslash( $_GET['action'] ) );
			$board_id = absint( $_GET['board'] );
			$msg      = '';

			switch ( $action ) {
				case 'archive':
					KanbanWP_Board::update( $board_id, array( 'archived' => 1 ) );
					$msg = 'archived';
					break;
				case 'unarchive':
					KanbanWP_Board::update( $board_id, array( 'archived' => 0 ) );
					$msg = 'unarchived';
					break;
				case 'favorite':
					KanbanWP_Board::update( $board_id, array( 'favorite' => 1 ) );
					$msg = 'favorited';
					break;
				case 'unfavorite':
					KanbanWP_Board::update( $board_id, array( 'favorite' => 0 ) );
					$msg = 'unfavorited';
					break;
				case 'duplicate':
					$new_id = KanbanWP_Board::duplicate( $board_id );
					if ( is_wp_error( $new_id ) ) {
						$msg = 'duplicate_failed';
					} else {
						wp_safe_redirect( admin_url( 'admin.php?page=kanbanwp-board&board=' . absint( $new_id ) ) );
						exit;
					}
					break;
				case 'delete':
					KanbanWP_Board::delete( $board_id );
					$msg = 'deleted';
					break;
			}

			$redirect = remove_query_arg( array( 'action', 'board', '_wpnonce' ) );
			if ( $msg ) {
				$redirect = add_query_arg( 'kanbanwp_msg', $msg, $redirect );
			}
			wp_safe_redirect( $redirect );
			exit;
		}

		// Create form (POST).
		if ( isset( $_POST['kanbanwp_create_board'] ) ) {
			check_admin_referer( 'kanbanwp_create_board' );

			$board_id = KanbanWP_Board::create(
				array(
					'name'     => isset( $_POST['board_name'] ) ? sanitize_text_field( wp_unslash( $_POST['board_name'] ) ) : '',
					'template' => isset( $_POST['board_template'] ) ? sanitize_key( wp_unslash( $_POST['board_template'] ) ) : 'blank',
					'folder'   => isset( $_POST['board_folder'] ) ? sanitize_text_field( wp_unslash( $_POST['board_folder'] ) ) : '',
				)
			);

			if ( is_wp_error( $board_id ) ) {
				wp_safe_redirect( add_query_arg( 'kanbanwp_msg', 'create_failed', admin_url( 'admin.php?page=kanbanwp' ) ) );
				exit;
			}

			wp_safe_redirect( admin_url( 'admin.php?page=kanbanwp-board&board=' . absint( $board_id ) ) );
			exit;
		}
	}

	/**
	 * Render an admin notice for board-page messages.
	 */
	public static function render_notices() {
		if ( ! isset( $_GET['kanbanwp_msg'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only notice key after redirect.
			return;
		}

		$messages = array(
			'archived'          => __( 'Board archived.', 'kanbanwp' ),
			'unarchived'        => __( 'Board restored.', 'kanbanwp' ),
			'favorited'         => __( 'Board added to favorites.', 'kanbanwp' ),
			'unfavorited'       => __( 'Board removed from favorites.', 'kanbanwp' ),
			'deleted'           => __( 'Board deleted.', 'kanbanwp' ),
			'create_failed'     => __( 'Could not create the board. Please try again.', 'kanbanwp' ),
			'duplicate_failed'  => __( 'Could not duplicate the board. Please try again.', 'kanbanwp' ),
			'settings_saved'    => __( 'Settings saved.', 'kanbanwp' ),
			'token_regenerated' => __( 'MCP token regenerated.', 'kanbanwp' ),
		);

		$key = sanitize_key( wp_unslash( $_GET['kanbanwp_msg'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only notice key, matched against a fixed list.
		if ( isset( $messages[ $key ] ) ) {
			$class = in_array( $key, array( 'create_failed', 'duplicate_failed' ), true ) ? 'notice-error' : 'notice-success';
			printf(
				'<div class="notice %s is-dismissible"><p>%s</p></div>',
				esc_attr( $class ),
				esc_html( $messages[ $key ] )
			);
		}
	}

	/**
	 * Get distinct folder names across boards.
	 *
	 * @return array
	 */
	protected static function get_folders() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		return (array) $wpdb->get_col(
			$wpdb->prepare( 'SELECT DISTINCT folder FROM %i WHERE folder != %s ORDER BY folder ASC', KanbanWP_DB::table( 'boards' ), '' )
		);
	}

	/**
	 * Render the boards list page.
	 */
	public static function render_boards_page() {
		if ( ! current_user_can( 'kanbanwp_manage' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'kanbanwp' ) );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only list filters for display.
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$folder = isset( $_GET['folder'] ) ? sanitize_text_field( wp_unslash( $_GET['folder'] ) ) : '';
		$view   = ( isset( $_GET['view'] ) && 'archived' === $_GET['view'] ) ? 'archived' : 'active';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$boards = KanbanWP_Board::all(
			array(
				'archived' => 'archived' === $view ? 1 : 0,
				'search'   => $search,
				'folder'   => $folder,
				'orderby'  => 'updated_at',
				'order'    => 'DESC',
				'limit'    => 100,
			)
		);

		$templates       = KanbanWP_Board::templates();
		$folders         = self::get_folders();
		$action_base_url = admin_url( 'admin.php?page=kanbanwp' );
		?>
		<div class="wrap kanbanwp-admin">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Boards', 'kanbanwp' ); ?></h1>
			<hr class="wp-header-end">

			<?php self::render_notices(); ?>

			<div class="kanbanwp-card">
				<h2><?php esc_html_e( 'Create a board', 'kanbanwp' ); ?></h2>
				<form method="post" action="">
					<?php wp_nonce_field( 'kanbanwp_create_board' ); ?>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="board_name"><?php esc_html_e( 'Board name', 'kanbanwp' ); ?></label></th>
							<td><input type="text" name="board_name" id="board_name" class="regular-text" required></td>
						</tr>
						<tr>
							<th scope="row"><label for="board_template"><?php esc_html_e( 'Template', 'kanbanwp' ); ?></label></th>
							<td>
								<select name="board_template" id="board_template">
									<?php foreach ( $templates as $key => $template ) : ?>
										<option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $template['label'] ); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="board_folder"><?php esc_html_e( 'Folder', 'kanbanwp' ); ?></label></th>
							<td><input type="text" name="board_folder" id="board_folder" class="regular-text" list="kanbanwp-folders" placeholder="<?php esc_attr_e( 'Optional', 'kanbanwp' ); ?>">
								<datalist id="kanbanwp-folders">
									<?php foreach ( $folders as $existing_folder ) : ?>
										<option value="<?php echo esc_attr( $existing_folder ); ?>"></option>
									<?php endforeach; ?>
								</datalist>
							</td>
						</tr>
					</table>
					<p class="submit">
						<input type="submit" name="kanbanwp_create_board" class="button button-primary" value="<?php esc_attr_e( 'Create board', 'kanbanwp' ); ?>">
					</p>
				</form>
			</div>

			<ul class="subsubsub">
				<li>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=kanbanwp' ) ); ?>" class="<?php echo 'active' === $view ? 'current' : ''; ?>">
						<?php esc_html_e( 'Active', 'kanbanwp' ); ?>
					</a> |
				</li>
				<li>
					<a href="<?php echo esc_url( add_query_arg( 'view', 'archived', $action_base_url ) ); ?>" class="<?php echo 'archived' === $view ? 'current' : ''; ?>">
						<?php esc_html_e( 'Archived', 'kanbanwp' ); ?>
					</a>
				</li>
			</ul>

			<form method="get" action="">
				<input type="hidden" name="page" value="kanbanwp">
				<?php if ( 'archived' === $view ) : ?>
					<input type="hidden" name="view" value="archived">
				<?php endif; ?>
				<p class="search-box">
					<label class="screen-reader-text" for="kanbanwp-search"><?php esc_html_e( 'Search boards', 'kanbanwp' ); ?></label>
					<input type="search" id="kanbanwp-search" name="s" value="<?php echo esc_attr( $search ); ?>">
					<select name="folder">
						<option value=""><?php esc_html_e( 'All folders', 'kanbanwp' ); ?></option>
						<?php foreach ( $folders as $existing_folder ) : ?>
							<option value="<?php echo esc_attr( $existing_folder ); ?>" <?php selected( $folder, $existing_folder ); ?>><?php echo esc_html( $existing_folder ); ?></option>
						<?php endforeach; ?>
					</select>
					<input type="submit" class="button" value="<?php esc_attr_e( 'Filter', 'kanbanwp' ); ?>">
				</p>
			</form>

			<table class="wp-list-table widefat fixed striped kanbanwp-boards-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Board', 'kanbanwp' ); ?></th>
						<th><?php esc_html_e( 'Template', 'kanbanwp' ); ?></th>
						<th><?php esc_html_e( 'Folder', 'kanbanwp' ); ?></th>
						<th><?php esc_html_e( 'Tasks', 'kanbanwp' ); ?></th>
						<th><?php esc_html_e( 'Favorite', 'kanbanwp' ); ?></th>
						<th><?php esc_html_e( 'Updated', 'kanbanwp' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $boards ) ) : ?>
						<tr><td colspan="6"><?php esc_html_e( 'No boards found.', 'kanbanwp' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $boards as $board ) : ?>
							<?php
							$board_url      = admin_url( 'admin.php?page=kanbanwp-board&board=' . absint( $board->id ) );
							// 'none' means the board was built without a template (import, duplicate, AI, CLI).
							if ( '' === $board->template || 'none' === $board->template ) {
								$template_label = '—';
							} else {
								$template_label = isset( $templates[ $board->template ] ) ? $templates[ $board->template ]['label'] : $board->template;
							}
							$row_actions    = array(
								'open' => sprintf( '<a href="%s">%s</a>', esc_url( $board_url ), esc_html__( 'Open', 'kanbanwp' ) ),
							);
							if ( 'archived' === $view ) {
								$row_actions['unarchive'] = sprintf(
									'<a href="%s">%s</a>',
									esc_url(
										wp_nonce_url(
											add_query_arg(
												array(
													'action' => 'unarchive',
													'board'  => $board->id,
												),
												$action_base_url
											),
											'kanbanwp_board_action',
											'_wpnonce'
										)
									),
									esc_html__( 'Restore', 'kanbanwp' )
								);
							} else {
								$row_actions['archive'] = sprintf(
									'<a href="%s">%s</a>',
									esc_url(
										wp_nonce_url(
											add_query_arg(
												array(
													'action' => 'archive',
													'board'  => $board->id,
												),
												$action_base_url
											),
											'kanbanwp_board_action',
											'_wpnonce'
										)
									),
									esc_html__( 'Archive', 'kanbanwp' )
								);
							}
							$row_actions['duplicate']                                    = sprintf(
								'<a href="%s">%s</a>',
								esc_url(
									wp_nonce_url(
										add_query_arg(
											array(
												'action' => 'duplicate',
												'board'  => $board->id,
											),
											$action_base_url
										),
										'kanbanwp_board_action',
										'_wpnonce'
									)
								),
								esc_html__( 'Duplicate', 'kanbanwp' )
							);
							$row_actions[ $board->favorite ? 'unfavorite' : 'favorite' ] = sprintf(
								'<a href="%s">%s</a>',
								esc_url(
									wp_nonce_url(
										add_query_arg(
											array(
												'action' => $board->favorite ? 'unfavorite' : 'favorite',
												'board'  => $board->id,
											),
											$action_base_url
										),
										'kanbanwp_board_action',
										'_wpnonce'
									)
								),
								$board->favorite ? esc_html__( 'Unfavorite', 'kanbanwp' ) : esc_html__( 'Favorite', 'kanbanwp' )
							);
							$row_actions['delete']                                       = sprintf(
								'<a href="%s" class="kanbanwp-delete" data-kanbanwp-confirm="%s">%s</a>',
								esc_url(
									wp_nonce_url(
										add_query_arg(
											array(
												'action' => 'delete',
												'board'  => $board->id,
											),
											$action_base_url
										),
										'kanbanwp_board_action',
										'_wpnonce'
									)
								),
								esc_attr__( 'Delete this board and all of its tasks? This cannot be undone.', 'kanbanwp' ),
								esc_html__( 'Delete', 'kanbanwp' )
							);
							?>
							<tr>
								<td>
									<strong><a href="<?php echo esc_url( $board_url ); ?>"><?php echo esc_html( $board->name ); ?></a></strong>
									<?php if ( $board->favorite ) : ?>
										<span class="kanbanwp-star" aria-label="<?php esc_attr_e( 'Favorite', 'kanbanwp' ); ?>">&#9733;</span>
									<?php endif; ?>
									<div class="row-actions"><?php echo wp_kses_post( implode( ' | ', $row_actions ) ); ?></div>
								</td>
								<td><?php echo esc_html( $template_label ); ?></td>
								<td><?php echo $board->folder ? esc_html( $board->folder ) : '&mdash;'; ?></td>
								<td><?php echo esc_html( number_format_i18n( KanbanWP_Board::count_tasks( $board->id, current_user_can( 'kanbanwp_view_internal', (int) $board->id ) ) ) ); ?></td>
								<td><?php echo $board->favorite ? esc_html__( 'Yes', 'kanbanwp' ) : esc_html__( 'No', 'kanbanwp' ); ?></td>
								<td><?php echo esc_html( mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $board->updated_at ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Render the single-board screen that hosts the board app.
	 */
	public static function render_board_page() {
		$board_id = isset( $_GET['board'] ) ? absint( $_GET['board'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only board ID for display; access checked below.
		$board    = $board_id ? KanbanWP_Board::get( $board_id ) : null;

		if ( ! $board ) {
			wp_die( esc_html__( 'Board not found.', 'kanbanwp' ) );
		}

		$check = KanbanWP_Capabilities::require_board( $board_id, 'view' );
		if ( is_wp_error( $check ) ) {
			wp_die( esc_html( $check->get_error_message() ) );
		}

		self::enqueue_board_app( $board_id );
		?>
		<div class="wrap kanbanwp-admin kanbanwp-board-wrap">
			<h1 class="wp-heading-inline"><?php echo esc_html( $board->name ); ?></h1>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=kanbanwp' ) ); ?>" class="page-title-action"><?php esc_html_e( 'All boards', 'kanbanwp' ); ?></a>
			<hr class="wp-header-end">
			<div id="kanbanwp-app" class="kanbanwp-app-mount" data-board-id="<?php echo esc_attr( $board_id ); ?>">
				<?php if ( ! file_exists( KANBANWP_PATH . 'assets/js/kanbanwp-app.js' ) ) : ?>
					<div class="notice notice-info inline"><p><?php esc_html_e( 'The board app assets are not built yet. The board interface will appear here once they are available.', 'kanbanwp' ); ?></p></div>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Enqueue the board app script and styles when their files exist.
	 *
	 * @param int $board_id Board ID.
	 */
	public static function enqueue_board_app( $board_id ) {
		$board_id   = absint( $board_id );
		$can_upload = current_user_can( 'upload_files' );

		// Attachments and cover images use the WordPress media modal.
		if ( $can_upload ) {
			wp_enqueue_media();
		}

		$js_path = KANBANWP_PATH . 'assets/js/kanbanwp-app.js';
		if ( file_exists( $js_path ) ) {
			$can_edit = (bool) KanbanWP_Capabilities::user_can_board( get_current_user_id(), $board_id, 'edit' );
			wp_enqueue_script(
				'kanbanwp-board-app',
				KANBANWP_URL . 'assets/js/kanbanwp-app.js',
				array( 'wp-i18n' ),
				KANBANWP_VERSION,
				true
			);
			wp_set_script_translations( 'kanbanwp-board-app', 'kanbanwp', KANBANWP_PATH . 'languages' );

			wp_localize_script(
				'kanbanwp-board-app',
				'kanbanwpApp',
				array(
					'boardId'         => $board_id,
					'currentUserId'   => get_current_user_id(),
					'currentUserName' => wp_get_current_user()->display_name,
					'canManage'       => (bool) KanbanWP_Capabilities::user_can_board( get_current_user_id(), $board_id, 'manage' ),
					'readOnly'        => false,
					'canUpload'       => (bool) $can_upload,
				) + self::app_shared_config( $can_edit )
			);
			self::add_trusted_app_config();
		}

		$css_path = KANBANWP_PATH . 'assets/css/kanbanwp-board.css';
		if ( file_exists( $css_path ) ) {
			wp_enqueue_style(
				'kanbanwp-board-css',
				KANBANWP_URL . 'assets/css/kanbanwp-board.css',
				array(),
				KANBANWP_VERSION
			);
		}
	}

	/**
	 * Config keys the board app needs on every screen (wp-admin board page
	 * and the front-end portal).
	 *
	 * @param bool $can_edit Whether the user can edit the board (AI routes need it).
	 * @return array
	 */
	public static function app_shared_config( $can_edit ) {
		$user_id = get_current_user_id();
		$ai      = false;
		if ( $can_edit ) {
			$ai = (bool) KanbanWP_AI::user_can_use( $user_id );
		}
		return array(
			// Hours; task and comment times from the API are in site time.
			'gmtOffset' => (float) get_option( 'gmt_offset', 0 ),
			'aiEnabled' => (bool) $ai,
		);
	}

	/**
	 * Give the board app its REST URL, AJAX URL, admin URL and REST nonce.
	 *
	 * These go in an inline script printed before kanbanwp-app.js, and the app
	 * reads them only from window.kanbanwpTrusted. Mount markup (data-kwp-config)
	 * can come from post content, so it must never decide where the app sends
	 * the user's nonce.
	 */
	public static function add_trusted_app_config() {
		static $added = false;
		if ( $added ) {
			return;
		}
		$added = true;
		wp_add_inline_script(
			'kanbanwp-board-app',
			'window.kanbanwpTrusted = ' . wp_json_encode(
				array(
					'restUrl'  => esc_url_raw( rest_url( 'kanbanwp/v1' ) ),
					// Used to fetch a fresh REST nonce when the page has been open a long time.
					'ajaxUrl'  => esc_url_raw( admin_url( 'admin-ajax.php' ) ),
					'adminUrl' => esc_url_raw( admin_url() ),
					'nonce'    => wp_create_nonce( 'wp_rest' ),
				)
			) . ';',
			'before'
		);
	}
}

add_action( 'kanbanwp_init', array( 'KanbanWP_Admin', 'init' ) );
