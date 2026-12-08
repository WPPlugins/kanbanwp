<?php
/**
 * KanbanWP outbound webhooks.
 *
 * - REST CRUD under kanbanwp/v1 (board 'manage' capability required).
 * - Outbound delivery: listens to workstream B's actions and POSTs a signed
 *   JSON payload to every active webhook subscribed to the event.
 * - Admin screen: KanbanWP → Webhooks (list + add/edit form, nonce protected).
 *
 * Delivery signature: X-KanbanWP-Signature: sha256=<hmac-sha256 of the raw
 * body with the webhook secret>. Deliveries are queued and sent when the
 * request ends (after the response on PHP-FPM), with a short timeout each and
 * a time limit for the whole queue; only failures are written to the
 * activity log.
 *
 * Model notes (workstream A): webhook rows are OBJECTS with a decoded
 * `events` array; event keys are sanitized with sanitize_key(), so this
 * module uses underscore keys (task_created, …) rather than dotted ones.
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class KanbanWP_Webhooks {

	const NAMESPACE = 'kanbanwp/v1';

	/**
	 * Wire everything up.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_listeners' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ) );
	}

	/*
	--------------------------------------------------------------------- */
	/*
	Events                                                                  */
	/* --------------------------------------------------------------------- */

	/**
	 * Available webhook events (filterable via `kanbanwp_webhook_events`).
	 *
	 * Underscore keys: the webhook model runs keys through sanitize_key(),
	 * which strips dots.
	 *
	 * @return array event key => label.
	 */
	public static function events() {
		return apply_filters(
			'kanbanwp_webhook_events',
			array(
				'task_created'  => __( 'Task created', 'kanbanwp' ),
				'task_updated'  => __( 'Task updated', 'kanbanwp' ),
				'task_moved'    => __( 'Task moved', 'kanbanwp' ),
				'task_deleted'  => __( 'Task deleted', 'kanbanwp' ),
				'comment_added' => __( 'Comment added', 'kanbanwp' ),
				'board_created' => __( 'Board created', 'kanbanwp' ),
			)
		);
	}

	/**
	 * Subscribe to workstream B's actions.
	 */
	public static function register_listeners() {
		add_action( 'kanbanwp_task_created', array( __CLASS__, 'on_task_created' ), 10, 2 );
		add_action( 'kanbanwp_task_updated', array( __CLASS__, 'on_task_updated' ), 10, 3 );
		add_action( 'kanbanwp_task_deleted', array( __CLASS__, 'on_task_deleted' ), 10, 2 );
		add_action( 'kanbanwp_task_moved', array( __CLASS__, 'on_task_moved' ), 10, 4 );
		add_action( 'kanbanwp_comment_added', array( __CLASS__, 'on_comment_added' ), 10, 2 );
		add_action( 'kanbanwp_board_created', array( __CLASS__, 'on_board_created' ), 10, 1 );
	}

	/**
	 * Read a value from an object or array row.
	 */
	protected static function val( $row, $key, $default = null ) {
		if ( is_object( $row ) && isset( $row->$key ) ) {
			return $row->$key;
		}
		if ( is_array( $row ) && isset( $row[ $key ] ) ) {
			return $row[ $key ];
		}
		return $default;
	}

	public static function on_task_created( $task_id, $task ) {
		self::dispatch( 'task_created', (int) self::val( $task, 'board_id', 0 ), absint( $task_id ), array( 'task' => $task ) );
	}

	public static function on_task_updated( $task_id, $task, $changes ) {
		self::dispatch(
			'task_updated',
			(int) self::val( $task, 'board_id', 0 ),
			absint( $task_id ),
			array(
				'task'    => $task,
				'changes' => $changes,
			)
		);
	}

	public static function on_task_moved( $task_id, $task, $old_stage_id, $new_stage_id ) {
		self::dispatch(
			'task_moved',
			(int) self::val( $task, 'board_id', 0 ),
			absint( $task_id ),
			array(
				'task'         => $task,
				'old_stage_id' => absint( $old_stage_id ),
				'new_stage_id' => absint( $new_stage_id ),
			)
		);
	}

	public static function on_task_deleted( $task_id, $board_id ) {
		self::dispatch( 'task_deleted', absint( $board_id ), absint( $task_id ), array( 'task_id' => absint( $task_id ) ) );
	}

	public static function on_comment_added( $comment_id, $comment ) {
		$task_id  = (int) self::val( $comment, 'task_id', 0 );
		$board_id = 0;
		if ( $task_id && class_exists( 'KanbanWP_Task' ) ) {
			$task = KanbanWP_Task::get( $task_id );
			if ( $task ) {
				$board_id = (int) $task->board_id;
			}
		}
		self::dispatch( 'comment_added', $board_id, $task_id, array( 'comment' => $comment ) );
	}

	public static function on_board_created( $board_id ) {
		$board = class_exists( 'KanbanWP_Board' ) ? KanbanWP_Board::get( absint( $board_id ) ) : null;
		self::dispatch( 'board_created', absint( $board_id ), 0, array( 'board' => $board ) );
	}

	/*
	--------------------------------------------------------------------- */
	/*
	Dispatch                                                                */
	/* --------------------------------------------------------------------- */

	/**
	 * Find active webhooks for an event on a board, including '*' subscribers.
	 *
	 * @return array of webhook objects.
	 */
	protected static function webhooks_for_event( $board_id, $event ) {
		if ( ! class_exists( 'KanbanWP_Webhook' ) ) {
			return array();
		}
		if ( method_exists( 'KanbanWP_Webhook', 'active_for_event' ) ) {
			// The model LIKE-matches the JSON events column, so '*' wildcard
			// subscriptions need their own lookup; merge and dedupe.
			$hooks = array_merge(
				(array) KanbanWP_Webhook::active_for_event( $event, $board_id ),
				(array) KanbanWP_Webhook::active_for_event( '*', $board_id )
			);
			$seen  = array();
			$out   = array();
			foreach ( $hooks as $hook ) {
				$id = is_object( $hook ) ? (int) $hook->id : 0;
				if ( $id && ! isset( $seen[ $id ] ) ) {
					$seen[ $id ] = true;
					$out[]       = $hook;
				}
			}
			return $out;
		}
		// Fallback: filter for_board() results in PHP.
		$out = array();
		foreach ( (array) KanbanWP_Webhook::for_board( $board_id ) as $hook ) {
			if ( empty( $hook->active ) ) {
				continue;
			}
			$events = self::normalise_events( isset( $hook->events ) ? $hook->events : array() );
			if ( in_array( $event, $events, true ) || in_array( '*', $events, true ) ) {
				$out[] = $hook;
			}
		}
		return $out;
	}

	/**
	 * Normalise a webhook's events value (array or comma-separated string) to an array.
	 */
	protected static function normalise_events( $events ) {
		if ( is_string( $events ) ) {
			$events = explode( ',', $events );
		}
		$out = array();
		foreach ( (array) $events as $e ) {
			$e = trim( (string) $e );
			if ( '' !== $e ) {
				$out[] = $e;
			}
		}
		return $out;
	}

	/**
	 * Dispatch an event to all subscribed webhooks (non-blocking).
	 *
	 * @param string $event    Event key, e.g. 'task_created'.
	 * @param int    $board_id Board ID.
	 * @param int    $task_id  Task ID (0 when n/a).
	 * @param array  $data     Event data.
	 */
	public static function dispatch( $event, $board_id, $task_id, $data = array() ) {
		$board_id = absint( $board_id );
		$task_id  = absint( $task_id );
		if ( ! $board_id ) {
			return;
		}
		foreach ( self::webhooks_for_event( $board_id, $event ) as $hook ) {
			// The person who added the webhook must still manage the board,
			// or it stops sending.
			if ( ! KanbanWP_Webhook::owner_still_allowed( $hook ) ) {
				KanbanWP_Webhook::update( (int) $hook->id, array( 'active' => 0 ) );
				continue;
			}
			self::$queue[] = array( $hook, $event, $board_id, $task_id, $data );
		}
		if ( self::$queue && ! has_action( 'shutdown', array( __CLASS__, 'flush_queue' ) ) ) {
			add_action( 'shutdown', array( __CLASS__, 'flush_queue' ), 1 );
		}
	}

	/**
	 * Deliveries waiting for the end of the request.
	 *
	 * @var array
	 */
	protected static $queue = array();

	/**
	 * Send the queued deliveries.
	 *
	 * Runs on shutdown, so the user's request doesn't wait for webhook
	 * servers (on PHP-FPM the response is sent first). Each delivery gets a
	 * short timeout and the whole queue a time limit, so one request can't
	 * hold a PHP worker for long however many events and webhooks there are.
	 * Deliveries left when the time runs out are logged as failed.
	 */
	public static function flush_queue() {
		$queue       = self::$queue;
		self::$queue = array();
		if ( ! $queue ) {
			return;
		}
		if ( function_exists( 'fastcgi_finish_request' ) && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			fastcgi_finish_request();
		}

		/**
		 * Filters the total seconds one request may spend sending webhooks.
		 *
		 * @param int $seconds Default 5.
		 */
		$deadline = microtime( true ) + max( 1, (int) apply_filters( 'kanbanwp_webhook_time_limit', 5 ) );
		foreach ( $queue as $item ) {
			$left = $deadline - microtime( true );
			if ( $left < 0.5 ) {
				self::log_failure( $item[0], $item[1], $item[2], $item[3], __( 'Skipped: the time limit for sending webhooks in this request ran out.', 'kanbanwp' ) );
				continue;
			}
			self::deliver( $item[0], $item[1], $item[2], $item[3], $item[4], min( 3, $left ) );
		}
	}

	/**
	 * Log a failed delivery to the board's activity.
	 *
	 * @param object $hook     Webhook row.
	 * @param string $event    Event key.
	 * @param int    $board_id Board ID.
	 * @param int    $task_id  Task ID.
	 * @param string $error    Error message.
	 */
	protected static function log_failure( $hook, $event, $board_id, $task_id, $error ) {
		if ( ! class_exists( 'KanbanWP_Activity' ) ) {
			return;
		}
		KanbanWP_Activity::log(
			array(
				'board_id' => $board_id,
				'task_id'  => $task_id,
				'user_id'  => 0,
				'agent'    => 'system',
				// A site-wide webhook (board 0) belongs to the plugin admins,
				// so its failures get their own action: the feed shows it
				// only to them, not to the admins of the board the event
				// came from.
				'action'   => 0 === (int) $hook->board_id ? 'webhook.sitewide_failed' : 'webhook.delivery_failed',
				'details'  => array(
					'webhook_id' => (int) $hook->id,
					'event'      => $event,
					'error'      => $error,
				),
			)
		);
	}

	/**
	 * POST one delivery.
	 *
	 * @param object $hook Webhook row object.
	 */
	protected static function deliver( $hook, $event, $board_id, $task_id, $data, $timeout = 3 ) {
		$url = trim( (string) $hook->url );
		if ( '' === $url || ! wp_http_validate_url( $url ) ) {
			return;
		}

		$payload = array(
			'event'    => $event,
			'site'     => home_url(),
			'board_id' => $board_id,
			'task_id'  => $task_id,
			'data'     => $data,
			'sent_at'  => gmdate( 'c' ),
		);
		$payload = apply_filters( 'kanbanwp_webhook_payload', $payload, $event, $hook );
		$body    = wp_json_encode( $payload );

		$secret    = (string) $hook->secret;
		$signature = 'sha256=' . hash_hmac( 'sha256', $body, $secret );

		// wp_safe_remote_post() rejects private, loopback and link-local
		// addresses after DNS resolution, so a hostname that resolves to an
		// internal address is blocked at send time too.
		$response = wp_safe_remote_post(
			$url,
			array(
				'reject_unsafe_urls' => true,
				'timeout'            => $timeout,
				'blocking'           => false,
				'headers'            => array(
					'Content-Type'         => 'application/json',
					'X-KanbanWP-Event'     => $event,
					'X-KanbanWP-Signature' => $signature,
					'X-KanbanWP-Delivery'  => uniqid( 'kwp_', true ),
				),
				'body'               => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			self::log_failure( $hook, $event, $board_id, $task_id, $response->get_error_message() );
		}
	}

	/*
	--------------------------------------------------------------------- */
	/*
	REST CRUD                                                               */
	/* --------------------------------------------------------------------- */

	public static function register_routes() {
		register_rest_route(
			self::NAMESPACE,
			'/boards/(?P<board_id>\d+)/webhooks',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'rest_list' ),
					'permission_callback' => array( __CLASS__, 'rest_board_manage' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'rest_create' ),
					'permission_callback' => array( __CLASS__, 'rest_board_manage' ),
					'args'                => array(
						'url'    => array(
							'required' => true,
							'type'     => 'string',
							'format'   => 'uri',
						),
						'events' => array(
							'required' => false,
							'type'     => 'array',
							'default'  => array( '*' ),
						),
						'active' => array(
							'required' => false,
							'type'     => 'boolean',
							'default'  => true,
						),
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/webhooks/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( __CLASS__, 'rest_update' ),
					'permission_callback' => array( __CLASS__, 'rest_webhook_manage' ),
					'args'                => array(
						'url'    => array(
							'required' => false,
							'type'     => 'string',
							'format'   => 'uri',
						),
						'events' => array(
							'required' => false,
							'type'     => 'array',
						),
						'active' => array(
							'required' => false,
							'type'     => 'boolean',
						),
					),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( __CLASS__, 'rest_delete' ),
					'permission_callback' => array( __CLASS__, 'rest_webhook_manage' ),
				),
			)
		);
	}

	/**
	 * Permission: board 'manage' on the board in the URL. Board 0 holds the
	 * site-wide webhooks, which only plugin admins (kanbanwp_manage) manage.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function rest_board_manage( $request ) {
		$board_id = absint( $request->get_param( 'board_id' ) );
		if ( ! current_user_can( 'kanbanwp_access' ) ) {
			return KanbanWP_Capabilities::access_error();
		}
		if ( 0 === $board_id ) {
			return current_user_can( 'kanbanwp_manage' )
				? true
				: new WP_Error( 'kanbanwp_rest_forbidden', __( 'Only site admins can manage site-wide webhooks.', 'kanbanwp' ), array( 'status' => 403 ) );
		}
		if ( current_user_can( 'kanbanwp_manage_board', $board_id ) ) {
			return true;
		}
		return KanbanWP_Capabilities::board_error( $board_id );
	}

	/**
	 * Permission: board 'manage' on the board the webhook belongs to, or
	 * kanbanwp_manage for a site-wide webhook (board 0).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function rest_webhook_manage( $request ) {
		if ( ! current_user_can( 'kanbanwp_access' ) ) {
			return KanbanWP_Capabilities::access_error();
		}
		$hook = self::get_webhook( absint( $request->get_param( 'id' ) ) );
		if ( is_wp_error( $hook ) ) {
			return $hook;
		}
		$board_id = (int) $hook->board_id;
		if ( 0 === $board_id ) {
			return current_user_can( 'kanbanwp_manage' )
				? true
				: new WP_Error( 'kanbanwp_rest_forbidden', __( 'Only site admins can manage site-wide webhooks.', 'kanbanwp' ), array( 'status' => 403 ) );
		}
		if ( current_user_can( 'kanbanwp_manage_board', $board_id ) ) {
			return true;
		}
		return KanbanWP_Capabilities::board_error( $board_id );
	}

	/**
	 * Load a webhook object or return a 404 error.
	 *
	 * @return object|WP_Error
	 */
	protected static function get_webhook( $id ) {
		$hook = class_exists( 'KanbanWP_Webhook' ) ? KanbanWP_Webhook::get( absint( $id ) ) : null;
		if ( ! $hook ) {
			return new WP_Error( 'kanbanwp_webhook_not_found', __( 'Webhook not found.', 'kanbanwp' ), array( 'status' => 404 ) );
		}
		return $hook;
	}

	/**
	 * Sanitize incoming webhook fields (model columns: url, events, secret, active).
	 */
	protected static function sanitize_fields( $params, $is_create = false ) {
		$fields = array();
		if ( array_key_exists( 'url', $params ) || $is_create ) {
			$url = esc_url_raw( trim( (string) ( isset( $params['url'] ) ? $params['url'] : '' ) ) );
			if ( '' === $url || ! wp_http_validate_url( $url ) ) {
				return new WP_Error( 'kanbanwp_webhook_bad_url', __( 'A valid URL is required.', 'kanbanwp' ), array( 'status' => 400 ) );
			}
			$fields['url'] = $url;
		}
		if ( array_key_exists( 'events', $params ) ) {
			$events  = self::normalise_events( $params['events'] );
			$allowed = array_merge( array( '*' ), array_keys( self::events() ) );
			$events  = array_values( array_intersect( $events, $allowed ) );
			if ( empty( $events ) ) {
				$events = array( '*' );
			}
			$fields['events'] = $events;
		}
		if ( array_key_exists( 'active', $params ) ) {
			$fields['active'] = ! empty( $params['active'] ) ? 1 : 0;
		}
		return $fields;
	}

	public static function rest_list( $request ) {
		$board_id = absint( $request->get_param( 'board_id' ) );
		$hooks    = class_exists( 'KanbanWP_Webhook' ) ? KanbanWP_Webhook::for_board( $board_id ) : array();
		$out      = array();
		foreach ( (array) $hooks as $hook ) {
			$out[] = self::without_secret( $hook );
		}
		return rest_ensure_response( array( 'webhooks' => $out ) );
	}

	/**
	 * Copy of a webhook row without its signing secret. The secret is only
	 * returned once, in the create response.
	 *
	 * @param object|array $hook Webhook row.
	 * @return object|array
	 */
	protected static function without_secret( $hook ) {
		if ( is_object( $hook ) ) {
			$hook = clone $hook;
			unset( $hook->secret );
		} elseif ( is_array( $hook ) ) {
			unset( $hook['secret'] );
		}
		return $hook;
	}

	public static function rest_create( $request ) {
		$board_id = absint( $request->get_param( 'board_id' ) );
		$fields   = self::sanitize_fields( $request->get_params(), true );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}
		$fields['board_id'] = $board_id;
		if ( ! isset( $fields['events'] ) ) {
			$fields['events'] = array( '*' );
		}
		if ( ! isset( $fields['active'] ) ) {
			$fields['active'] = 1;
		}
		// Generate a signing secret; it is returned once in this response and
		// never exposed again (admin UI shows only a prefix).
		$fields['secret'] = function_exists( 'wp_generate_password' ) ? wp_generate_password( 48, false ) : bin2hex( random_bytes( 24 ) );

		$new_id = KanbanWP_Webhook::create( $fields );
		if ( is_wp_error( $new_id ) ) {
			return $new_id;
		}
		$new_id = absint( $new_id );
		if ( ! $new_id ) {
			return new WP_Error( 'kanbanwp_webhook_create_failed', __( 'The webhook could not be created.', 'kanbanwp' ), array( 'status' => 500 ) );
		}
		return rest_ensure_response( KanbanWP_Webhook::get( $new_id ) );
	}

	public static function rest_update( $request ) {
		$hook = self::get_webhook( absint( $request->get_param( 'id' ) ) );
		if ( is_wp_error( $hook ) ) {
			return $hook;
		}
		$fields = self::sanitize_fields( $request->get_params(), false );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}
		if ( empty( $fields ) ) {
			return new WP_Error( 'kanbanwp_webhook_empty', __( 'Nothing to update.', 'kanbanwp' ), array( 'status' => 400 ) );
		}
		$updated = KanbanWP_Webhook::update( (int) $hook->id, $fields );
		if ( is_wp_error( $updated ) ) {
			return $updated;
		}
		return rest_ensure_response( self::without_secret( KanbanWP_Webhook::get( (int) $hook->id ) ) );
	}

	public static function rest_delete( $request ) {
		$hook = self::get_webhook( absint( $request->get_param( 'id' ) ) );
		if ( is_wp_error( $hook ) ) {
			return $hook;
		}
		// The model returns false when the database delete fails.
		if ( ! KanbanWP_Webhook::delete( (int) $hook->id ) ) {
			return new WP_Error( 'kanbanwp_webhook_delete_failed', __( 'The webhook could not be deleted.', 'kanbanwp' ), array( 'status' => 500 ) );
		}
		return rest_ensure_response(
			array(
				'deleted' => true,
				'id'      => (int) $hook->id,
			)
		);
	}

	/*
	--------------------------------------------------------------------- */
	/*
	Admin screen                                                            */
	/* --------------------------------------------------------------------- */

	public static function admin_menu() {
		add_submenu_page(
			'kanbanwp',
			__( 'Webhooks', 'kanbanwp' ),
			__( 'Webhooks', 'kanbanwp' ),
			'kanbanwp_manage',
			'kanbanwp-webhooks',
			array( __CLASS__, 'render_admin_page' )
		);
	}

	/**
	 * Whether the current user may manage webhooks in wp-admin.
	 */
	protected static function admin_can() {
		if ( current_user_can( 'kanbanwp_manage' ) ) {
			return true;
		}
		return class_exists( 'KanbanWP_Capabilities' ) && KanbanWP_Capabilities::is_plugin_admin( get_current_user_id() );
	}

	/**
	 * Whether the current user may manage webhooks for a board.
	 */
	protected static function board_manage_allowed( $board_id ) {
		if ( 0 === (int) $board_id ) {
			// Site-wide webhooks are for plugin admins only.
			return current_user_can( 'kanbanwp_manage' );
		}
		if ( class_exists( 'KanbanWP_Capabilities' ) ) {
			return current_user_can( 'kanbanwp_manage_board', (int) $board_id );
		}
		return current_user_can( 'kanbanwp_manage' );
	}

	public static function render_admin_page() {
		if ( ! self::admin_can() ) {
			wp_die( esc_html__( 'You do not have permission to manage webhooks.', 'kanbanwp' ) );
		}

		$notice = '';
		if ( isset( $_POST['kanbanwp_webhook_action'] ) ) {
			check_admin_referer( 'kanbanwp_webhook_save' );
			$notice = self::handle_admin_post();
		}
		if ( isset( $_GET['deleted'] ) ) {
			check_admin_referer( 'kanbanwp_webhook_delete' );
			$hook = self::get_webhook( absint( $_GET['deleted'] ) );
			if ( ! is_wp_error( $hook ) && self::board_manage_allowed( (int) $hook->board_id ) ) {
				KanbanWP_Webhook::delete( (int) $hook->id );
				$notice = __( 'Webhook deleted.', 'kanbanwp' );
			}
		}

		$edit_id = isset( $_GET['edit'] ) ? absint( $_GET['edit'] ) : 0;
		$editing = null;
		if ( $edit_id ) {
			$maybe = self::get_webhook( $edit_id );
			if ( ! is_wp_error( $maybe ) ) {
				$editing = $maybe;
			}
		}

		$boards = class_exists( 'KanbanWP_Board' ) ? (array) KanbanWP_Board::all() : array();
		if ( current_user_can( 'kanbanwp_manage' ) ) {
			// Pseudo-board for site-wide webhooks (board_id 0), listed last so
			// a new webhook still defaults to a single board.
			$boards[] = (object) array(
				'id'   => 0,
				'name' => __( 'All boards (site-wide)', 'kanbanwp' ),
			);
		}
		$events = self::events();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Webhooks', 'kanbanwp' ); ?></h1>
			<?php if ( $notice ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html( $notice ); ?></p></div>
			<?php endif; ?>
			<?php if ( '' !== self::$new_secret ) : ?>
				<div class="notice notice-warning"><p>
					<?php esc_html_e( 'Signing secret. Copy it now: it is not shown again.', 'kanbanwp' ); ?><br />
					<code id="kwp-wh-secret" style="user-select:all;"><?php echo esc_html( self::$new_secret ); ?></code>
				</p></div>
			<?php endif; ?>
			<p><?php esc_html_e( 'Webhooks POST a signed JSON payload to your URL whenever a subscribed event happens. Verify the X-KanbanWP-Signature header (HMAC-SHA256 of the raw body with your webhook secret).', 'kanbanwp' ); ?></p>

			<h2><?php echo $editing ? esc_html__( 'Edit Webhook', 'kanbanwp' ) : esc_html__( 'Add Webhook', 'kanbanwp' ); ?></h2>
			<form method="post" action="">
				<?php wp_nonce_field( 'kanbanwp_webhook_save' ); ?>
				<input type="hidden" name="kanbanwp_webhook_action" value="save" />
				<?php if ( $editing ) : ?>
					<input type="hidden" name="webhook_id" value="<?php echo esc_attr( (int) $editing->id ); ?>" />
				<?php endif; ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="kwp-wh-board"><?php esc_html_e( 'Board', 'kanbanwp' ); ?></label></th>
						<td>
							<select name="board_id" id="kwp-wh-board" required>
								<?php foreach ( $boards as $board ) : ?>
									<?php
									$bid      = (int) $board->id;
									$selected = ( $editing && (int) $editing->board_id === $bid ) || ( isset( $_GET['board_id'] ) && absint( $_GET['board_id'] ) === $bid );
									?>
									<option value="<?php echo esc_attr( $bid ); ?>" <?php selected( $selected ); ?>><?php echo esc_html( $board->name ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="kwp-wh-url"><?php esc_html_e( 'Payload URL', 'kanbanwp' ); ?></label></th>
						<td><input type="url" name="url" id="kwp-wh-url" class="regular-text" required value="<?php echo $editing ? esc_attr( $editing->url ) : ''; ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Events', 'kanbanwp' ); ?></th>
						<td>
							<?php
							$current = $editing ? self::normalise_events( $editing->events ) : array( '*' );
							foreach ( $events as $key => $label ) :
								?>
								<label style="display:block;margin-bottom:4px;">
									<input type="checkbox" name="events[]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, $current, true ) || in_array( '*', $current, true ) ); ?> />
									<?php echo esc_html( $label ); ?> <code><?php echo esc_html( $key ); ?></code>
								</label>
							<?php endforeach; ?>
							<p class="description"><?php esc_html_e( 'Leave all unchecked to subscribe to every event (*).', 'kanbanwp' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Active', 'kanbanwp' ); ?></th>
						<td><label><input type="checkbox" name="active" value="1" <?php checked( ! $editing || ! empty( $editing->active ) ); ?> /> <?php esc_html_e( 'Deliver events to this webhook', 'kanbanwp' ); ?></label></td>
					</tr>
					<?php if ( $editing && ! empty( $editing->secret ) ) : ?>
						<tr>
							<th scope="row"><?php esc_html_e( 'Secret', 'kanbanwp' ); ?></th>
							<td><code><?php echo esc_html( mb_substr( (string) $editing->secret, 0, 8 ) ); ?>…</code>
								<label style="margin-left:12px;"><input type="checkbox" name="rotate_secret" value="1" /> <?php esc_html_e( 'Rotate secret', 'kanbanwp' ); ?></label></td>
						</tr>
					<?php endif; ?>
				</table>
				<?php submit_button( $editing ? __( 'Save Webhook', 'kanbanwp' ) : __( 'Add Webhook', 'kanbanwp' ) ); ?>
			</form>

			<h2><?php esc_html_e( 'Existing Webhooks', 'kanbanwp' ); ?></h2>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Board', 'kanbanwp' ); ?></th>
						<th><?php esc_html_e( 'URL', 'kanbanwp' ); ?></th>
						<th><?php esc_html_e( 'Events', 'kanbanwp' ); ?></th>
						<th><?php esc_html_e( 'Active', 'kanbanwp' ); ?></th>
						<th><?php esc_html_e( 'Actions', 'kanbanwp' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php
					$board_names = array();
					foreach ( $boards as $board ) {
						$board_names[ (int) $board->id ] = $board->name;
					}
					$found = false;
					foreach ( $boards as $board ) {
						$bid = (int) $board->id;
						if ( ! self::board_manage_allowed( $bid ) ) {
							continue;
						}
						foreach ( (array) KanbanWP_Webhook::for_board( $bid ) as $hook ) {
							$found       = true;
							$hook_events = self::normalise_events( $hook->events );
							$delete_url  = wp_nonce_url(
								add_query_arg( array( 'deleted' => (int) $hook->id ) ),
								'kanbanwp_webhook_delete'
							);
							$edit_url    = add_query_arg( array( 'edit' => (int) $hook->id ) );
							?>
							<tr>
								<td><?php echo esc_html( isset( $board_names[ $bid ] ) ? $board_names[ $bid ] : $bid ); ?></td>
								<td><code><?php echo esc_html( $hook->url ); ?></code></td>
								<td><?php echo esc_html( implode( ', ', $hook_events ) ); ?></td>
								<td><?php echo ! empty( $hook->active ) ? esc_html__( 'Yes', 'kanbanwp' ) : esc_html__( 'No', 'kanbanwp' ); ?></td>
								<td>
									<a href="<?php echo esc_url( $edit_url ); ?>"><?php esc_html_e( 'Edit', 'kanbanwp' ); ?></a> |
									<a href="<?php echo esc_url( $delete_url ); ?>" data-kanbanwp-confirm="<?php esc_attr_e( 'Delete this webhook?', 'kanbanwp' ); ?>"><?php esc_html_e( 'Delete', 'kanbanwp' ); ?></a>
								</td>
							</tr>
							<?php
						}
					}
					if ( ! $found ) :
						?>
						<tr><td colspan="5"><?php esc_html_e( 'No webhooks yet.', 'kanbanwp' ); ?></td></tr>
					<?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Handle the admin add/edit form POST. Assumes nonce already verified.
	 *
	 * @return string Notice message.
	 */
	/**
	 * Secret of a webhook just added or rotated in the admin screen, shown
	 * once on that page load.
	 *
	 * @var string
	 */
	protected static $new_secret = '';

	protected static function handle_admin_post() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Only called from render_admin_page() after check_admin_referer( 'kanbanwp_webhook_save' ).
		$board_id = isset( $_POST['board_id'] ) ? absint( $_POST['board_id'] ) : 0;
		if ( ! self::board_manage_allowed( $board_id ) ) {
			return __( 'You do not have permission to manage webhooks for this board.', 'kanbanwp' );
		}

		$webhook_id = isset( $_POST['webhook_id'] ) ? absint( $_POST['webhook_id'] ) : 0;
		$fields     = array(
			'board_id' => $board_id,
			'active'   => ! empty( $_POST['active'] ) ? 1 : 0,
		);

		if ( isset( $_POST['url'] ) ) {
			// Not sanitize_text_field(): it strips %XX sequences, which breaks signed URLs.
			$url = esc_url_raw( trim( (string) wp_unslash( $_POST['url'] ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by esc_url_raw().
			if ( '' === $url || ! wp_http_validate_url( $url ) ) {
				return __( 'A valid payload URL is required.', 'kanbanwp' );
			}
			$fields['url'] = $url;
		}

		$events           = isset( $_POST['events'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['events'] ) ) : array();
		$events           = self::normalise_events( $events );
		$allowed          = array_keys( self::events() );
		$events           = array_values( array_intersect( $events, $allowed ) );
		$fields['events'] = $events ? $events : array( '*' );

		if ( $webhook_id ) {
			$hook = self::get_webhook( $webhook_id );
			if ( is_wp_error( $hook ) ) {
				return __( 'Webhook not found.', 'kanbanwp' );
			}
			if ( (int) $hook->board_id !== $board_id && ! self::board_manage_allowed( (int) $hook->board_id ) ) {
				return __( 'You do not have permission to manage this webhook.', 'kanbanwp' );
			}
			if ( ! empty( $_POST['rotate_secret'] ) ) {
				$fields['secret'] = function_exists( 'wp_generate_password' ) ? wp_generate_password( 48, false ) : bin2hex( random_bytes( 24 ) );
			}
			$updated = KanbanWP_Webhook::update( $webhook_id, $fields );
			if ( is_wp_error( $updated ) ) {
				return $updated->get_error_message();
			}
			if ( isset( $fields['secret'] ) ) {
				self::$new_secret = $fields['secret'];
			}
			return __( 'Webhook updated.', 'kanbanwp' );
		}

		if ( ! isset( $fields['url'] ) ) {
			return __( 'A valid payload URL is required.', 'kanbanwp' );
		}
		$fields['secret'] = function_exists( 'wp_generate_password' ) ? wp_generate_password( 48, false ) : bin2hex( random_bytes( 24 ) );
		$new_id           = KanbanWP_Webhook::create( $fields );
		if ( is_wp_error( $new_id ) ) {
			return $new_id->get_error_message();
		}
		if ( ! $new_id ) {
			return __( 'The webhook could not be created.', 'kanbanwp' );
		}
		self::$new_secret = $fields['secret'];
		return __( 'Webhook added.', 'kanbanwp' );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}
}

if ( function_exists( 'add_action' ) ) {
	KanbanWP_Webhooks::init();
}
