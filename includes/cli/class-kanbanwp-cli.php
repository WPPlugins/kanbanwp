<?php
/**
 * KanbanWP WP-CLI commands.
 *
 *   wp kanbanwp board list [--format=table]
 *   wp kanbanwp board create --name=<name> [--template=<key>] [--description=<text>]
 *   wp kanbanwp board delete <id> [--yes]
 *   wp kanbanwp board duplicate <id> --name=<name>
 *   wp kanbanwp task list --board=<id> [--stage=<id>] [--format=table]
 *   wp kanbanwp task create --board=<id> --title=<title> [--stage=<id>] [--priority=<p>] [--assignee=<id>] [--due=<Y-m-d>]
 *   wp kanbanwp task update <id> [--title=] [--priority=] [--due=] [--stage=]
 *   wp kanbanwp task move <id> --stage=<id> [--position=<n>]
 *   wp kanbanwp task delete <id> [--yes]
 *   wp kanbanwp import trello --file=<path> [--board-name=<name>]
 *   wp kanbanwp import csv --file=<path> [--board-name=<name>]
 *   wp kanbanwp import json --file=<path> [--board-name=<name>]
 *   wp kanbanwp import legacy [--dry-run]
 *   wp kanbanwp export board <id> [--file=<path>]
 *   wp kanbanwp ai usage [--user-id=<id>] [--format=table]
 *
 * CLI runs in an admin context, so capability checks are not required here.
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

/**
 * Shared helpers for the CLI commands.
 */
abstract class KanbanWP_CLI_Base {

	/**
	 * Extract a numeric ID from a model create() result.
	 */
	protected static function created_id( $result ) {
		if ( is_numeric( $result ) ) {
			return absint( $result );
		}
		if ( is_array( $result ) && isset( $result['id'] ) ) {
			return absint( $result['id'] );
		}
		return 0;
	}

	/**
	 * Load a board or bail with an error.
	 */
	protected static function need_board( $board_id ) {
		$board = KanbanWP_Board::get( absint( $board_id ) );
		if ( empty( $board ) ) {
			WP_CLI::error( sprintf( 'Board %d not found.', absint( $board_id ) ) );
		}
		return $board;
	}

	/**
	 * Load a task or bail with an error.
	 */
	protected static function need_task( $task_id ) {
		$task = KanbanWP_Task::get( absint( $task_id ) );
		if ( empty( $task ) ) {
			WP_CLI::error( sprintf( 'Task %d not found.', absint( $task_id ) ) );
		}
		return $task;
	}
}

/**
 * Board management: wp kanbanwp board <command>
 */
class KanbanWP_CLI_Board extends KanbanWP_CLI_Base {

	/**
	 * List boards.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format. Default: table.
	 *
	 * @subcommand list
	 */
	public function list_( $args, $assoc_args ) {
		$format = isset( $assoc_args['format'] ) ? $assoc_args['format'] : 'table';
		$boards = KanbanWP_Board::all();
		$items  = array();
		foreach ( (array) $boards as $board ) {
			$items[] = array(
				'id'          => $board->id,
				'name'        => $board->name,
				'description' => mb_substr( (string) $board->description, 0, 60 ),
				'created'     => $board->created_at,
			);
		}
		WP_CLI\Utils\format_items( $format, $items, array( 'id', 'name', 'description', 'created' ) );
	}

	/**
	 * Create a board.
	 *
	 * ## OPTIONS
	 *
	 * --name=<name>
	 * : Board name.
	 *
	 * [--template=<key>]
	 * : Template key to apply after creation.
	 *
	 * [--description=<text>]
	 * : Board description.
	 */
	public function create( $args, $assoc_args ) {
		$board_id = self::created_id(
			KanbanWP_Board::create(
				array(
					'name'        => $assoc_args['name'],
					'description' => isset( $assoc_args['description'] ) ? $assoc_args['description'] : '',
					'template'    => isset( $assoc_args['template'] ) ? $assoc_args['template'] : 'none',
					'created_by'  => get_current_user_id(),
				)
			)
		);
		if ( ! $board_id ) {
			WP_CLI::error( 'The board could not be created.' );
		}
		WP_CLI::success( sprintf( 'Board created with ID %d.', $board_id ) );
	}

