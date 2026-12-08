<?php
/**
 * KanbanWP — Reports.
 *
 * REST (board 'view' capability, namespace kanbanwp/v1):
 *  - GET /reports/overview?board_id=  — totals, by_stage, by_priority,
 *    overdue, due_this_week, completed_this_week, avg_cycle_time_days.
 *  - GET /reports/workload?board_id=  — per member {user_id, name, assigned,
 *    overdue, due_this_week}.
 *  - GET /reports/flow?board_id=&days=30 — cumulative flow {dates, series}.
 *
 * Admin submenu "Reports" (capability kanbanwp_manage; the board picker only
 * lists boards the current user can view): overview cards, workload table,
 * cumulative-flow <canvas> chart (assets/js/kanbanwp-reports.js, vanilla JS),
 * and a CSV export button (admin-post kanbanwp_export_report_csv, nonce).
 *
 * Cycle time = completed_at - created_at, averaged per board (days). A task
 * gets completed_at when it enters the board's last stage (KanbanWP_Task).
 *
 * Conventions (verified against workstream A): models return OBJECTS
 * ($task->id, $board->name, $stage->name); task assignees are JSON arrays of
 * STRING IDs — cast both sides to string before strict comparison; activity
 * action keys use underscores.
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class KanbanWP_Reports {

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_js' ) );
		add_action( 'admin_post_kanbanwp_export_report_csv', array( __CLASS__, 'handle_csv_export' ) );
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
			'/reports/overview',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_overview' ),
				'permission_callback' => array( __CLASS__, 'check_view' ),
				'args'                => array(
					'board_id' => array(
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
		register_rest_route(
			'kanbanwp/v1',
			'/reports/workload',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_workload' ),
				'permission_callback' => array( __CLASS__, 'check_view' ),
				'args'                => array(
					'board_id' => array(
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
		register_rest_route(
			'kanbanwp/v1',
			'/reports/flow',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_flow' ),
				'permission_callback' => array( __CLASS__, 'check_view' ),
				'args'                => array(
					'board_id' => array(
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
					'days'     => array(
						'type'              => 'integer',
						'default'           => 30,
						'minimum'           => 7,
						'maximum'           => 365,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}

	/**
	 * Permission: board 'view' for the current user.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function check_view( $request ) {
		$board_id = absint( $request->get_param( 'board_id' ) );
		if ( current_user_can( 'kanbanwp_view_board', $board_id ) ) {
			return true;
		}
		return KanbanWP_Capabilities::board_error( $board_id );
	}

	/**
	 * GET /reports/overview
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function rest_overview( $request ) {
		return rest_ensure_response( self::overview( absint( $request->get_param( 'board_id' ) ) ) );
	}

	/**
	 * GET /reports/workload
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function rest_workload( $request ) {
		return rest_ensure_response( self::workload( absint( $request->get_param( 'board_id' ) ) ) );
	}

	/**
	 * GET /reports/flow
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function rest_flow( $request ) {
		return rest_ensure_response( self::flow( absint( $request->get_param( 'board_id' ) ), absint( $request->get_param( 'days' ) ) ) );
	}

	/*
	--------------------------------------------------------------------- */
	/*
	Computations                                                            */
	/* --------------------------------------------------------------------- */

	/**
	 * Task objects of a board.
	 *
	 * @param int $board_id Board ID.
	 * @return object[]
	 */
	protected static function tasks( $board_id ) {
		if ( ! is_callable( array( 'KanbanWP_Task', 'for_board' ) ) ) {
			return array();
		}
		// Users who cannot see internal tasks (clients, viewers) must not see
		// them in report counts either.
		$args = current_user_can( 'kanbanwp_view_internal', (int) $board_id ) ? array() : array( 'internal' => 0 );
		$out  = array();
		foreach ( (array) KanbanWP_Task::for_board( (int) $board_id, $args ) as $task ) {
			$out[] = kanbanwp_d_obj( $task );
		}
		return $out;
	}

	/**
	 * Stage objects of a board.
	 *
	 * @param int $board_id Board ID.
	 * @return object[]
	 */
	protected static function stages( $board_id ) {
		if ( ! is_callable( array( 'KanbanWP_Stage', 'for_board' ) ) ) {
			return array();
		}
		$out = array();
		foreach ( (array) KanbanWP_Stage::for_board( (int) $board_id ) as $stage ) {
			$out[] = kanbanwp_d_obj( $stage );
		}
		return $out;
	}

	/**
	 * Current time as a site-local "timestamp" (Unix time shifted by the
	 * site's UTC offset), the value current_time( 'timestamp' ) returned.
	 * Due dates are site-local Y-m-d, so the report maths uses this.
	 *
	 * @return int
	 */
	protected static function site_now() {
		$now = current_datetime();
		return $now->getTimestamp() + $now->getOffset();
	}

	/**
	 * Whether a task is completed.
	 *
	 * @param object $task Task object.
	 * @return bool
	 */
	protected static function is_completed( $task ) {
		return ! empty( $task->completed_at );
	}

	/**
	 * Assignee user IDs of a task as strings (JSON column convention).
	 * Merges the task column with the notifications engine's tracked map.
	 *
	 * @param object $task Task object.
	 * @return string[]
	 */
	protected static function task_assignees( $task ) {
		return kanbanwp_d_json_id_list( isset( $task->assignees ) ? $task->assignees : null );
	}

	/**
	 * Overview report for a board.
	 *
	 * @param int $board_id Board ID.
	 * @return array
	 */
	public static function overview( $board_id ) {
		$tasks  = self::tasks( $board_id );
		$stages = self::stages( $board_id );
		$now    = self::site_now();
		$today  = strtotime( gmdate( 'Y-m-d', $now ) );

		$by_stage    = array();
		$stage_names = array();
		foreach ( $stages as $stage ) {
			$sid                 = (int) $stage->id;
			$by_stage[ $sid ]    = 0;
			$stage_names[ $sid ] = isset( $stage->name ) ? $stage->name : '';
		}
		$by_priority     = array();
		$overdue         = 0;
		$due_this_week   = 0;
		$completed_weeks = 0;
		$cycle_total     = 0;
		$cycle_count     = 0;
		$week_ago        = $now - 7 * DAY_IN_SECONDS;

		foreach ( $tasks as $task ) {
			$sid = isset( $task->stage_id ) ? (int) $task->stage_id : 0;
			if ( isset( $by_stage[ $sid ] ) ) {
				++$by_stage[ $sid ];
			}
			$priority = isset( $task->priority ) ? (string) $task->priority : 'normal';
			if ( ! isset( $by_priority[ $priority ] ) ) {
				$by_priority[ $priority ] = 0;
			}
			++$by_priority[ $priority ];

			$completed = self::is_completed( $task );
			$due_ts    = ! empty( $task->due_date ) ? strtotime( $task->due_date ) : 0;

			if ( ! $completed && $due_ts ) {
				if ( $due_ts < $today ) {
					++$overdue;
				} elseif ( $due_ts < $now + 7 * DAY_IN_SECONDS ) {
					++$due_this_week;
				}
			}
			if ( $completed && ! empty( $task->completed_at ) && strtotime( $task->completed_at ) >= $week_ago ) {
				++$completed_weeks;
			}
			if ( $completed && ! empty( $task->created_at ) && ! empty( $task->completed_at ) ) {
				$created_ts   = strtotime( $task->created_at );
				$completed_ts = strtotime( $task->completed_at );
				if ( $created_ts && $completed_ts && $completed_ts >= $created_ts ) {
					$cycle_total += ( $completed_ts - $created_ts ) / DAY_IN_SECONDS;
					++$cycle_count;
				}
			}
		}

		$by_stage_out = array();
		foreach ( $by_stage as $sid => $count ) {
			$by_stage_out[] = array(
				'stage_id' => $sid,
				'stage'    => $stage_names[ $sid ],
				'tasks'    => $count,
			);
		}

		return array(
			'board_id'            => (int) $board_id,
			'total_tasks'         => count( $tasks ),
			'by_stage'            => $by_stage_out,
			'by_priority'         => $by_priority,
			'overdue'             => $overdue,
			'due_this_week'       => $due_this_week,
			'completed_this_week' => $completed_weeks,
			'avg_cycle_time_days' => $cycle_count ? round( $cycle_total / $cycle_count, 1 ) : 0,
		);
	}

	/**
	 * Workload report: per-member assignment counts.
	 *
	 * @param int $board_id Board ID.
	 * @return array
	 */
	public static function workload( $board_id ) {
		$tasks = self::tasks( $board_id );
		$now   = self::site_now();
		$today = strtotime( gmdate( 'Y-m-d', $now ) );
		$rows  = array();

		$members = is_callable( array( 'KanbanWP_Member', 'for_board' ) ) ? (array) KanbanWP_Member::for_board( (int) $board_id ) : array();
		foreach ( $members as $member ) {
			$member   = kanbanwp_d_obj( $member );
			$uid      = isset( $member->user_id ) ? (string) (int) $member->user_id : '0';
			$assigned = 0;
			$overdue  = 0;
			$due_week = 0;
			foreach ( $tasks as $task ) {
				if ( ! in_array( $uid, self::task_assignees( $task ), true ) ) {
					continue;
				}
				if ( self::is_completed( $task ) ) {
					continue;
				}
				++$assigned;
				$due_ts = ! empty( $task->due_date ) ? strtotime( $task->due_date ) : 0;
				if ( $due_ts ) {
					if ( $due_ts < $today ) {
						++$overdue;
					} elseif ( $due_ts < $now + 7 * DAY_IN_SECONDS ) {
						++$due_week;
					}
				}
			}
			$rows[] = array(
				'user_id'       => (int) $uid,
				/* translators: %s: user ID. */
				'name'          => isset( $member->display_name ) && '' !== $member->display_name ? $member->display_name : sprintf( __( 'User %s', 'kanbanwp' ), $uid ),
				'role'          => isset( $member->role ) ? $member->role : '',
				'assigned'      => $assigned,
				'overdue'       => $overdue,
				'due_this_week' => $due_week,
			);
		}
		usort(
			$rows,
			function ( $a, $b ) {
				if ( $a['assigned'] === $b['assigned'] ) {
					return 0;
				}
				return $a['assigned'] < $b['assigned'] ? 1 : -1;
			}
		);
		return array(
			'board_id' => (int) $board_id,
			'members'  => $rows,
		);
	}

	/**
	 * Cumulative flow: per-day task counts per stage.
	 *
	 * Uses task move history from the activity log when it is readable
	 * (actions like 'task.moved' with details): before its first move a task
	 * counts in the stage it was created in. Without history a task counts in
	 * its current stage. Tasks never count on days before they were created.
	 *
	 * @param int $board_id Board ID.
	 * @param int $days     Number of days.
	 * @return array {dates:[], series:{stage_name:[counts]}}
	 */
	public static function flow( $board_id, $days = 30 ) {
		$days   = max( 7, min( 365, (int) $days ) );
		$stages = self::stages( $board_id );
		$tasks  = self::tasks( $board_id );

		$dates = array();
		$now   = self::site_now();
		for ( $i = $days - 1; $i >= 0; $i-- ) {
			$dates[] = gmdate( 'Y-m-d', $now - $i * DAY_IN_SECONDS );
		}

		$transitions = self::read_transitions( $board_id ); // task_id => [[ts, stage_id], ...]

		$series           = array();
		$stage_id_to_name = array();
		foreach ( $stages as $stage ) {
			$name            = isset( $stage->name ) ? $stage->name : '';
			$series[ $name ] = array_fill( 0, count( $dates ), 0 );
			$stage_id_to_name[ (string) (int) $stage->id ] = $name;
		}

		foreach ( $dates as $di => $date ) {
			$day_end = strtotime( $date . ' 23:59:59' );
			foreach ( $tasks as $task ) {
				$created_ts = ! empty( $task->created_at ) ? strtotime( $task->created_at ) : 0;
				if ( $created_ts && $created_ts > $day_end ) {
					continue; // Did not exist yet.
				}
				$tid      = isset( $task->id ) ? (string) (int) $task->id : '';
				$stage_id = isset( $task->stage_id ) ? (string) (int) $task->stage_id : '';
				if ( $tid && isset( $transitions[ $tid ] ) ) {
					// Before its first move the task sat in the stage it was
					// created in: the first move's "from" stage when logged.
					$first = $transitions[ $tid ][0];
					if ( ! empty( $first[2] ) ) {
						$stage_id = (string) (int) $first[2];
					}
					foreach ( $transitions[ $tid ] as $tr ) {
						if ( $tr[0] <= $day_end ) {
							$stage_id = (string) (int) $tr[1];
						} else {
							break;
						}
					}
				}
				if ( isset( $stage_id_to_name[ $stage_id ] ) ) {
					++$series[ $stage_id_to_name[ $stage_id ] ][ $di ];
				}
			}
		}

		return array(
			'board_id' => (int) $board_id,
			'dates'    => $dates,
			'series'   => $series,
		);
	}

	/**
	 * Read per-task stage transitions from the activity log (best-effort).
	 *
	 * Reads every move entry of the board (not only the newest rows), oldest
	 * first. Details carry the new stage under new_stage_id / to_stage_id /
	 * stage_id / to, and the old stage under old_stage_id / from_stage_id /
	 * from when known.
	 *
	 * @param int $board_id Board ID.
	 * @return array task_id(string) => [[ts, to_stage_id, from_stage_id], ...] sorted by ts.
	 */
	protected static function read_transitions( $board_id ) {
		global $wpdb;

		$out = array();
		if ( ! class_exists( 'KanbanWP_DB' ) ) {
			return $out;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT task_id, action, details, created_at FROM %i WHERE board_id = %d AND task_id > 0 AND action LIKE %s ORDER BY created_at ASC, id ASC',
				KanbanWP_DB::table( 'activity' ),
				(int) $board_id,
				'%' . $wpdb->esc_like( 'mov' ) . '%'
			)
		);
		foreach ( (array) $rows as $event ) {
			$tid = (string) (int) $event->task_id;
			$ts  = ! empty( $event->created_at ) ? strtotime( (string) $event->created_at ) : 0;
			if ( ! $ts ) {
				continue;
			}
			$details = json_decode( (string) $event->details, true );
			if ( ! is_array( $details ) ) {
				$details = array();
			}
			$new_stage = 0;
			foreach ( array( 'new_stage_id', 'to_stage_id', 'stage_id', 'to' ) as $k ) {
				if ( isset( $details[ $k ] ) && is_numeric( $details[ $k ] ) ) {
					$new_stage = (int) $details[ $k ];
					break;
				}
			}
			if ( ! $new_stage ) {
				continue;
			}
			$old_stage = 0;
			foreach ( array( 'old_stage_id', 'from_stage_id', 'from' ) as $k ) {
				if ( isset( $details[ $k ] ) && is_numeric( $details[ $k ] ) ) {
					$old_stage = (int) $details[ $k ];
					break;
				}
			}
			if ( ! isset( $out[ $tid ] ) ) {
				$out[ $tid ] = array();
			}
			$out[ $tid ][] = array( $ts, $new_stage, $old_stage );
		}
		return $out;
	}

	/*
	--------------------------------------------------------------------- */
	/*
	Admin page                                                              */
	/* --------------------------------------------------------------------- */

	/**
	 * Register the Reports submenu.
	 */
	public static function register_menu() {
		$parent = apply_filters( 'kanbanwp_admin_parent_slug', 'kanbanwp' );
		add_submenu_page(
			$parent,
			__( 'Reports', 'kanbanwp' ),
			__( 'Reports', 'kanbanwp' ),
			'kanbanwp_manage',
			'kanbanwp-reports',
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Enqueue the reports script on our admin page.
	 *
	 * @param string $hook Hook suffix.
	 */
	public static function enqueue_js( $hook ) {
		if ( false === strpos( (string) $hook, 'kanbanwp-reports' ) ) {
			return;
		}
		wp_enqueue_script(
			'kanbanwp-reports',
			kanbanwp_d_asset_url( 'assets/js/kanbanwp-reports.js' ),
			array(),
			defined( 'KANBANWP_VERSION' ) ? KANBANWP_VERSION : '1.0.0',
			true
		);
		// Same board the page selects, so the charts load without ?board_id= in the URL.
		$board_id = self::selected_board_id( self::viewable_boards() );
		wp_localize_script(
			'kanbanwp-reports',
			'kanbanwpReports',
			array(
				'restUrl' => esc_url_raw( rest_url( 'kanbanwp/v1' ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'boardId' => $board_id,
				'i18n'    => array(
					'loading'           => __( 'Loading…', 'kanbanwp' ),
					'error'             => __( 'Could not load report data.', 'kanbanwp' ),
					'totalTasks'        => __( 'Total tasks', 'kanbanwp' ),
					'overdue'           => __( 'Overdue', 'kanbanwp' ),
					'dueThisWeek'       => __( 'Due this week', 'kanbanwp' ),
					'completedThisWeek' => __( 'Completed this week', 'kanbanwp' ),
					'avgCycleTime'      => __( 'Avg cycle time (days)', 'kanbanwp' ),
					'flowTableCaption'  => __( 'Cumulative flow: tasks in each stage per day', 'kanbanwp' ),
					'date'              => __( 'Date', 'kanbanwp' ),
				),
			)
		);
	}

	/**
	 * Boards the current user can view.
	 *
	 * @return array
	 */
	protected static function viewable_boards() {
		$boards  = array();
		$user_id = get_current_user_id();
		if ( is_callable( array( 'KanbanWP_Board', 'all' ) ) ) {
			foreach ( (array) KanbanWP_Board::all() as $board ) {
				$board = kanbanwp_d_obj( $board );
				if ( KanbanWP_Capabilities::user_can_board( $user_id, (int) $board->id, 'view' ) ) {
					$boards[] = $board;
				}
			}
		}
		return $boards;
	}

	/**
	 * Board shown on the Reports page: ?board_id= or the first viewable board.
	 *
	 * @param array $boards Viewable boards.
	 * @return int
	 */
	protected static function selected_board_id( $boards ) {
		$board_id = isset( $_GET['board_id'] ) ? absint( $_GET['board_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only board selector for display.
		if ( ! $board_id && $boards ) {
			$board_id = (int) $boards[0]->id;
		}
		return $board_id;
	}

	/**
	 * Render the Reports page.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'kanbanwp_manage' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'kanbanwp' ) );
		}
		$boards   = self::viewable_boards();
		$board_id = self::selected_board_id( $boards );
		$csv_url  = wp_nonce_url(
			add_query_arg(
				array(
					'action'   => 'kanbanwp_export_report_csv',
					'board_id' => $board_id,
					'type'     => 'overview',
				),
				admin_url( 'admin-post.php' )
			),
			'kanbanwp_export_csv',
			'kanbanwp_export_csv_nonce'
		);
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Reports', 'kanbanwp' ); ?></h1>
			<form method="get" action="">
				<input type="hidden" name="page" value="kanbanwp-reports" />
				<label for="kanbanwp-report-board"><?php esc_html_e( 'Board:', 'kanbanwp' ); ?></label>
				<select name="board_id" id="kanbanwp-report-board" data-kanbanwp-autosubmit>
					<?php foreach ( $boards as $board ) : ?>
						<option value="<?php echo esc_attr( $board->id ); ?>" <?php selected( $board_id, (int) $board->id ); ?>>
							<?php echo esc_html( isset( $board->name ) && '' !== $board->name ? $board->name : $board->id ); ?>
						</option>
					<?php endforeach; ?>
				</select>
				<a class="button" style="margin-left:8px;" href="<?php echo esc_url( $csv_url ); ?>">
					<?php esc_html_e( 'Export CSV', 'kanbanwp' ); ?>
				</a>
			</form>

			<?php if ( $board_id ) : ?>
				<h2><?php esc_html_e( 'Overview', 'kanbanwp' ); ?></h2>
				<div id="kanbanwp-report-cards" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;max-width:1000px;">
					<p><?php esc_html_e( 'Loading…', 'kanbanwp' ); ?></p>
				</div>

				<h2><?php esc_html_e( 'Workload', 'kanbanwp' ); ?></h2>
				<table class="widefat striped" id="kanbanwp-report-workload" style="max-width:1000px;">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Member', 'kanbanwp' ); ?></th>
							<th><?php esc_html_e( 'Role', 'kanbanwp' ); ?></th>
							<th><?php esc_html_e( 'Assigned', 'kanbanwp' ); ?></th>
							<th><?php esc_html_e( 'Overdue', 'kanbanwp' ); ?></th>
							<th><?php esc_html_e( 'Due this week', 'kanbanwp' ); ?></th>
						</tr>
					</thead>
					<tbody><tr><td colspan="5"><?php esc_html_e( 'Loading…', 'kanbanwp' ); ?></td></tr></tbody>
				</table>

				<h2><?php esc_html_e( 'Cumulative flow (last 30 days)', 'kanbanwp' ); ?></h2>
				<canvas id="kanbanwp-flow-chart" width="1000" height="320" style="max-width:1000px;width:100%;border:1px solid #ccd0d4;background:#fff;" role="img" aria-label="<?php esc_attr_e( 'Cumulative flow chart: tasks in each stage per day for the last 30 days. The same data follows as a table.', 'kanbanwp' ); ?>"></canvas>
				<div id="kanbanwp-flow-legend" style="margin-top:8px;"></div>
				<div id="kanbanwp-flow-table" class="screen-reader-text"></div>
			<?php else : ?>
				<p><?php esc_html_e( 'No boards available.', 'kanbanwp' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Stream a CSV export of a report.
	 */
	public static function handle_csv_export() {
		check_admin_referer( 'kanbanwp_export_csv', 'kanbanwp_export_csv_nonce' );
		if ( ! current_user_can( 'kanbanwp_manage' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'kanbanwp' ) );
		}
		$board_id = isset( $_GET['board_id'] ) ? absint( $_GET['board_id'] ) : 0;
		$type     = isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : 'overview';
		if ( ! in_array( $type, array( 'overview', 'workload', 'flow' ), true ) ) {
			$type = 'overview';
		}
		$check = KanbanWP_Capabilities::require_board( $board_id, 'view' );
		if ( is_wp_error( $check ) ) {
			wp_die( esc_html( $check->get_error_message() ) );
		}

		$filename = sprintf( 'kanbanwp-%s-report-board-%d-%s.csv', $type, $board_id, gmdate( 'Ymd-His' ) );
		header( 'Content-Type: text/csv; charset=' . get_option( 'blog_charset' ) );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streams the CSV download to the browser through fputcsv(); nothing is written to disk.

		if ( 'workload' === $type ) {
			$data = self::workload( $board_id );
			self::csv_row( $out, array( 'user_id', 'name', 'role', 'assigned', 'overdue', 'due_this_week' ) );
			foreach ( $data['members'] as $m ) {
				self::csv_row( $out, array( $m['user_id'], $m['name'], $m['role'], $m['assigned'], $m['overdue'], $m['due_this_week'] ) );
			}
		} elseif ( 'flow' === $type ) {
			$data   = self::flow( $board_id, 30 );
			$header = array_merge( array( 'date' ), array_keys( $data['series'] ) );
			self::csv_row( $out, $header );
			foreach ( $data['dates'] as $di => $date ) {
				$row = array( $date );
				foreach ( $data['series'] as $counts ) {
					$row[] = isset( $counts[ $di ] ) ? $counts[ $di ] : 0;
				}
				self::csv_row( $out, $row );
			}
		} else {
			$data = self::overview( $board_id );
			self::csv_row( $out, array( 'metric', 'value' ) );
			self::csv_row( $out, array( 'total_tasks', $data['total_tasks'] ) );
			self::csv_row( $out, array( 'overdue', $data['overdue'] ) );
			self::csv_row( $out, array( 'due_this_week', $data['due_this_week'] ) );
			self::csv_row( $out, array( 'completed_this_week', $data['completed_this_week'] ) );
			self::csv_row( $out, array( 'avg_cycle_time_days', $data['avg_cycle_time_days'] ) );
			foreach ( $data['by_stage'] as $s ) {
				self::csv_row( $out, array( 'stage: ' . $s['stage'], $s['tasks'] ) );
			}
			foreach ( $data['by_priority'] as $p => $c ) {
				self::csv_row( $out, array( 'priority: ' . $p, $c ) );
			}
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the php://output stream used for the CSV download.
		exit;
	}

	/**
	 * Write one CSV row. Text cells that a spreadsheet would read as a
	 * formula (starting with = + - @, tab or CR) get a leading single quote.
	 *
	 * @param resource $out CSV stream.
	 * @param array    $row Cells.
	 */
	protected static function csv_row( $out, $row ) {
		foreach ( $row as $i => $cell ) {
			if ( is_string( $cell ) && '' !== $cell && false !== strpos( "=+-@\t\r", $cell[0] ) ) {
				$row[ $i ] = "'" . $cell;
			}
		}
		fputcsv( $out, $row );
	}
}

KanbanWP_Reports::init();
