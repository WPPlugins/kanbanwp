<?php
/**
 * KanbanWP — Import / Export admin page.
 *
 * Submenu "Import / Export" (capability kanbanwp_manage) with:
 *  - Upload forms for Trello JSON, CSV, and KanbanWP JSON imports
 *    (admin-post handlers with nonces).
 *  - A legacy importer panel: Detect + dry-run + import.
 *  - An export panel: pick a board, download its JSON export via the REST
 *    export route (nonce-authenticated URL).
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class KanbanWP_Admin_Import {

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_scripts' ) );
		add_action( 'admin_post_kanbanwp_import_trello', array( __CLASS__, 'handle_trello' ) );
		add_action( 'admin_post_kanbanwp_import_csv', array( __CLASS__, 'handle_csv' ) );
		add_action( 'admin_post_kanbanwp_import_json', array( __CLASS__, 'handle_json' ) );
		add_action( 'admin_post_kanbanwp_import_legacy', array( __CLASS__, 'handle_legacy' ) );
	}

	/**
	 * Register the submenu.
	 */
	public static function register_menu() {
		$parent = apply_filters( 'kanbanwp_admin_parent_slug', 'kanbanwp' );
		add_submenu_page(
			$parent,
			__( 'Import / Export', 'kanbanwp' ),
			__( 'Import / Export', 'kanbanwp' ),
			'kanbanwp_manage',
			'kanbanwp-import-export',
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Load the export button script on the Import / Export page only.
	 */
	public static function enqueue_scripts() {
		if ( ! self::is_own_page() ) {
			return;
		}
		wp_enqueue_script( 'kanbanwp-admin-import', KANBANWP_URL . 'assets/js/kanbanwp-admin-import.js', array(), KANBANWP_VERSION, true );
		wp_localize_script(
			'kanbanwp-admin-import',
			'kanbanwpImport',
			array(
				'exportUrl' => esc_url_raw( rest_url( 'kanbanwp/v1/export/board/' ) ),
				'nonce'     => wp_create_nonce( 'wp_rest' ),
			)
		);
	}

	/**
	 * Whether the current admin screen is the Import / Export page.
	 *
	 * @return bool
	 */
	protected static function is_own_page() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks the admin screen.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		return 'kanbanwp-import-export' === $page;
	}

	/**
	 * Render the page.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'kanbanwp_manage' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'kanbanwp' ) );
		}
		$boards = array();
		if ( is_callable( array( 'KanbanWP_Board', 'all' ) ) ) {
			foreach ( (array) KanbanWP_Board::all() as $board ) {
				$boards[] = is_object( $board ) ? $board : (object) $board;
			}
		}
		$detect = KanbanWP_Importer_Legacy::detect();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Import / Export', 'kanbanwp' ); ?></h1>

			<h2><?php esc_html_e( 'Import', 'kanbanwp' ); ?></h2>
			<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:16px;">
				<?php
				self::upload_card(
					__( 'Trello', 'kanbanwp' ),
					__( 'Upload a Trello board JSON export. Lists become stages; cards, labels, checklists, members and comments are imported.', 'kanbanwp' ),
					'kanbanwp_import_trello',
					'.json,application/json'
				);
				self::upload_card(
					__( 'CSV', 'kanbanwp' ),
					__( 'Upload a CSV with headers: title, description, stage, priority, assignee, due_date, start_date, labels, swimlane.', 'kanbanwp' ),
					'kanbanwp_import_csv',
					'.csv,text/csv'
				);
				self::upload_card(
					__( 'KanbanWP JSON', 'kanbanwp' ),
					__( 'Upload a KanbanWP board export (from the Export panel below) to restore or clone a board.', 'kanbanwp' ),
					'kanbanwp_import_json',
					'.json,application/json',
					true
				);
				?>
			</div>

			<h2 style="margin-top:24px;"><?php esc_html_e( 'Legacy importer', 'kanbanwp' ); ?></h2>
			<div class="card" style="max-width:720px;padding:16px;">
				<p><?php esc_html_e( 'Looks for data left behind by the old "Kanban for WordPress" plugin (tables containing "kanban", options starting with "kanban_").', 'kanbanwp' ); ?></p>
				<?php if ( $detect['found'] ) : ?>
					<p><strong><?php esc_html_e( 'Legacy data detected:', 'kanbanwp' ); ?></strong></p>
					<?php if ( $detect['tables'] ) : ?>
						<p><?php esc_html_e( 'Tables:', 'kanbanwp' ); ?> <code><?php echo esc_html( implode( ', ', $detect['tables'] ) ); ?></code></p>
					<?php endif; ?>
					<?php if ( $detect['options'] ) : ?>
						<p><?php esc_html_e( 'Options:', 'kanbanwp' ); ?> <code><?php echo esc_html( implode( ', ', array_slice( $detect['options'], 0, 20 ) ) ); ?></code></p>
					<?php endif; ?>
					<p>
						<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=kanbanwp_import_legacy&mode=dry-run' ), 'kanbanwp_import_legacy', 'kanbanwp_import_legacy_nonce' ) ); ?>">
							<?php esc_html_e( 'Dry-run (preview)', 'kanbanwp' ); ?>
						</a>
						<a class="button button-primary" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=kanbanwp_import_legacy&mode=import' ), 'kanbanwp_import_legacy', 'kanbanwp_import_legacy_nonce' ) ); ?>"
							data-kanbanwp-confirm="<?php esc_attr_e( 'Import legacy data now? This creates new boards and tasks.', 'kanbanwp' ); ?>">
							<?php esc_html_e( 'Import legacy data', 'kanbanwp' ); ?>
						</a>
					</p>
				<?php else : ?>
					<p><?php esc_html_e( 'No legacy Kanban data found on this site.', 'kanbanwp' ); ?></p>
				<?php endif; ?>
			</div>

			<h2 style="margin-top:24px;"><?php esc_html_e( 'Export', 'kanbanwp' ); ?></h2>
			<div class="card" style="max-width:720px;padding:16px;">
				<p><?php esc_html_e( 'Download a full JSON export of a board (stages, tasks with comments, labels, members, views). Re-import it with the KanbanWP JSON importer above.', 'kanbanwp' ); ?></p>
				<?php if ( $boards ) : ?>
				<p>
					<label for="kanbanwp-export-board"><?php esc_html_e( 'Board:', 'kanbanwp' ); ?></label>
					<select id="kanbanwp-export-board">
						<?php foreach ( $boards as $board ) : ?>
							<option value="<?php echo esc_attr( $board->id ); ?>">
								<?php echo esc_html( isset( $board->name ) && '' !== $board->name ? $board->name : $board->id ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<button type="button" class="button button-secondary" id="kanbanwp-export-btn">
						<?php esc_html_e( 'Download JSON', 'kanbanwp' ); ?>
					</button>
				</p>
				<?php else : ?>
					<p><?php esc_html_e( 'No boards to export yet.', 'kanbanwp' ); ?></p>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render one importer upload card.
	 *
	 * @param string $title  Card title.
	 * @param string $desc   Card description.
	 * @param string $action admin-post action name.
	 * @param string $accept File input accept attribute.
	 */
	protected static function upload_card( $title, $desc, $action, $accept, $restore_option = false ) {
		?>
		<div class="card" style="padding:16px;">
			<h3 style="margin-top:0;"><?php echo esc_html( $title ); ?></h3>
			<p><?php echo esc_html( $desc ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
				<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>" />
				<?php wp_nonce_field( $action, $action . '_nonce' ); ?>
				<p>
					<label><?php esc_html_e( 'New board title (optional):', 'kanbanwp' ); ?><br />
					<input type="text" name="board_title" class="regular-text" /></label>
				</p>
				<p><input type="file" name="import_file" accept="<?php echo esc_attr( $accept ); ?>" required /></p>
				<?php if ( $restore_option ) : ?>
					<p>
						<label><input type="checkbox" name="restore_users" value="1" />
						<?php esc_html_e( 'Restore members and authors', 'kanbanwp' ); ?></label><br />
						<span class="description"><?php esc_html_e( 'Only for an export of this site. Gives the users named in the file the board roles it lists, including admin. Leave it off for a file you did not make yourself.', 'kanbanwp' ); ?></span>
					</p>
				<?php endif; ?>
				<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Upload & import', 'kanbanwp' ); ?></button></p>
			</form>
		</div>
		<?php
	}

	/**
	 * Show the result notice after an import redirect. The text comes from a
	 * per-user transient, never from the URL.
	 */
	public static function notices() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only flag; the message itself is read from a per-user transient.
		if ( ! self::is_own_page() || ! isset( $_GET['kanbanwp_import_done'] ) ) {
			return;
		}
		$key    = self::result_key();
		$result = get_transient( $key );
		if ( ! is_array( $result ) || ! isset( $result['msg'] ) ) {
			return;
		}
		delete_transient( $key );
		printf(
			'<div class="notice %s is-dismissible"><p>%s</p></div>',
			! empty( $result['ok'] ) ? 'notice-success' : 'notice-error',
			esc_html( (string) $result['msg'] )
		);
	}

	/**
	 * Transient key for the current user's last import result.
	 *
	 * @return string
	 */
	protected static function result_key() {
		return 'kanbanwp_import_result_' . get_current_user_id();
	}

	/**
	 * Handle an uploaded import file for one of the three file importers.
	 *
	 * @param string $action      admin-post action name.
	 * @param string $importer    Importer class name.
	 * @param array  $extra_args  Extra importer args.
	 */
	protected static function handle_upload( $action, $importer, $extra_args = array() ) {
		check_admin_referer( $action, $action . '_nonce' );
		if ( ! current_user_can( 'kanbanwp_manage' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'kanbanwp' ) );
		}
		$redirect = add_query_arg( 'page', 'kanbanwp-import-export', admin_url( 'admin.php' ) );

		if ( empty( $_FILES['import_file']['tmp_name'] ) || ! is_uploaded_file( $_FILES['import_file']['tmp_name'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- tmp_name is a server-generated path, checked with is_uploaded_file().
			self::redirect_result( $redirect, false, __( 'No file was uploaded.', 'kanbanwp' ) );
		}
		// The file is read once and never stored, so it is not moved into the
		// uploads folder. wp_handle_upload() would also refuse .json for
		// everyone: application/json is not in WordPress's allowed upload types.
		$name  = isset( $_FILES['import_file']['name'] ) ? sanitize_file_name( wp_unslash( $_FILES['import_file']['name'] ) ) : '';
		$check = wp_check_filetype(
			$name,
			array(
				'json' => 'application/json',
				'csv'  => 'text/csv',
				'txt'  => 'text/plain',
			)
		);
		if ( ! $check['ext'] ) {
			self::redirect_result( $redirect, false, __( 'Upload a .json, .csv or .txt file.', 'kanbanwp' ) );
		}
		$tmp_path = $_FILES['import_file']['tmp_name']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Server-generated path, checked with is_uploaded_file() above.

		$args = array_merge(
			array( 'board_title' => isset( $_POST['board_title'] ) ? sanitize_text_field( wp_unslash( $_POST['board_title'] ) ) : '' ),
			$extra_args
		);
		// The importers read a file path only when told to (REST passes content).
		$args['from_file'] = true;
		$result            = call_user_func( array( $importer, 'import' ), $tmp_path, $args );

		if ( is_wp_error( $result ) ) {
			self::redirect_result( $redirect, false, $result->get_error_message() );
		}
		$message = sprintf(
			/* translators: 1: stages, 2: tasks */
			__( 'Import complete: %1$d stage(s), %2$d task(s).', 'kanbanwp' ),
			isset( $result['imported']['stages'] ) ? (int) $result['imported']['stages'] : 0,
			isset( $result['imported']['tasks'] ) ? (int) $result['imported']['tasks'] : 0
		);
		if ( ! empty( $result['board_id'] ) ) {
			$message .= ' ' . sprintf(
				/* translators: %d: board ID */
				__( 'Board ID: %d.', 'kanbanwp' ),
				(int) $result['board_id']
			);
		}
		if ( ! empty( $result['report']['users_note'] ) && is_string( $result['report']['users_note'] ) ) {
			$message .= ' ' . $result['report']['users_note'];
		}
		self::redirect_result( $redirect, true, $message );
	}

	/**
	 * Redirect back with a result notice. The message is kept in a
	 * short-lived per-user transient; the URL only carries a flag.
	 *
	 * @param string $redirect Base URL.
	 * @param bool   $ok       Success or failure.
	 * @param string $message  Message.
	 */
	protected static function redirect_result( $redirect, $ok, $message ) {
		set_transient(
			self::result_key(),
			array(
				'ok'  => (bool) $ok,
				'msg' => (string) $message,
			),
			5 * MINUTE_IN_SECONDS
		);
		wp_safe_redirect( add_query_arg( 'kanbanwp_import_done', '1', $redirect ) );
		exit;
	}

	/**
	 * Handle Trello upload.
	 */
	public static function handle_trello() {
		self::handle_upload( 'kanbanwp_import_trello', 'KanbanWP_Importer_Trello' );
	}

	/**
	 * Handle CSV upload.
	 */
	public static function handle_csv() {
		self::handle_upload( 'kanbanwp_import_csv', 'KanbanWP_Importer_CSV' );
	}

	/**
	 * Handle KanbanWP JSON upload.
	 */
	public static function handle_json() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_upload() checks the nonce before importing.
		$restore = ! empty( $_POST['restore_users'] );
		self::handle_upload( 'kanbanwp_import_json', 'KanbanWP_Importer_JSON', array( 'restore_users' => $restore ) );
	}

	/**
	 * Handle legacy detect dry-run / import.
	 */
	public static function handle_legacy() {
		check_admin_referer( 'kanbanwp_import_legacy', 'kanbanwp_import_legacy_nonce' );
		if ( ! current_user_can( 'kanbanwp_manage' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'kanbanwp' ) );
		}
		$redirect = add_query_arg( 'page', 'kanbanwp-import-export', admin_url( 'admin.php' ) );
		$mode     = isset( $_GET['mode'] ) ? sanitize_key( wp_unslash( $_GET['mode'] ) ) : 'dry-run';
		$result   = KanbanWP_Importer_Legacy::import( null, array( 'dry_run' => 'dry-run' === $mode ) );
		if ( is_wp_error( $result ) ) {
			self::redirect_result( $redirect, false, $result->get_error_message() );
		}
		if ( ! empty( $result['dry_run'] ) ) {
			$lines = array();
			foreach ( (array) $result['report']['boards'] as $b ) {
				$lines[] = sprintf(
					/* translators: 1: board title, 2: stages, 3: tasks */
					__( '"%1$s": %2$d stage(s), %3$d task(s)', 'kanbanwp' ),
					$b['title'],
					$b['stages'],
					$b['tasks']
				);
			}
			$message = __( 'Dry-run — nothing was created. Would import: ', 'kanbanwp' ) . implode( '; ', $lines );
			self::redirect_result( $redirect, true, $message );
		}
		$message = sprintf(
			/* translators: 1: stages, 2: tasks */
			__( 'Legacy import complete: %1$d stage(s), %2$d task(s).', 'kanbanwp' ),
			(int) $result['imported']['stages'],
			(int) $result['imported']['tasks']
		);
		self::redirect_result( $redirect, true, $message );
	}
}

KanbanWP_Admin_Import::init();