	/**
	 * Delete a board.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Board ID.
	 *
	 * [--yes]
	 * : Skip the confirmation prompt.
	 */
	public function delete( $args, $assoc_args ) {
		$board = self::need_board( $args[0] );
		if ( empty( $assoc_args['yes'] ) ) {
			WP_CLI::confirm( sprintf( 'Delete board "%s" (ID %d) and all its tasks?', $board->name, $board->id ) );
		}
		KanbanWP_Board::delete( (int) $board->id );
		WP_CLI::success( sprintf( 'Board %d deleted.', (int) $board->id ) );
	}

	/**
	 * Duplicate a board.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Board ID to duplicate.
	 *
	 * --name=<name>
	 * : Name for the new board.
	 */
	public function duplicate( $args, $assoc_args ) {
		$board  = self::need_board( $args[0] );
		$result = KanbanWP_Board::duplicate( (int) $board->id, $assoc_args['name'] );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}
		$new_id = self::created_id( $result );
		if ( ! $new_id ) {
			WP_CLI::error( 'The board could not be duplicated.' );
		}
		WP_CLI::success( sprintf( 'Board duplicated with ID %d.', $new_id ) );
	}
}

/**
 * Task management: wp kanbanwp task <command>
 */
class KanbanWP_CLI_Task extends KanbanWP_CLI_Base {

	/**
	 * List tasks on a board.
	 *
	 * ## OPTIONS
	 *
	 * --board=<id>
	 * : Board ID.
	 *
	 * [--stage=<id>]
	 * : Filter by stage ID.
	 *
	 * [--format=<format>]
	 * : Output format. Default: table.
	 *
	 * @subcommand list
	 */
	public function list_( $args, $assoc_args ) {
		$format = isset( $assoc_args['format'] ) ? $assoc_args['format'] : 'table';
		$board  = self::need_board( $assoc_args['board'] );
		$tasks  = KanbanWP_Task::for_board( (int) $board->id );
		$items  = array();
		foreach ( (array) $tasks as $task ) {
			if ( ! empty( $assoc_args['stage'] ) && (int) $task->stage_id !== absint( $assoc_args['stage'] ) ) {
				continue;
			}
			$items[] = array(
				'id'       => $task->id,
				'title'    => $task->title,
				'stage_id' => $task->stage_id,
				'priority' => $task->priority,
				'due_date' => $task->due_date,
			);
		}
		WP_CLI\Utils\format_items( $format, $items, array( 'id', 'title', 'stage_id', 'priority', 'due_date' ) );
	}

	/**
	 * Create a task.
	 *
	 * ## OPTIONS
	 *
	 * --board=<id>
	 * : Board ID.
	 *
	 * --title=<title>
	 * : Task title.
	 *
	 * [--stage=<id>]
	 * : Stage ID. Defaults to the first stage.
	 *
	 * [--priority=<priority>]
	 * : low, normal, high or urgent. Default: normal.
	 *
	 * [--assignee=<id>]
	 * : WordPress user ID to assign.
	 *
	 * [--due=<Y-m-d>]
	 * : Due date.
	 */
	public function create( $args, $assoc_args ) {
		$board    = self::need_board( $assoc_args['board'] );
		$board_id = (int) $board->id;

		$stage_id = ! empty( $assoc_args['stage'] ) ? absint( $assoc_args['stage'] ) : 0;
		if ( ! $stage_id ) {
			$stages   = KanbanWP_Stage::for_board( $board_id );
			$first    = reset( $stages );
			$stage_id = $first ? (int) $first->id : 0;
		}

		$create = array(
			'board_id'   => $board_id,
			'stage_id'   => $stage_id,
			'title'      => $assoc_args['title'],
			'priority'   => isset( $assoc_args['priority'] ) ? $assoc_args['priority'] : 'normal',
			'created_by' => get_current_user_id(),
		);
		if ( ! empty( $assoc_args['assignee'] ) ) {
			// Assignees are stored as an array of IDs (string-cast by the model).
			$create['assignees'] = array( absint( $assoc_args['assignee'] ) );
		}
		if ( ! empty( $assoc_args['due'] ) ) {
			$create['due_date'] = $assoc_args['due'];
		}

		$task_id = self::created_id( KanbanWP_Task::create( $create ) );
		if ( ! $task_id ) {
			WP_CLI::error( 'The task could not be created.' );
		}
		WP_CLI::success( sprintf( 'Task created with ID %d.', $task_id ) );
	}

