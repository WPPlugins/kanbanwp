<?php
/**
 * KanbanWP → AI Usage admin screen.
 *
 * Read-only overview: recent ai_usage rows plus per-user monthly totals
 * against the configured token cap. No JavaScript required.
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class KanbanWP_Admin_AI_Usage {

	/**
	 * Hook the submenu.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ) );
	}

	public static function admin_menu() {
		add_submenu_page(
			'kanbanwp',
			__( 'AI Usage', 'kanbanwp' ),
			__( 'AI Usage', 'kanbanwp' ),
			'kanbanwp_manage',
			'kanbanwp-ai-usage',
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Render the page.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'kanbanwp_manage' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'kanbanwp' ) );
		}

		global $wpdb;
		$table = KanbanWP_AI::usage_table();
		$cap   = absint( kanbanwp_get_setting( 'ai_monthly_token_cap', 0 ) );

		$month_start = gmdate( 'Y-m-01 00:00:00' );

		// Per-user monthly totals.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$totals = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT user_id, SUM(tokens_in + tokens_out) AS tokens FROM %i WHERE created_at >= %s GROUP BY user_id ORDER BY tokens DESC',
				$table,
				$month_start
			),
			ARRAY_A
		);

		// Recent rows.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT id, user_id, board_id, feature, provider, model, tokens_in, tokens_out, created_at FROM %i ORDER BY id DESC LIMIT 100', $table ),
			ARRAY_A
		);

		$board_names = array();
		if ( class_exists( 'KanbanWP_Board' ) ) {
			foreach ( (array) KanbanWP_Board::all() as $board ) {
				$board_names[ (int) $board->id ] = $board->name;
			}
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'AI Usage', 'kanbanwp' ); ?></h1>
			<p>
				<?php
				if ( $cap > 0 ) {
					printf(
						/* translators: %s: monthly token cap */
						esc_html__( 'Monthly token cap per user: %s tokens.', 'kanbanwp' ),
						esc_html( number_format_i18n( $cap ) )
					);
				} else {
					esc_html_e( 'No monthly token cap is set (unlimited).', 'kanbanwp' );
				}
				?>
				<?php esc_html_e( 'Configure the provider, API key and cap under KanbanWP → Settings → AI.', 'kanbanwp' ); ?>
			</p>

			<h2><?php esc_html_e( 'This month, per user', 'kanbanwp' ); ?></h2>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'User', 'kanbanwp' ); ?></th>
						<th><?php esc_html_e( 'Tokens used', 'kanbanwp' ); ?></th>
						<th><?php esc_html_e( 'Cap usage', 'kanbanwp' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $totals ) ) : ?>
						<tr><td colspan="3"><?php esc_html_e( 'No AI usage recorded this month.', 'kanbanwp' ); ?></td></tr>
					<?php else : ?>
						<?php
						foreach ( $totals as $row ) :
							$user   = get_userdata( absint( $row['user_id'] ) );
							$tokens = absint( $row['tokens'] );
							$pct    = $cap > 0 ? min( 100, round( ( $tokens / $cap ) * 100 ) ) : 0;
							?>
							<tr>
								<td><?php echo $user ? esc_html( $user->display_name . ' (' . $user->user_login . ')' ) : esc_html( '#' . absint( $row['user_id'] ) ); ?></td>
								<td><?php echo esc_html( number_format_i18n( $tokens ) ); ?></td>
								<td>
									<?php if ( $cap > 0 ) : ?>
										<div style="background:#e5e5e5;border-radius:3px;height:12px;width:220px;max-width:100%;position:relative;">
											<div style="background:<?php echo $pct >= 100 ? '#d63638' : '#2271b1'; ?>;height:12px;border-radius:3px;width:<?php echo esc_attr( $pct ); ?>%;"></div>
										</div>
										<span><?php echo esc_html( $pct ); ?>%</span>
									<?php else : ?>
										&mdash;
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>

			<h2 style="margin-top:2em;"><?php esc_html_e( 'Recent AI calls', 'kanbanwp' ); ?></h2>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Date', 'kanbanwp' ); ?></th>
						<th><?php esc_html_e( 'User', 'kanbanwp' ); ?></th>
						<th><?php esc_html_e( 'Board', 'kanbanwp' ); ?></th>
						<th><?php esc_html_e( 'Feature', 'kanbanwp' ); ?></th>
						<th><?php esc_html_e( 'Provider', 'kanbanwp' ); ?></th>
						<th><?php esc_html_e( 'Model', 'kanbanwp' ); ?></th>
						<th><?php esc_html_e( 'Tokens in', 'kanbanwp' ); ?></th>
						<th><?php esc_html_e( 'Tokens out', 'kanbanwp' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $rows ) ) : ?>
						<tr><td colspan="8"><?php esc_html_e( 'No AI calls logged yet.', 'kanbanwp' ); ?></td></tr>
					<?php else : ?>
						<?php
						foreach ( $rows as $row ) :
							$user     = get_userdata( absint( $row['user_id'] ) );
							$board_id = absint( $row['board_id'] );
							?>
							<tr>
								<td><?php echo esc_html( $row['created_at'] ); ?></td>
								<td><?php echo $user ? esc_html( $user->user_login ) : esc_html( '#' . absint( $row['user_id'] ) ); ?></td>
								<td><?php echo esc_html( isset( $board_names[ $board_id ] ) ? $board_names[ $board_id ] : ( $board_id ? '#' . $board_id : '&mdash;' ) ); ?></td>
								<td><code><?php echo esc_html( $row['feature'] ); ?></code></td>
								<td><?php echo esc_html( $row['provider'] ); ?></td>
								<td><code><?php echo esc_html( $row['model'] ); ?></code></td>
								<td><?php echo esc_html( number_format_i18n( absint( $row['tokens_in'] ) ) ); ?></td>
								<td><?php echo esc_html( number_format_i18n( absint( $row['tokens_out'] ) ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}
}

if ( function_exists( 'add_action' ) ) {
	KanbanWP_Admin_AI_Usage::init();
}
