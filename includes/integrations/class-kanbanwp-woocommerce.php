<?php
/**
 * KanbanWP — WooCommerce integration.
 *
 * Creates KanbanWP tasks from store activity. Everything is driven by settings
 * and disabled when the board settings are empty:
 *
 *  - Setting 'wc_order_board' (+ optional 'wc_order_stage'): on
 *    `woocommerce_new_order`, create a task "Order #N — {billing name}" with
 *    the order total, item list, and a link to the order. Falls back to the
 *    board's first stage. Only new orders (never status changes).
 *  - Setting 'wc_product_board' (+ optional 'wc_product_stage'): when a
 *    product is first published, create a task "New product: {title}".
 *
 * Created tasks are linked back to the order/product via the task's 'post_id'
 * column plus '_kanbanwp_task_id' meta (order meta for orders, so HPOS works;
 * post meta for products, as KanbanWP_Post_Link uses), which also dedupes
 * against double-fires.
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class KanbanWP_WooCommerce {

	/**
	 * Register hooks. No-ops entirely when WooCommerce is not active.
	 */
	public static function init() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		add_action( 'woocommerce_new_order', array( __CLASS__, 'on_new_order' ), 10, 2 );
		add_action( 'woocommerce_after_order_object_save', array( __CLASS__, 'refresh_new_order_task' ), 10, 1 );
		add_action( 'transition_post_status', array( __CLASS__, 'on_product_status' ), 10, 3 );
		add_action( 'before_woocommerce_init', array( __CLASS__, 'declare_hpos_compatibility' ) );
	}

	/**
	 * Tasks created for orders in this request, order ID => task ID.
	 *
	 * @var array
	 */
	protected static $new_order_tasks = array();

	/**
	 * Orders are read and written through the WC_Order API, so the plugin
	 * works with High-Performance Order Storage.
	 */
	public static function declare_hpos_compatibility() {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) && defined( 'KANBANWP_FILE' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', KANBANWP_FILE, true );
		}
	}

	/**
	 * Task title and description for an order.
	 *
	 * @param WC_Order $order Order.
	 * @return array Array with 'title' and 'description' keys.
	 */
	protected static function order_task_fields( $order ) {
		$billing_name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		if ( '' === $billing_name ) {
			$billing_name = $order->get_billing_email();
		}
		$title = sprintf(
			/* translators: 1: order number, 2: billing name */
			__( 'Order #%1$s — %2$s', 'kanbanwp' ),
			$order->get_order_number(),
			$billing_name
		);

		$items = array();
		foreach ( $order->get_items() as $item ) {
			$items[] = $item->get_quantity() . ' × ' . $item->get_name();
		}
		$description = sprintf(
			/* translators: 1: formatted total, 2: item list, 3: order admin URL */
			__( "Total: %1\$s\nItems:\n- %2\$s\n\nView order: %3\$s", 'kanbanwp' ),
			// The task shows plain text: "$12.00", not "&#036;12.00".
			html_entity_decode( wp_strip_all_tags( $order->get_formatted_order_total() ), ENT_QUOTES, 'UTF-8' ),
			implode( "\n- ", $items ),
			method_exists( $order, 'get_edit_order_url' ) ? $order->get_edit_order_url() : admin_url( 'post.php?post=' . $order->get_id() . '&action=edit' )
		);

		return array(
			'title'       => $title,
			'description' => $description,
		);
	}

	/**
	 * Handle a brand-new WooCommerce order.
	 *
	 * @param int           $order_id Order ID.
	 * @param WC_Order|null $order    Order, passed by WooCommerce 5.0+.
	 */
	public static function on_new_order( $order_id, $order = null ) {
		$order_id = absint( $order_id );
		if ( ! $order_id || ! function_exists( 'kanbanwp_get_setting' ) ) {
			return;
		}
		$board_id = (int) kanbanwp_get_setting( 'wc_order_board', 0 );
		if ( ! $board_id ) {
			return; // Disabled.
		}
		if ( ! function_exists( 'wc_get_order' ) || ! is_callable( array( 'KanbanWP_Task', 'create' ) ) ) {
			return;
		}
		if ( ! $order instanceof WC_Order ) {
			$order = wc_get_order( $order_id );
		}
		if ( ! $order ) {
			return;
		}
		// Order meta, not post meta, so this works with HPOS too.
		if ( $order->get_meta( '_kanbanwp_task_id' ) ) {
			return; // Already has a task (dedupe).
		}
		$stage_id = (int) kanbanwp_get_setting( 'wc_order_stage', 0 );
		if ( ! $stage_id ) {
			$stage_id = self::first_stage_id( $board_id );
		}
		if ( ! $stage_id ) {
			return;
		}

		$fields = self::order_task_fields( $order );
		$result = KanbanWP_Task::create(
			array(
				'board_id'    => $board_id,
				'stage_id'    => $stage_id,
				'title'       => $fields['title'],
				'description' => $fields['description'],
				'priority'    => 'normal',
				'post_id'     => $order_id,
				// Customer name, items and total: hidden from clients and share links.
				'internal'    => 1,
			)
		);
		if ( is_wp_error( $result ) ) {
			return;
		}
		$task_id = (int) $result;
		$order->update_meta_data( '_kanbanwp_task_id', $task_id );
		$order->save_meta_data();
		// WooCommerce fires woocommerce_new_order before it saves the line
		// items, and some flows add items and totals in a later save. Refresh
		// the task after each save in this request (see below).
		self::$new_order_tasks[ $order_id ] = $task_id;
		self::log_activity( $board_id, $task_id, 'task_woo_order', array( 'order_id' => $order_id ) );
		// Same event as a task made on the board: notifications, Slack/Discord, webhooks.
		do_action( 'kanbanwp_task_created', $task_id, KanbanWP_Task::get( $task_id ) );
	}

	/**
	 * Rewrite the title and description of an order's task from the saved
	 * order, so they include the items and total. Only for tasks created in
	 * this request: later edits to the task are kept.
	 *
	 * @param WC_Order $order Order that was just saved.
	 */
	public static function refresh_new_order_task( $order ) {
		if ( ! $order instanceof WC_Order || empty( self::$new_order_tasks[ $order->get_id() ] ) ) {
			return;
		}
		$task_id = (int) self::$new_order_tasks[ $order->get_id() ];
		$task    = KanbanWP_Task::get( $task_id );
		if ( ! $task ) {
			return;
		}
		$fields = self::order_task_fields( $order );
		if ( $fields['title'] === $task->title && $fields['description'] === $task->description ) {
			return;
		}
		KanbanWP_Task::update( $task_id, $fields );
	}

	/**
	 * Handle a product being published for the first time.
	 *
	 * @param string  $new_status New post status.
	 * @param string  $old_status Old status.
	 * @param WP_Post $post       Post object.
	 */
	public static function on_product_status( $new_status, $old_status, $post ) {
		if ( ! ( $post instanceof WP_Post ) || 'product' !== $post->post_type ) {
			return;
		}
		if ( 'publish' !== $new_status || 'publish' === $old_status ) {
			return; // New publishes only, not updates.
		}
		if ( ! function_exists( 'kanbanwp_get_setting' ) ) {
			return;
		}
		$board_id = (int) kanbanwp_get_setting( 'wc_product_board', 0 );
		if ( ! $board_id ) {
			return; // Disabled.
		}
		$linked = class_exists( 'KanbanWP_Post_Link' ) ? KanbanWP_Post_Link::linked_task_id( $post->ID ) : (int) get_post_meta( $post->ID, '_kanbanwp_task_id', true );
		if ( $linked ) {
			return; // Dedupe.
		}
		if ( ! is_callable( array( 'KanbanWP_Task', 'create' ) ) ) {
			return;
		}
		$stage_id = (int) kanbanwp_get_setting( 'wc_product_stage', 0 );
		if ( ! $stage_id ) {
			$stage_id = self::first_stage_id( $board_id );
		}
		if ( ! $stage_id ) {
			return;
		}

		$price = '';
		if ( function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $post->ID );
			if ( $product ) {
				$price = wp_strip_all_tags( $product->get_price_html() );
			}
		}
		$result = KanbanWP_Task::create(
			array(
				'board_id'    => $board_id,
				'stage_id'    => $stage_id,
				'title'       => sprintf(
					/* translators: %s: product title */
					__( 'New product: %s', 'kanbanwp' ),
					$post->post_title
				),
				'description' => sprintf(
					/* translators: 1: SKU, 2: price, 3: product URL */
					__( "SKU: %1\$s\nPrice: %2\$s\n\nView product: %3\$s", 'kanbanwp' ),
					get_post_meta( $post->ID, '_sku', true ),
					$price,
					get_permalink( $post->ID )
				),
				'priority'    => 'normal',
				'post_id'     => $post->ID,
			)
		);
		if ( is_wp_error( $result ) ) {
			return;
		}
		$task_id = (int) $result;
		update_post_meta( $post->ID, '_kanbanwp_task_id', $task_id );
		self::log_activity( $board_id, $task_id, 'task_woo_product', array( 'product_id' => $post->ID ) );
		do_action( 'kanbanwp_task_created', $task_id, KanbanWP_Task::get( $task_id ) );
	}

	/**
	 * First stage ID of a board (by position).
	 *
	 * @param int $board_id Board ID.
	 * @return int
	 */
	protected static function first_stage_id( $board_id ) {
		if ( ! is_callable( array( 'KanbanWP_Stage', 'for_board' ) ) ) {
			return 0;
		}
		$stages = KanbanWP_Stage::for_board( (int) $board_id );
		if ( ! $stages ) {
			return 0;
		}
		$first = is_object( $stages[0] ) ? $stages[0] : (object) $stages[0];
		return (int) $first->id;
	}

	/**
	 * Log an activity entry (best-effort).
	 *
	 * @param int    $board_id Board ID.
	 * @param int    $task_id  Task ID.
	 * @param string $action   Action key (underscores).
	 * @param array  $details  Extra details.
	 */
	protected static function log_activity( $board_id, $task_id, $action, $details = array() ) {
		if ( is_callable( array( 'KanbanWP_Activity', 'log' ) ) ) {
			KanbanWP_Activity::log(
				array(
					'action'   => sanitize_key( $action ),
					'board_id' => (int) $board_id,
					'task_id'  => (int) $task_id,
					'user_id'  => get_current_user_id(),
					'details'  => $details,
				)
			);
		}
	}
}

// Plugin files load before WooCommerce (alphabetical order), so wait until
// every plugin is loaded before checking for WooCommerce.
add_action( 'plugins_loaded', array( 'KanbanWP_WooCommerce', 'init' ), 20 );
