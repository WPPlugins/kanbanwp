<?php
/**
 * KanbanWP — Legacy "Kanban for WordPress" importer.
 *
 * The original Kanban for WordPress plugin (2015–2026, closed on
 * WordPress.org 2024-03-07) stored its data in its own tables/options rather
 * than KanbanWP's schema. This importer probes for that leftover data and
 * imports it best-effort:
 *
 *  - detect(): scans this site's tables (same prefix) whose name contains
 *    "kanban" (excluding this plugin's own kwp_* tables and, on multisite,
 *    other sites' tables) and options starting with "kanban_".
 *    Returns array( 'found' => bool, 'tables' => array, 'options' => array ).
 *  - import( $file_or_data = null, $args = array() ): imports boards -> boards
 *    and cards -> tasks using column inspection (DESC) to map columns
 *    best-effort. $args supports 'dry_run' => true, which returns what WOULD
 *    be imported without creating anything.
 *
 * Returns array( 'board_id' => int, 'imported' => array( 'stages' => n,
 * 'tasks' => n ), 'report' => array(...) ) on success, or WP_Error when
 * nothing usable is found. Never fatals when no legacy data exists.
 *
 * Conventions (verified against workstream A): models return OBJECTS and
 * create() returns int|WP_Error; boards/stages use the 'name' field.
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class KanbanWP_Importer_Legacy {

	/**
	 * Probe for legacy Kanban data.
	 *
	 * @return array {found:bool, tables:array, options:array}
	 */
	public static function detect() {
		global $wpdb;
		$tables  = array();
		$options = array();

		// Only this site's tables: other installs in the same database and,
		// on multisite, other sites ({prefix}{N}_...) are not ours to read.
		$like = $wpdb->esc_like( $wpdb->prefix ) . '%' . $wpdb->esc_like( 'kanban' ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off probe for legacy plugin tables.
		$found = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) );
		if ( is_array( $found ) ) {
			foreach ( $found as $table ) {
				$table = (string) $table;
				if ( 0 !== strpos( $table, $wpdb->prefix ) ) {
					continue; // LIKE is case-insensitive on some setups.
				}
				$rest = substr( $table, strlen( $wpdb->prefix ) );
				if ( 0 === strpos( $rest, 'kwp_' ) ) {
					continue; // Our own tables.
				}
				if ( is_multisite() && preg_match( '/^\d+_/', $rest ) ) {
					continue; // Another site's tables.
				}
				$tables[] = $table;
			}
		}

		$opt_like = $wpdb->esc_like( 'kanban_' ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off probe for legacy plugin options by prefix.
		$opts = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $opt_like ) );
		if ( is_array( $opts ) ) {
			$options = $opts;
		}

		return array(
			'found'   => ! empty( $tables ) || ! empty( $options ),
			'tables'  => $tables,
			'options' => $options,
		);
	}

	/**
	 * Import legacy data.
	 *
	 * @param mixed $file_or_data Unused (kept for importer interface parity).
	 * @param array $args         {dry_run:bool}.
	 * @return array|WP_Error
	 */
	public static function import( $file_or_data = null, $args = array() ) {
		$dry_run = ! empty( $args['dry_run'] );
		$detect  = self::detect();
		if ( ! $detect['found'] ) {
			return new WP_Error(
				'kanbanwp_legacy_none',
				__( 'No legacy Kanban data found. Checked for tables containing "kanban" and options starting with "kanban_".', 'kanbanwp' )
			);
		}

		$plan = self::build_plan( $detect['tables'] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		if ( empty( $plan['boards'] ) ) {
			return new WP_Error(
				'kanbanwp_legacy_unusable',
				__( 'Legacy Kanban tables were found, but none contained recognizable board/card data.', 'kanbanwp' )
			);
		}

		$report = array(
			'tables_found' => $detect['tables'],
			'boards'       => array(),
		);
		foreach ( $plan['boards'] as $planned ) {
			$report['boards'][] = array(
				'title'  => $planned['title'],
				'stages' => count( $planned['stages'] ),
				'tasks'  => count( $planned['tasks'] ),
			);
		}

		if ( $dry_run ) {
			$stages = 0;
			$tasks  = 0;
			foreach ( $report['boards'] as $b ) {
				$stages += $b['stages'];
				$tasks  += $b['tasks'];
			}
			return array(
				'dry_run'  => true,
				'board_id' => 0,
				'imported' => array(
					'stages' => $stages,
					'tasks'  => $tasks,
				),
				'report'   => $report,
			);
		}

		$total_stages = 0;
		$total_tasks  = 0;
		$first_board  = 0;
		foreach ( $plan['boards'] as $planned ) {
			$created = KanbanWP_Board::create(
				array(
					'name'        => $planned['title'],
					'description' => __( 'Imported from legacy Kanban data.', 'kanbanwp' ),
					'template'    => 'none',
				)
			);
			if ( is_wp_error( $created ) || ! $created ) {
				continue;
			}
			$board_id = (int) $created;
			if ( ! $first_board ) {
				$first_board = $board_id;
			}
			$stage_map = array();
			$position  = 0;
			foreach ( $planned['stages'] as $stage_title ) {
				$sres = KanbanWP_Stage::create(
					array(
						'board_id' => $board_id,
						'name'     => $stage_title,
						'position' => $position++,
					)
				);
				if ( is_wp_error( $sres ) || ! $sres ) {
					continue;
				}
				$stage_map[ $stage_title ] = (int) $sres;
				++$total_stages;
			}
			foreach ( $planned['tasks'] as $ptask ) {
				$stage_id = isset( $stage_map[ $ptask['stage'] ] ) ? $stage_map[ $ptask['stage'] ] : reset( $stage_map );
				if ( ! $stage_id ) {
					continue;
				}
				$tres = KanbanWP_Task::create(
					array(
						'board_id'    => $board_id,
						'stage_id'    => $stage_id,
						'title'       => $ptask['title'],
						'description' => $ptask['description'],
						'position'    => $ptask['position'],
					)
				);
				if ( ! is_wp_error( $tres ) && $tres ) {
					++$total_tasks;
				}
			}
		}

		return array(
			'board_id' => $first_board,
			'imported' => array(
				'stages' => $total_stages,
				'tasks'  => $total_tasks,
			),
			'report'   => $report,
		);
	}

	/**
	 * Build an import plan from candidate tables.
	 *
	 * @param array $tables Table names.
	 * @return array|WP_Error {boards: array}
	 */
	protected static function build_plan( $tables ) {
		global $wpdb;
		$boards_table = '';
		$cards_table  = '';
		$lists_table  = '';
		foreach ( $tables as $table ) {
			$lower = strtolower( $table );
			if ( false !== strpos( $lower, 'board' ) && '' === $boards_table ) {
				$boards_table = $table;
			} elseif ( ( false !== strpos( $lower, 'card' ) || false !== strpos( $lower, 'task' ) ) && '' === $cards_table ) {
				$cards_table = $table;
			} elseif ( ( false !== strpos( $lower, 'list' ) || false !== strpos( $lower, 'status' ) || false !== strpos( $lower, 'column' ) ) && '' === $lists_table ) {
				$lists_table = $table;
			}
		}
		if ( '' === $boards_table && '' === $cards_table ) {
			return new WP_Error(
				'kanbanwp_legacy_unusable',
				__( 'Legacy Kanban tables were found, but none looked like boards or cards.', 'kanbanwp' )
			);
		}

		$plan = array( 'boards' => array() );

		if ( $boards_table ) {
			$cols     = self::table_columns( $boards_table );
			$titlecol = self::pick_column( $cols, array( 'title', 'name', 'board_title', 'label' ) );
			$idcol    = self::pick_column( $cols, array( 'id', 'board_id' ) );
			if ( ! $titlecol ) {
				return new WP_Error( 'kanbanwp_legacy_unusable', __( 'Legacy boards table has no recognizable title column.', 'kanbanwp' ) );
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Legacy plugin table, one-off import.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', self::safe_table( $boards_table ) ), ARRAY_A );
			foreach ( (array) $rows as $row ) {
				$plan['boards'][] = array(
					'old_id' => $idcol && isset( $row[ $idcol ] ) ? $row[ $idcol ] : null,
					'title'  => self::cell( $row, $titlecol, __( 'Imported board', 'kanbanwp' ) ),
					'stages' => array(),
					'tasks'  => array(),
				);
			}
		}

		// Stages from a lists/statuses table when one exists.
		$list_stage_titles = array();
		$list_id_to_title  = array();
		if ( $lists_table ) {
			$cols     = self::table_columns( $lists_table );
			$titlecol = self::pick_column( $cols, array( 'title', 'name', 'status', 'label' ) );
			$idcol    = self::pick_column( $cols, array( 'id', 'list_id', 'status_id' ) );
			if ( $titlecol ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Legacy plugin table, one-off import.
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', self::safe_table( $lists_table ) ), ARRAY_A );
				foreach ( (array) $rows as $row ) {
					$t = self::cell( $row, $titlecol, '' );
					if ( '' === $t ) {
						continue;
					}
					$list_stage_titles[] = $t;
					if ( $idcol && isset( $row[ $idcol ] ) ) {
						$list_id_to_title[ $row[ $idcol ] ] = $t;
					}
				}
			}
		}

		if ( $cards_table ) {
			$cols        = self::table_columns( $cards_table );
			$titlecol    = self::pick_column( $cols, array( 'title', 'name', 'card_title', 'subject' ) );
			$desccol     = self::pick_column( $cols, array( 'description', 'content', 'text', 'body', 'card_description' ) );
			$boardcol    = self::pick_column( $cols, array( 'board_id', 'board' ) );
			$statuscol   = self::pick_column( $cols, array( 'status', 'list_id', 'column_id', 'stage', 'state', 'list' ) );
			$positioncol = self::pick_column( $cols, array( 'position', 'order', 'sort', 'sort_order', 'ordering' ) );
			if ( ! $titlecol ) {
				return new WP_Error( 'kanbanwp_legacy_unusable', __( 'Legacy cards table has no recognizable title column.', 'kanbanwp' ) );
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Legacy plugin table, one-off import.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', self::safe_table( $cards_table ) ), ARRAY_A );

			if ( empty( $plan['boards'] ) ) {
				$plan['boards'][] = array(
					'old_id' => null,
					'title'  => __( 'Legacy Kanban import', 'kanbanwp' ),
					'stages' => array(),
					'tasks'  => array(),
				);
			}

			foreach ( (array) $rows as $row ) {
				$board_index = 0;
				if ( $boardcol && isset( $row[ $boardcol ] ) ) {
					foreach ( $plan['boards'] as $i => $b ) {
						if ( null !== $b['old_id'] && (string) $b['old_id'] === (string) $row[ $boardcol ] ) {
							$board_index = $i;
							break;
						}
					}
				}
				$stage_title = __( 'To Do', 'kanbanwp' );
				if ( $statuscol && isset( $row[ $statuscol ] ) && '' !== (string) $row[ $statuscol ] ) {
					$raw         = $row[ $statuscol ];
					$stage_title = isset( $list_id_to_title[ $raw ] ) ? $list_id_to_title[ $raw ] : (string) $raw;
				}
				if ( ! in_array( $stage_title, $plan['boards'][ $board_index ]['stages'], true ) ) {
					$plan['boards'][ $board_index ]['stages'][] = $stage_title;
				}
				$plan['boards'][ $board_index ]['tasks'][] = array(
					'title'       => self::cell( $row, $titlecol, __( 'Untitled card', 'kanbanwp' ) ),
					'description' => $desccol ? self::cell( $row, $desccol, '' ) : '',
					'stage'       => $stage_title,
					'position'    => $positioncol && isset( $row[ $positioncol ] ) ? (int) $row[ $positioncol ] : 0,
				);
			}
		}

		// Prefer explicit list titles as the stage order when available.
		foreach ( $plan['boards'] as $i => $b ) {
			if ( $list_stage_titles ) {
				$merged = $list_stage_titles;
				foreach ( $b['stages'] as $st ) {
					if ( ! in_array( $st, $merged, true ) ) {
						$merged[] = $st;
					}
				}
				$plan['boards'][ $i ]['stages'] = $merged;
			}
			if ( empty( $plan['boards'][ $i ]['stages'] ) ) {
				$plan['boards'][ $i ]['stages'] = array( __( 'To Do', 'kanbanwp' ), __( 'Doing', 'kanbanwp' ), __( 'Done', 'kanbanwp' ) );
				foreach ( $plan['boards'][ $i ]['tasks'] as $ti => $t ) {
					$plan['boards'][ $i ]['tasks'][ $ti ]['stage'] = __( 'To Do', 'kanbanwp' );
				}
			}
		}

		return $plan;
	}

	/**
	 * Get column names for a table.
	 *
	 * @param string $table Table name.
	 * @return array
	 */
	protected static function table_columns( $table ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Legacy plugin table, one-off import.
		$cols = $wpdb->get_col( $wpdb->prepare( 'DESC %i', self::safe_table( $table ) ), 0 );
		return is_array( $cols ) ? $cols : array();
	}

	/**
	 * Strip anything but safe characters from a table name.
	 *
	 * @param string $table Table name.
	 * @return string
	 */
	protected static function safe_table( $table ) {
		return preg_replace( '/[^A-Za-z0-9_]/', '', $table );
	}

	/**
	 * Pick the first candidate column present in the column list.
	 *
	 * @param array $cols       Column names.
	 * @param array $candidates Preferred names in order.
	 * @return string Column name or ''.
	 */
	protected static function pick_column( $cols, $candidates ) {
		$lower = array_map( 'strtolower', $cols );
		foreach ( $candidates as $candidate ) {
			$idx = array_search( strtolower( $candidate ), $lower, true );
			if ( false !== $idx ) {
				return $cols[ $idx ];
			}
		}
		return '';
	}

	/**
	 * Read a cell with a fallback.
	 *
	 * @param array  $row      Row array.
	 * @param string $col      Column name.
	 * @param string $fallback Fallback value.
	 * @return string
	 */
	protected static function cell( $row, $col, $fallback ) {
		if ( isset( $row[ $col ] ) && '' !== (string) $row[ $col ] ) {
			return (string) $row[ $col ];
		}
		return $fallback;
	}
}
