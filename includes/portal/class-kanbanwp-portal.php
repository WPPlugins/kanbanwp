<?php
/**
 * KanbanWP — Client portal.
 *
 * Two rendering paths (documented split):
 *
 *  1. LOGGED-IN users: the [kanbanwp_board] shortcode (and the kanbanwp/board
 *     Gutenberg block) embeds workstream B's full board app. The same script
 *     handles B uses ('kanbanwp-board-app' / 'kanbanwp-board-css') are
 *     registered from the plugin assets when needed and enqueued, the app is
 *     localized as window.kanbanwpApp with the exact config B expects
 *     {restUrl, nonce, boardId, currentUserId, currentUserName, canManage,
 *     readOnly, adminUrl}, and window.KanbanWPApp.init() is called on
 *     #kanbanwp-app. readOnly is forced when the user lacks the 'edit'
 *     capability. Internal tasks and comments are filtered by B's own REST
 *     layer (can_view_internal), so 'client'-role board members only ever
 *     see what they may see.
 *
 *  2. PUBLIC token links: when 'allow_public_links' is on and ?kwp_token=
 *     matches the board setting 'public_token', a dedicated read-only
 *     snapshot is rendered by assets/js/kanbanwp-portal-public.js from
 *     GET /portal/board/{id}?token=. This path deliberately does NOT reuse
 *     B's REST routes (their permission callbacks cannot be extended from
 *     here); the payload contains only the board, stages, labels and
 *     non-internal tasks (no member data). Its styles are in
 *     assets/css/kanbanwp-public.css.
 *
 * Token management: POST /portal/token {board_id, revoke?} and
 * GET /portal/token?board_id= (board 'manage' capability). The token is stored
 * in the board settings under 'public_token'. Point the generated public URL
 * at the page holding the [kanbanwp_board] shortcode via the
 * 'kanbanwp_public_board_url' filter.
 *
 * Conventions (verified against workstream A): models return OBJECTS
 * ($board->name, $stage->name); task assignees/labels are JSON arrays of
 * STRING IDs.
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class KanbanWP_Portal {

	/**
	 * How many logged-in board apps this request has rendered, for unique
	 * element ids. The board app runs one board per page; the script shows a
	 * short notice in any further board container.
	 *
	 * @var int
	 */
	protected static $app_count = 0;

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_shortcode( 'kanbanwp_board', array( __CLASS__, 'shortcode' ) );
		add_action( 'init', array( __CLASS__, 'register_block' ) );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_render_public_page' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'enqueue_block_editor' ) );
	}

	/*
	--------------------------------------------------------------------- */
	/*
	Shortcode + block                                                       */
	/* --------------------------------------------------------------------- */

	/**
	 * [kanbanwp_board id="1" view="kanban"].
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string HTML.
	 */
	public static function shortcode( $atts ) {
		$atts     = shortcode_atts(
			array(
				'id'   => 0,
				'view' => 'kanban',
			),
			$atts,
			'kanbanwp_board'
		);
		$board_id = absint( $atts['id'] );
		$view     = sanitize_key( $atts['view'] );
		if ( ! $board_id ) {
			return '<p class="kanbanwp-error">' . esc_html__( 'KanbanWP: missing board ID.', 'kanbanwp' ) . '</p>';
		}
		if ( ! is_callable( array( 'KanbanWP_Board', 'get' ) ) || ! KanbanWP_Board::get( $board_id ) ) {
			return '<p class="kanbanwp-error">' . esc_html__( 'KanbanWP: board not found.', 'kanbanwp' ) . '</p>';
		}

		$user_id = get_current_user_id();

		// Path 1: logged-in user with portal access.
		if ( $user_id && function_exists( 'kanbanwp_get_setting' ) && kanbanwp_get_setting( 'portal_enabled', true )
			&& KanbanWP_Capabilities::user_can_board( $user_id, $board_id, 'view' ) ) {
			return self::render_app( $board_id, $view, $user_id );
		}

		// Path 2: public token link.
		if ( function_exists( 'kanbanwp_get_setting' ) && kanbanwp_get_setting( 'allow_public_links', false ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public share link; the token itself is the credential, checked with hash_equals().
			$token = isset( $_GET['kwp_token'] ) ? sanitize_text_field( wp_unslash( $_GET['kwp_token'] ) ) : '';
			if ( '' !== $token && self::token_valid( $board_id, $token ) ) {
				return self::render_public( $board_id, $view, $token );
			}
		}

		if ( ! $user_id ) {
			$login = '<a href="' . esc_url( wp_login_url( get_permalink() ) ) . '">' . esc_html__( 'log in', 'kanbanwp' ) . '</a>';
			return '<p class="kanbanwp-error">' . sprintf(
				/* translators: %s: login link */
				esc_html__( 'Please %s to view this board.', 'kanbanwp' ),
				$login
			) . '</p>';
		}
		return '<p class="kanbanwp-error">' . esc_html__( 'You do not have access to this board.', 'kanbanwp' ) . '</p>';
	}

	/**
	 * Serve /?kanbanwp_board={id}&kwp_token={token} as a standalone read-only page.
	 */
	public static function maybe_render_public_page() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Public share link; the token itself is the credential, checked with hash_equals().
		if ( ! isset( $_GET['kanbanwp_board'] ) || ! isset( $_GET['kwp_token'] ) ) {
			return;
		}
		$board_id = absint( wp_unslash( $_GET['kanbanwp_board'] ) );
		$token    = sanitize_text_field( wp_unslash( $_GET['kwp_token'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$allowed = function_exists( 'kanbanwp_get_setting' ) && kanbanwp_get_setting( 'allow_public_links', false );
		if ( ! $allowed || ! $board_id || ! is_callable( array( 'KanbanWP_Board', 'get' ) ) || ! KanbanWP_Board::get( $board_id ) || ! self::token_valid( $board_id, $token ) ) {
			status_header( 404 );
			nocache_headers();
			wp_die( esc_html__( 'This shared board link is invalid or has been disabled.', 'kanbanwp' ), esc_html__( 'Board not found', 'kanbanwp' ), array( 'response' => 404 ) );
		}

		$body = self::render_public( $board_id, 'kanban', $token );
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		// Base page style for the standalone share page, printed by wp_head().
		wp_register_style( 'kanbanwp-public-share', false, array(), KANBANWP_VERSION );
		wp_enqueue_style( 'kanbanwp-public-share' );
		wp_add_inline_style( 'kanbanwp-public-share', 'body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;margin:0;padding:16px;background:#fff;color:#1d2327}' );
		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title><?php echo esc_html( get_bloginfo( 'name' ) ); ?></title>
		<?php wp_head(); ?>
</head>
<body>
		<?php echo wp_kses_post( $body ); ?>
		<?php wp_footer(); ?>
</body>
</html>
		<?php
		exit;
	}

	/**
	 * Render the full board app for a logged-in user.
	 *
	 * @param int    $board_id Board ID.
	 * @param string $view     View slug.
	 * @param int    $user_id  User ID.
	 * @return string HTML.
	 */
	protected static function render_app( $board_id, $view, $user_id ) {
		++self::$app_count;
		$el_id = 1 === self::$app_count ? 'kanbanwp-app' : 'kanbanwp-app-' . (int) self::$app_count;

		$can_edit   = KanbanWP_Capabilities::user_can_board( $user_id, $board_id, 'edit' );
		$can_manage = KanbanWP_Capabilities::user_can_board( $user_id, $board_id, 'manage' );
		$user       = wp_get_current_user();
		$can_upload = $can_edit && current_user_can( 'upload_files' );
		// URLs and the REST nonce are not part of this config: they go in the
		// inline script added by KanbanWP_Admin::add_trusted_app_config().
		$config  = array(
			'boardId'         => (int) $board_id,
			'currentUserId'   => (int) $user_id,
			'currentUserName' => $user ? $user->display_name : '',
			'canManage'       => (bool) $can_manage,
			'readOnly'        => ! $can_edit,
			'canUpload'       => (bool) $can_upload,
			'view'            => $view,
		);
		$config += KanbanWP_Admin::app_shared_config( (bool) $can_edit );

		// Attachments and cover images use the WordPress media modal, which
		// front-end pages don't load by default.
		if ( $can_upload ) {
			wp_enqueue_media();
		}

		// Reuse B's app assets. A registers them on admin screens only, so
		// register them here from the plugin assets when needed.
		if ( ! wp_script_is( 'kanbanwp-board-app', 'registered' ) && defined( 'KANBANWP_PATH' ) && defined( 'KANBANWP_URL' ) ) {
			if ( file_exists( KANBANWP_PATH . 'assets/js/kanbanwp-app.js' ) ) {
				wp_register_script( 'kanbanwp-board-app', KANBANWP_URL . 'assets/js/kanbanwp-app.js', array( 'wp-i18n' ), KANBANWP_VERSION, true );
				wp_set_script_translations( 'kanbanwp-board-app', 'kanbanwp', KANBANWP_PATH . 'languages' );
			}
		}
		// The board config goes in the mount's data-kwp-config attribute below;
		// URLs and the nonce go in the inline script.
		if ( wp_script_is( 'kanbanwp-board-app', 'registered' ) ) {
			wp_enqueue_script( 'kanbanwp-board-app' );
			KanbanWP_Admin::add_trusted_app_config();
		}
		if ( ! wp_style_is( 'kanbanwp-board-css', 'registered' ) && defined( 'KANBANWP_PATH' ) && defined( 'KANBANWP_URL' ) ) {
			if ( file_exists( KANBANWP_PATH . 'assets/css/kanbanwp-board.css' ) ) {
				wp_register_style( 'kanbanwp-board-css', KANBANWP_URL . 'assets/css/kanbanwp-board.css', array(), KANBANWP_VERSION );
			}
		}
		if ( wp_style_is( 'kanbanwp-board-css', 'registered' ) ) {
			wp_enqueue_style( 'kanbanwp-board-css' );
		}

		// The mount carries its own config. The enqueued app script boots
		// every mount when it loads; builders that inject this HTML later
		// (e.g. by AJAX) call window.KanbanWP.boot().
		return '<div id="' . esc_attr( $el_id ) . '" class="kanbanwp-portal kanbanwp-app-mount" data-board-id="' . esc_attr( $board_id ) . '" data-kwp-config="' . esc_attr( wp_json_encode( $config ) ) . '"></div>';
	}

	/**
	 * Render the public read-only snapshot container.
	 *
	 * @param int    $board_id Board ID.
	 * @param string $view     View slug (reserved).
	 * @param string $token    Public token.
	 * @return string HTML.
	 */
	protected static function render_public( $board_id, $view, $token ) {
		// From a shortcode this runs after wp_head(), so WordPress prints the
		// stylesheet in the footer; the board is drawn by JS after load anyway.
		wp_enqueue_style(
			'kanbanwp-public',
			kanbanwp_d_asset_url( 'assets/css/kanbanwp-public.css' ),
			array(),
			defined( 'KANBANWP_VERSION' ) ? KANBANWP_VERSION : false
		);
		wp_enqueue_script(
			'kanbanwp-portal-public',
			kanbanwp_d_asset_url( 'assets/js/kanbanwp-portal-public.js' ),
			array(),
			defined( 'KANBANWP_VERSION' ) ? KANBANWP_VERSION : false,
			true
		);
		wp_localize_script(
			'kanbanwp-portal-public',
			'kanbanwpPortalPublic',
			array(
				'restUrl' => esc_url_raw( rest_url( 'kanbanwp/v1' ) ),
				'boardId' => (int) $board_id,
				'token'   => $token,
				'loading' => __( 'Loading board…', 'kanbanwp' ),
				'error'   => __( 'Could not load this board.', 'kanbanwp' ),
			)
		);
		return '<div id="kanbanwp-public-board" class="kanbanwp-portal-public" data-board-id="' . esc_attr( $board_id ) . '">'
			. '<p>' . esc_html__( 'Loading board…', 'kanbanwp' ) . '</p>'
			. '</div>';
	}

	/**
	 * Register the kanbanwp/board Gutenberg block (block.json-style, in PHP).
	 */
	public static function register_block() {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}
		wp_register_script(
			'kanbanwp-portal-block',
			kanbanwp_d_asset_url( 'assets/js/kanbanwp-portal-block.js' ),
			array( 'wp-blocks', 'wp-block-editor', 'wp-element', 'wp-components', 'wp-i18n', 'wp-api-fetch' ),
			defined( 'KANBANWP_VERSION' ) ? KANBANWP_VERSION : false,
			true
		);
		if ( function_exists( 'wp_set_script_translations' ) ) {
			$lang_dir = defined( 'KANBANWP_PATH' ) ? KANBANWP_PATH . 'languages' : dirname( dirname( __DIR__ ) ) . '/languages';
			wp_set_script_translations( 'kanbanwp-portal-block', 'kanbanwp', $lang_dir );
		}
		// Dynamic block: save() returns null and PHP renders it, so moving to
		// API version 3 changes only the editor wrapper (useBlockProps).
		register_block_type(
			'kanbanwp/board',
			array(
				'api_version'     => 3,
				'editor_script'   => 'kanbanwp-portal-block',
				'attributes'      => array(
					'id'   => array(
						'type'    => 'number',
						'default' => 0,
					),
					'view' => array(
						'type'    => 'string',
						'default' => 'kanban',
					),
				),
				'render_callback' => array( __CLASS__, 'render_block' ),
			)
		);
	}

	/**
	 * Block render callback.
	 *
	 * @param array $attributes Block attributes.
	 * @return string
	 */
	public static function render_block( $attributes ) {
		return self::shortcode(
			array(
				'id'   => isset( $attributes['id'] ) ? $attributes['id'] : 0,
				'view' => isset( $attributes['view'] ) ? $attributes['view'] : 'kanban',
			)
		);
	}

	/**
	 * Localize the board list for the block editor UI: only boards the
	 * current user can view.
	 */
	public static function enqueue_block_editor() {
		$boards  = array();
		$user_id = get_current_user_id();
		if ( $user_id && is_callable( array( 'KanbanWP_Board', 'all' ) ) ) {
			foreach ( (array) KanbanWP_Board::all() as $board ) {
				$board = kanbanwp_d_obj( $board );
				if ( empty( $board->id ) || ! KanbanWP_Capabilities::user_can_board( $user_id, (int) $board->id, 'view' ) ) {
					continue;
				}
				$boards[] = array(
					'id'    => (int) $board->id,
					/* translators: %d: board ID. */
					'title' => isset( $board->name ) && '' !== $board->name ? $board->name : sprintf( __( 'Board %d', 'kanbanwp' ), (int) $board->id ),
				);
			}
		}
		wp_localize_script(
			'kanbanwp-portal-block',
			'kanbanwpPortalBlock',
			array( 'boards' => $boards )
		);
	}

	/*
	--------------------------------------------------------------------- */
	/*
	REST routes                                                             */
	/* --------------------------------------------------------------------- */

	/**
	 * Register REST routes.
	 */
	public static function register_routes() {
		register_rest_route(
			'kanbanwp/v1',
			'/portal/token',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'rest_set_token' ),
					'permission_callback' => array( __CLASS__, 'check_token_manage' ),
					'args'                => array(
						'board_id' => array(
							'required'          => true,
							'type'              => 'integer',
							'sanitize_callback' => 'absint',
						),
						'revoke'   => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'rest_get_token' ),
					'permission_callback' => array( __CLASS__, 'check_token_manage' ),
					'args'                => array(
						'board_id' => array(
							'required'          => true,
							'type'              => 'integer',
							'sanitize_callback' => 'absint',
						),
					),
				),
			)
		);
		register_rest_route(
			'kanbanwp/v1',
			'/portal/board/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_public_board' ),
				'permission_callback' => array( __CLASS__, 'check_public_board' ),
				'args'                => array(
					'token' => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
	}

	/**
	 * Permission for token management: board 'manage'.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function check_token_manage( $request ) {
		$board_id = absint( $request->get_param( 'board_id' ) );
		if ( current_user_can( 'kanbanwp_manage_board', $board_id ) ) {
			return true;
		}
		return KanbanWP_Capabilities::board_error( $board_id );
	}

	/**
	 * Permission for the public board payload: valid token + public links on.
	 *
	 * There is no current_user_can() here on purpose: a share link is opened
	 * by visitors who are not logged in. A plugin admin must turn public
	 * links on, a board admin (kanbanwp_manage_board) must create the
	 * board's token, and the payload holds no internal tasks, comments or
	 * member names.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function check_public_board( $request ) {
		$board_id = (int) $request['id'];
		if ( ! function_exists( 'kanbanwp_get_setting' ) || ! kanbanwp_get_setting( 'allow_public_links', false ) ) {
			return new WP_Error( 'kanbanwp_public_disabled', __( 'Public links are disabled.', 'kanbanwp' ), array( 'status' => 403 ) );
		}
		$token = (string) $request->get_param( 'token' );
		if ( '' === $token || ! self::token_valid( $board_id, $token ) ) {
			return new WP_Error( 'kanbanwp_bad_token', __( 'Invalid token.', 'kanbanwp' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * POST /portal/token — generate or revoke a board's public token.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_set_token( $request ) {
		$board_id = absint( $request->get_param( 'board_id' ) );
		$settings = kanbanwp_d_board_settings( $board_id );
		if ( $request->get_param( 'revoke' ) ) {
			unset( $settings['public_token'] );
			kanbanwp_d_update_board_settings( $board_id, $settings );
			return rest_ensure_response(
				array(
					'board_id' => $board_id,
					'revoked'  => true,
				)
			);
		}
		$token                    = wp_generate_password( 32, false );
		$settings['public_token'] = $token;
		if ( ! kanbanwp_d_update_board_settings( $board_id, $settings ) ) {
			return new WP_Error( 'kanbanwp_token_save', __( 'Could not save the token.', 'kanbanwp' ), array( 'status' => 500 ) );
		}
		return rest_ensure_response(
			array(
				'board_id'   => $board_id,
				'token'      => $token,
				'public_url' => self::public_url( $board_id, $token ),
			)
		);
	}

	/**
	 * GET /portal/token — token status + public URL (manage cap required).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function rest_get_token( $request ) {
		$board_id = absint( $request->get_param( 'board_id' ) );
		$settings = kanbanwp_d_board_settings( $board_id );
		$token    = isset( $settings['public_token'] ) ? (string) $settings['public_token'] : '';
		return rest_ensure_response(
			array(
				'board_id'   => $board_id,
				'has_token'  => '' !== $token,
				'public_url' => '' !== $token ? self::public_url( $board_id, $token ) : '',
			)
		);
	}

	/**
	 * GET /portal/board/{id}?token= — public read-only board payload.
	 * Non-internal tasks only; no member data.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_public_board( $request ) {
		$board_id = (int) $request['id'];
		$board    = KanbanWP_Board::get( $board_id );
		if ( ! $board ) {
			return new WP_Error( 'kanbanwp_board_not_found', __( 'Board not found.', 'kanbanwp' ), array( 'status' => 404 ) );
		}
		$stages = is_callable( array( 'KanbanWP_Stage', 'for_board' ) ) ? (array) KanbanWP_Stage::for_board( $board_id ) : array();
		$tasks  = array();
		if ( is_callable( array( 'KanbanWP_Task', 'for_board' ) ) ) {
			// The model's own 'internal' filter keeps internal tasks out.
			foreach ( (array) KanbanWP_Task::for_board( $board_id, array( 'internal' => 0 ) ) as $task ) {
				$tasks[] = array(
					'id'          => (int) $task->id,
					'stage_id'    => (int) $task->stage_id,
					'title'       => isset( $task->title ) ? $task->title : '',
					'description' => isset( $task->description ) ? $task->description : '',
					'priority'    => isset( $task->priority ) ? $task->priority : 'normal',
					'due_date'    => isset( $task->due_date ) ? $task->due_date : '',
					'labels'      => kanbanwp_d_json_id_list( isset( $task->labels ) ? $task->labels : null ),
				);
			}
		}
		$labels = array();
		if ( class_exists( 'KanbanWP_Label' ) && is_callable( array( 'KanbanWP_Label', 'for_board' ) ) ) {
			foreach ( (array) KanbanWP_Label::for_board( $board_id ) as $label ) {
				$labels[] = array(
					'id'    => (int) $label->id,
					'name'  => isset( $label->name ) ? $label->name : '',
					'color' => isset( $label->color ) ? $label->color : '',
				);
			}
		}
		// No member list: the share view doesn't show people, and anyone with
		// the link would get user IDs and display names.
		return rest_ensure_response(
			array(
				'board'  => array(
					'id'          => (int) $board->id,
					'name'        => isset( $board->name ) ? $board->name : '',
					'description' => isset( $board->description ) ? $board->description : '',
				),
				'stages' => array_map(
					function ( $s ) {
						$s = kanbanwp_d_obj( $s );
						return array(
							'id'       => (int) $s->id,
							'name'     => isset( $s->name ) ? $s->name : '',
							'position' => isset( $s->position ) ? (int) $s->position : 0,
						);
					},
					$stages
				),
				'tasks'  => $tasks,
				'labels' => $labels,
			)
		);
	}

	/**
	 * Check a public token against the board settings (timing-safe).
	 *
	 * @param int    $board_id Board ID.
	 * @param string $token    Supplied token.
	 * @return bool
	 */
	protected static function token_valid( $board_id, $token ) {
		$settings = kanbanwp_d_board_settings( $board_id );
		$stored   = isset( $settings['public_token'] ) ? (string) $settings['public_token'] : '';
		if ( '' === $stored || '' === $token ) {
			return false;
		}
		return hash_equals( $stored, $token );
	}

	/**
	 * Public URL for a board + token.
	 *
	 * Point this at the page holding the [kanbanwp_board] shortcode via the
	 * 'kanbanwp_public_board_url' filter; the shortcode reads ?kwp_token=.
	 *
	 * @param int    $board_id Board ID.
	 * @param string $token    Token.
	 * @return string
	 */
	protected static function public_url( $board_id, $token ) {
		$url = add_query_arg(
			array(
				'kanbanwp_board' => (int) $board_id,
				'kwp_token'      => $token,
			),
			home_url( '/' )
		);
		return apply_filters( 'kanbanwp_public_board_url', $url, (int) $board_id, $token );
	}
}

KanbanWP_Portal::init();