	/**
	 * Update a task.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Task ID.
	 *
	 * [--title=<title>]
	 * : New title.
	 *
	 * [--priority=<priority>]
	 * : New priority.
	 *
	 * [--due=<Y-m-d>]
	 * : New due date.
	 *
	 * [--stage=<id>]
	 * : Move to a stage.
	 */
	public function update( $args, $assoc_args ) {
		$task   = self::need_task( $args[0] );
		$update = array();
		foreach ( array(
			'title'    => 'title',
			'priority' => 'priority',
			'due'      => 'due_date',
			'stage'    => 'stage_id',
		) as $opt => $field ) {
			if ( isset( $assoc_args[ $opt ] ) ) {
				$update[ $field ] = $assoc_args[ $opt ];
			}
		}
		if ( empty( $update ) ) {
			WP_CLI::error( 'Nothing to update. Pass at least one of --title, --priority, --due, --stage.' );
		}
		$updated = KanbanWP_Task::update( (int) $task->id, $update );
		if ( is_wp_error( $updated ) ) {
			WP_CLI::error( $updated->get_error_message() );
		}
		WP_CLI::success( sprintf( 'Task %d updated.', (int) $task->id ) );
	}

	/**
	 * Move a task to another stage.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Task ID.
	 *
	 * --stage=<id>
	 * : Target stage ID.
	 *
	 * [--position=<n>]
	 * : Position within the stage.
	 */
	public function move( $args, $assoc_args ) {
		$task  = self::need_task( $args[0] );
		$moved = KanbanWP_Task::move(
			(int) $task->id,
			absint( $assoc_args['stage'] ),
			isset( $assoc_args['position'] ) ? absint( $assoc_args['position'] ) : null
		);
		if ( is_wp_error( $moved ) ) {
			WP_CLI::error( $moved->get_error_message() );
		}
		WP_CLI::success( sprintf( 'Task %d moved to stage %d.', (int) $task->id, absint( $assoc_args['stage'] ) ) );
	}

	/**
	 * Delete a task.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Task ID.
	 *
	 * [--yes]
	 * : Skip the confirmation prompt.
	 */
	public function delete( $args, $assoc_args ) {
		$task = self::need_task( $args[0] );
		if ( empty( $assoc_args['yes'] ) ) {
			WP_CLI::confirm( sprintf( 'Delete task "%s" (ID %d)?', $task->title, $task->id ) );
		}
		KanbanWP_Task::delete( (int) $task->id );
		WP_CLI::success( sprintf( 'Task %d deleted.', (int) $task->id ) );
	}
}

/**
 * Importers: wp kanbanwp import <command>
 *
 * Delegates to workstream D's importer classes when they exist.
 */
class KanbanWP_CLI_Import extends KanbanWP_CLI_Base {

