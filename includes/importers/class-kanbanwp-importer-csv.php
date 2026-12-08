<?php
/**
 * KanbanWP — CSV importer.
 *
 * Expected headers (case-insensitive; extra columns are ignored):
 *   title, description, stage, priority, assignee, due_date, start_date,
 *   labels, swimlane
 *
 *  - 'title' is required; rows without a title are skipped.
 *  - 'stage': missing stages are created on the board.
 *  - 'priority': one of low, normal, high, urgent (anything else -> normal).
 *  - 'assignee': matched by user login first, then email.
 *  - 'due_date' / 'start_date': parsed with strtotime, stored as Y-m-d.
 *  - 'labels': separated by "|" or ","; labels are created on the board when
 *    the label model is available.
 *  - 'swimlane': passed through to the task.
 *
 * Usage: KanbanWP_Importer_CSV::import( $csv_string_or_rows, $args )
 * $args: board_id (int), board_title (string), delimiter (string, default ","),
 * from_file (bool: treat the first argument as a file path; admin/CLI only).
 *
 * Returns array( 'board_id' => int, 'imported' => array( 'stages' => n,
 * 'tasks' => n ), 'report' => array(...) ) or WP_Error.
 *
 * Conventions (verified against workstream A): models return OBJECTS and
 * create() returns int|WP_Error; boards/stages use the 'name' field; task
 * assignees/labels are arrays of IDs.
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class KanbanWP_Importer_CSV {

	/**
	 * Detect whether input looks like our CSV format.
	 *
	 * @param mixed $file_or_data File path (with $from_file), CSV string, or rows array.
	 * @param bool  $from_file    Whether a string is a file path.
	 * @return bool
	 */
	public static function detect( $file_or_data, $from_file = false ) {
		$rows = self::read_rows( $file_or_data, ',', $from_file );
		if ( is_wp_error( $rows ) || empty( $rows ) ) {
			return false;
		}
		$headers = array_map( 'strtolower', array_map( 'trim', $rows[0] ) );
		return in_array( 'title', $headers, true );
	}

	/**
	 * Import CSV data.
	 *
	 * @param mixed $file_or_data CSV string, rows array, or a file path when
	 *                            $args['from_file'] is true.
	 * @param array $args         {board_id:int, board_title:string, delimiter:string, from_file:bool}.
	 * @return array|WP_Error
	 */
	public static function import( $file_or_data, $args = array() ) {
		$delimiter = isset( $args['delimiter'] ) && is_scalar( $args['delimiter'] ) && '' !== (string) $args['delimiter'] ? substr( (string) $args['delimiter'], 0, 1 ) : ',';
		$rows      = self::read_rows( $file_or_data, $delimiter, ! empty( $args['from_file'] ) );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		if ( count( $rows ) < 2 ) {
			return new WP_Error( 'kanbanwp_csv_empty', __( 'The CSV file has no data rows.', 'kanbanwp' ) );
		}
		$headers = array_map(
			function ( $h ) {
				return strtolower( trim( (string) $h ) );
			},
			array_shift( $rows )
		);
		if ( ! in_array( 'title', $headers, true ) ) {
			return new WP_Error( 'kanbanwp_csv_headers', __( 'The CSV must have a "title" column.', 'kanbanwp' ) );
		}

		$board_id = isset( $args['board_id'] ) ? (int) $args['board_id'] : 0;
		if ( ! $board_id || ! KanbanWP_Board::get( $board_id ) ) {
			$board_title = isset( $args['board_title'] ) && is_scalar( $args['board_title'] ) ? sanitize_text_field( (string) $args['board_title'] ) : '';
			if ( '' === $board_title ) {
				$board_title = __( 'CSV import', 'kanbanwp' );
			}
			$created = KanbanWP_Board::create(
				array(
					'name'     => $board_title,
					'template' => 'none',
				)
			);
			if ( is_wp_error( $created ) || ! $created ) {
				return new WP_Error( 'kanbanwp_import_board_failed', __( 'Could not create the board.', 'kanbanwp' ) );
			}
			$board_id = (int) $created;
		}

		$stage_map  = self::stage_map( $board_id );
		$label_map  = self::label_map( $board_id ); // Reuse existing labels by name.
		$num_tasks  = 0;
		$num_stages = 0;
		$skipped    = 0;
		$position   = array();

		foreach ( $rows as $row ) {
			if ( count( $row ) < count( $headers ) ) {
				$row = array_pad( $row, count( $headers ), '' );
			}
			$record = array();
			foreach ( $headers as $i => $header ) {
				$record[ $header ] = isset( $row[ $i ] ) ? trim( (string) $row[ $i ] ) : '';
			}
			if ( '' === $record['title'] ) {
				++$skipped;
				continue;
			}

			// Stage: find or create.
			$stage_title = isset( $record['stage'] ) && '' !== $record['stage'] ? $record['stage'] : __( 'To Do', 'kanbanwp' );
			$stage_key   = strtolower( $stage_title );
			if ( ! isset( $stage_map[ $stage_key ] ) ) {
				// No position: the model appends after the board's existing stages.
				$sres = KanbanWP_Stage::create(
					array(
						'board_id' => $board_id,
						'name'     => $stage_title,
					)
				);
				if ( is_wp_error( $sres ) || ! $sres ) {
					++$skipped;
					continue;
				}
				$stage_map[ $stage_key ] = (int) $sres;
				++$num_stages;
			}
			$stage_id = $stage_map[ $stage_key ];
			if ( ! isset( $position[ $stage_id ] ) ) {
				// Append after the tasks already in the stage.
				$position[ $stage_id ] = KanbanWP_Task::next_position( $stage_id );
			}

			// Priority whitelist (low, normal, high, urgent).
			$priority = isset( $record['priority'] ) ? strtolower( $record['priority'] ) : 'normal';
			if ( ! in_array( $priority, array( 'low', 'normal', 'high', 'urgent' ), true ) ) {
				$priority = 'normal';
			}

			// Assignee by login, then email.
			$assignees = array();
			if ( ! empty( $record['assignee'] ) ) {
				$user = get_user_by( 'login', $record['assignee'] );
				if ( ! $user && is_email( $record['assignee'] ) ) {
					$user = get_user_by( 'email', $record['assignee'] );
				}
				if ( $user ) {
					$assignees[] = (string) (int) $user->ID;
				}
			}

			// Labels split on | or ,.
			$label_ids = array();
			if ( ! empty( $record['labels'] ) ) {
				$names = preg_split( '/[|,]/', $record['labels'] );
				foreach ( $names as $name ) {
					$name = trim( $name );
					if ( '' === $name ) {
						continue;
					}
					$lkey = strtolower( $name );
					if ( ! isset( $label_map[ $lkey ] ) ) {
						$label_map[ $lkey ] = self::ensure_label( $board_id, $name );
					}
					if ( $label_map[ $lkey ] ) {
						$label_ids[] = (string) $label_map[ $lkey ];
					}
				}
			}

			$task_args = array(
				'board_id'    => $board_id,
				'stage_id'    => $stage_id,
				'title'       => sanitize_text_field( $record['title'] ),
				'description' => isset( $record['description'] ) ? sanitize_textarea_field( $record['description'] ) : '',
				'priority'    => $priority,
				'due_date'    => self::parse_date( isset( $record['due_date'] ) ? $record['due_date'] : '' ),
				'start_date'  => self::parse_date( isset( $record['start_date'] ) ? $record['start_date'] : '' ),
				'position'    => $position[ $stage_id ]++,
				'assignees'   => $assignees,
				'labels'      => array_values( array_unique( $label_ids ) ),
			);
			if ( ! empty( $record['swimlane'] ) ) {
				$task_args['swimlane'] = sanitize_text_field( $record['swimlane'] );
			}

			$tres = KanbanWP_Task::create( $task_args );
			if ( is_wp_error( $tres ) || ! $tres ) {
				++$skipped;
				continue;
			}
			++$num_tasks;
		}

		// Stages are created as rows are read, so the done stage was only
		// known at the end: recompute completion for the whole board.
		KanbanWP_Task::recompute_completed( $board_id );

		return array(
			'board_id' => $board_id,
			'imported' => array(
				'stages' => $num_stages,
				'tasks'  => $num_tasks,
			),
			'report'   => array(
				'skipped_rows' => $skipped,
			),
		);
	}

	/**
	 * Read rows from a file path, CSV string, or rows array.
	 *
	 * A string is CSV content; it is opened as a file only when $from_file is
	 * true (admin upload handler and WP-CLI). REST never sets it.
	 *
	 * @param mixed  $file_or_data Input.
	 * @param string $delimiter    CSV delimiter.
	 * @param bool   $from_file    Whether a string is a file path.
	 * @return array|WP_Error Rows (first row = headers).
	 */
	protected static function read_rows( $file_or_data, $delimiter, $from_file = false ) {
		if ( is_array( $file_or_data ) ) {
			return $file_or_data;
		}
		if ( ! is_string( $file_or_data ) ) {
			return new WP_Error( 'kanbanwp_csv_input', __( 'Invalid CSV input.', 'kanbanwp' ) );
		}
		$handle       = null;
		$close_handle = false;
		if ( $from_file ) {
			$handle = is_file( $file_or_data ) && is_readable( $file_or_data ) ? fopen( $file_or_data, 'r' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streams the uploaded CSV through fgetcsv(); WP_Filesystem has no line reader.
			if ( ! $handle ) {
				return new WP_Error( 'kanbanwp_csv_read', __( 'Could not read the CSV file.', 'kanbanwp' ) );
			}
			$close_handle = true;
		} else {
			$handle = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- In-memory php://temp stream so fgetcsv() can parse a CSV string.
			fwrite( $handle, $file_or_data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Writes to the in-memory php://temp stream.
			rewind( $handle );
			$close_handle = true;
		}
		$rows = array();
		while ( ( $row = fgetcsv( $handle, 0, $delimiter ) ) !== false ) {
			$empty = true;
			foreach ( $row as $cell ) {
				if ( '' !== trim( (string) $cell ) ) {
					$empty = false;
					break;
				}
			}
			if ( $empty ) {
				continue;
			}
			if ( empty( $rows ) && isset( $row[0] ) ) {
				$row[0] = preg_replace( '/^\xEF\xBB\xBF/', '', $row[0] );
			}
			$rows[] = $row;
		}
		if ( $close_handle ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the fgetcsv() stream opened above.
		}
		return $rows;
	}

	/**
	 * Map of lowercase stage name -> stage ID for a board.
	 *
	 * @param int $board_id Board ID.
	 * @return array
	 */
	protected static function stage_map( $board_id ) {
		$map = array();
		if ( ! is_callable( array( 'KanbanWP_Stage', 'for_board' ) ) ) {
			return $map;
		}
		foreach ( (array) KanbanWP_Stage::for_board( (int) $board_id ) as $stage ) {
			$stage = is_object( $stage ) ? $stage : (object) $stage;
			$map[ strtolower( isset( $stage->name ) ? $stage->name : '' ) ] = (int) $stage->id;
		}
		return $map;
	}

	/**
	 * Map of lowercase label name -> label ID for a board's existing labels.
	 *
	 * @param int $board_id Board ID.
	 * @return array
	 */
	protected static function label_map( $board_id ) {
		$map = array();
		if ( ! class_exists( 'KanbanWP_Label' ) || ! is_callable( array( 'KanbanWP_Label', 'for_board' ) ) ) {
			return $map;
		}
		foreach ( (array) KanbanWP_Label::for_board( (int) $board_id ) as $label ) {
			$label = is_object( $label ) ? $label : (object) $label;
			$name  = strtolower( isset( $label->name ) ? (string) $label->name : '' );
			if ( '' !== $name && ! isset( $map[ $name ] ) ) {
				$map[ $name ] = (int) $label->id;
			}
		}
		return $map;
	}

	/**
	 * Create a board label when the model supports it.
	 *
	 * @param int    $board_id Board ID.
	 * @param string $name     Label name.
	 * @return int Label ID or 0.
	 */
	protected static function ensure_label( $board_id, $name ) {
		if ( ! class_exists( 'KanbanWP_Label' ) || ! is_callable( array( 'KanbanWP_Label', 'create' ) ) ) {
			return 0;
		}
		$res = KanbanWP_Label::create(
			array(
				'board_id' => (int) $board_id,
				'name'     => $name,
			)
		);
		return ( is_wp_error( $res ) || ! $res ) ? 0 : (int) $res;
	}

	/**
	 * Parse a free-form date to Y-m-d.
	 *
	 * @param string $value Date string.
	 * @return string Y-m-d or ''.
	 */
	protected static function parse_date( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}
		$ts = strtotime( $value );
		return $ts ? gmdate( 'Y-m-d', $ts ) : '';
	}
}