	/**
	 * Normalize an importer result to a board ID for reporting.
	 */
	protected static function imported_board_id( $result ) {
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}
		return self::created_id( $result );
	}

	/**
	 * Import a Trello JSON export.
	 *
	 * ## OPTIONS
	 *
	 * --file=<path>
	 * : Path to the Trello .json export file.
	 *
	 * [--board-name=<name>]
	 * : Override the board name.
	 */
	public function trello( $args, $assoc_args ) {
		if ( ! class_exists( 'KanbanWP_Importer_Trello' ) ) {
			WP_CLI::error( 'The Trello importer is not available.' );
		}
		$file = $assoc_args['file'];
		if ( ! is_readable( $file ) ) {
			WP_CLI::error( sprintf( 'File not readable: %s', $file ) );
		}
		$import_args = array( 'from_file' => true );
		if ( ! empty( $assoc_args['board-name'] ) ) {
			$import_args['board_title'] = $assoc_args['board-name'];
		}
		$board_id = self::imported_board_id( KanbanWP_Importer_Trello::import( $file, $import_args ) );
		WP_CLI::success( sprintf( 'Trello import complete. Board ID: %d.', $board_id ) );
	}

	/**
	 * Import a CSV file.
	 *
	 * ## OPTIONS
	 *
	 * --file=<path>
	 * : Path to the CSV file.
	 *
	 * [--board-name=<name>]
	 * : Name for the new board.
	 */
	public function csv( $args, $assoc_args ) {
		if ( ! class_exists( 'KanbanWP_Importer_CSV' ) ) {
			WP_CLI::error( 'The CSV importer is not available.' );
		}
		$file = $assoc_args['file'];
		if ( ! is_readable( $file ) ) {
			WP_CLI::error( sprintf( 'File not readable: %s', $file ) );
		}
		$import_args = array( 'from_file' => true );
		if ( ! empty( $assoc_args['board-name'] ) ) {
			$import_args['board_title'] = $assoc_args['board-name'];
		}
		$board_id = self::imported_board_id( KanbanWP_Importer_CSV::import( $file, $import_args ) );
		WP_CLI::success( sprintf( 'CSV import complete. Board ID: %d.', $board_id ) );
	}

	/**
	 * Import a KanbanWP JSON export.
	 *
	 * ## OPTIONS
	 *
	 * --file=<path>
	 * : Path to the JSON file.
	 *
	 * [--board-name=<name>]
	 * : Override the board name.
	 *
	 * [--restore-users]
	 * : Restore board members, assignees, watchers and comment authors. Only
	 * for an export of this site: the file's roles are given as they are.
	 */
	public function json( $args, $assoc_args ) {
		if ( ! class_exists( 'KanbanWP_Importer_JSON' ) ) {
			WP_CLI::error( 'The JSON importer is not available.' );
		}
		$file = $assoc_args['file'];
		if ( ! is_readable( $file ) ) {
			WP_CLI::error( sprintf( 'File not readable: %s', $file ) );
		}
		$import_args = array(
			'from_file'     => true,
			'restore_users' => ! empty( $assoc_args['restore-users'] ),
		);
		if ( ! empty( $assoc_args['board-name'] ) ) {
			$import_args['board_title'] = $assoc_args['board-name'];
		}
		$board_id = self::imported_board_id( KanbanWP_Importer_JSON::import( $file, $import_args ) );
		WP_CLI::success( sprintf( 'JSON import complete. Board ID: %d.', $board_id ) );
	}

	/**
	 * Import from the legacy Kanban for WordPress plugin data.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Report what would be imported without writing anything.
	 */
	public function legacy( $args, $assoc_args ) {
		if ( ! class_exists( 'KanbanWP_Importer_Legacy' ) ) {
			WP_CLI::error( 'The legacy importer is not available.' );
		}
		$result = KanbanWP_Importer_Legacy::import( null, array( 'dry_run' => ! empty( $assoc_args['dry-run'] ) ) );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}
		// The legacy importer returns array( ..., 'report' => array( tables_found, boards[] ) ).
		if ( is_array( $result ) && isset( $result['report']['boards'] ) && is_array( $result['report']['boards'] ) ) {
			$items = array();
			foreach ( $result['report']['boards'] as $b ) {
				$items[] = array(
					'title'  => isset( $b['title'] ) ? $b['title'] : '',
					'stages' => isset( $b['stages'] ) ? $b['stages'] : 0,
					'tasks'  => isset( $b['tasks'] ) ? $b['tasks'] : 0,
				);
			}
			WP_CLI\Utils\format_items( 'table', $items, array( 'title', 'stages', 'tasks' ) );
		}
		if ( ! empty( $assoc_args['dry-run'] ) ) {
			WP_CLI::success( 'Dry run complete. No data was written.' );
			return;
		}
		WP_CLI::success( 'Legacy import complete.' );
	}
}

/**
 * Exporters: wp kanbanwp export <command>
 */
class KanbanWP_CLI_Export extends KanbanWP_CLI_Base {

	/**
	 * Export a board to JSON, in the same format as the REST export and the
	 * Import / Export screen (re-import it with `wp kanbanwp import json`).
	 *
	 * Internal tasks and comments are included unless --user names a user
	 * who can't see them; saved views are that user's own plus shared ones.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Board ID.
	 *
	 * [--file=<path>]
	 * : Write to a file instead of STDOUT.
	 */
	public function board( $args, $assoc_args ) {
		$board    = self::need_board( $args[0] );
		$board_id = (int) $board->id;
		$user_id  = get_current_user_id();
		// Without --user the operator runs the command, so nothing is hidden.
		$internal = $user_id ? KanbanWP_Capabilities::can_view_internal( $user_id, $board_id ) : true;

		$data = KanbanWP_REST_Import_Export::build_board_export( $board_id, $user_id, $internal );

		if ( is_wp_error( $data ) ) {
			WP_CLI::error( $data->get_error_message() );
		}

		$json = wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		if ( ! empty( $assoc_args['file'] ) ) {
			$written = file_put_contents( $assoc_args['file'], $json ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- WP-CLI writes to a path the operator chose; WP_Filesystem may need credentials there.
			if ( false === $written ) {
				WP_CLI::error( sprintf( 'Could not write to %s.', $assoc_args['file'] ) );
			}
			WP_CLI::success( sprintf( 'Board %d exported to %s.', $board_id, $assoc_args['file'] ) );
		} else {
			WP_CLI::log( $json );
		}
	}
}

/**
 * AI commands: wp kanbanwp ai <command>
 */
class KanbanWP_CLI_AI extends KanbanWP_CLI_Base {

	/**
	 * Show AI token usage.
	 *
	 * ## OPTIONS
	 *
	 * [--user-id=<id>]
	 * : Show usage for a single user. Default: all users.
	 *
	 * [--format=<format>]
	 * : Output format. Default: table.
	 */
	public function usage( $args, $assoc_args ) {
		global $wpdb;
		$table  = KanbanWP_AI::usage_table();
		$format = isset( $assoc_args['format'] ) ? $assoc_args['format'] : 'table';

		if ( ! empty( $assoc_args['user-id'] ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT id, user_id, board_id, feature, provider, model, tokens_in, tokens_out, created_at FROM %i WHERE user_id = %d ORDER BY id DESC LIMIT 100',
					$table,
					absint( $assoc_args['user-id'] )
				),
				ARRAY_A
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
			$rows = $wpdb->get_results(
				$wpdb->prepare( 'SELECT id, user_id, board_id, feature, provider, model, tokens_in, tokens_out, created_at FROM %i ORDER BY id DESC LIMIT 100', $table ),
				ARRAY_A
			);
		}

		$items = array();
		foreach ( (array) $rows as $row ) {
			$user    = get_userdata( absint( $row['user_id'] ) );
			$items[] = array(
				'user'       => $user ? $user->user_login : ( '#' . $row['user_id'] ),
				'board_id'   => $row['board_id'],
				'feature'    => $row['feature'],
				'provider'   => $row['provider'],
				'model'      => $row['model'],
				'tokens_in'  => $row['tokens_in'],
				'tokens_out' => $row['tokens_out'],
				'date'       => $row['created_at'],
			);
		}
		WP_CLI\Utils\format_items(
			$format,
			$items,
			array( 'user', 'board_id', 'feature', 'provider', 'model', 'tokens_in', 'tokens_out', 'date' )
		);

		$cap = absint( kanbanwp_get_setting( 'ai_monthly_token_cap', 0 ) );
		WP_CLI::log( $cap > 0 ? sprintf( 'Monthly cap: %d tokens.', $cap ) : 'Monthly cap: unlimited.' );
	}
}

WP_CLI::add_command( 'kanbanwp board', 'KanbanWP_CLI_Board' );
WP_CLI::add_command( 'kanbanwp task', 'KanbanWP_CLI_Task' );
WP_CLI::add_command( 'kanbanwp import', 'KanbanWP_CLI_Import' );
WP_CLI::add_command( 'kanbanwp export', 'KanbanWP_CLI_Export' );
WP_CLI::add_command( 'kanbanwp ai', 'KanbanWP_CLI_AI' );
