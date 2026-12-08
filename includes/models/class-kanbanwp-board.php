<?php
/**
 * Board model.
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * CRUD and helpers for kanban boards.
 */
class KanbanWP_Board {

	/**
	 * Create a board.
	 *
	 * Applies the requested template (default from settings) unless the
	 * template is 'none'.
	 *
	 * @param array $data Board fields.
	 * @return int|WP_Error New board ID or WP_Error.
	 */
	public static function create( $data ) {
		global $wpdb;

		$name = isset( $data['name'] ) ? sanitize_text_field( $data['name'] ) : '';
		if ( '' === $name ) {
			return new WP_Error( 'kanbanwp_board_no_name', __( 'Board name is required.', 'kanbanwp' ) );
		}

		$slug = isset( $data['slug'] ) && '' !== $data['slug']
			? sanitize_title( $data['slug'] )
			: sanitize_title( $name );
		$slug = self::unique_slug( $slug );

		$template = isset( $data['template'] ) ? sanitize_key( $data['template'] ) : '';
		if ( '' === $template ) {
			$template = sanitize_key( kanbanwp_get_setting( 'general.default_board_template', 'blank' ) );
		}

		$settings = isset( $data['settings'] ) && is_array( $data['settings'] )
			? KanbanWP_DB::maybe_json_encode( $data['settings'] )
			: KanbanWP_DB::maybe_json_encode( array() );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table.
		$inserted = $wpdb->insert(
			KanbanWP_DB::table( 'boards' ),
			array(
				'name'        => $name,
				'slug'        => $slug,
				'description' => isset( $data['description'] ) ? wp_kses_post( $data['description'] ) : '',
				'template'    => $template,
				'settings'    => $settings,
				'archived'    => 0,
				'folder'      => isset( $data['folder'] ) ? sanitize_text_field( $data['folder'] ) : '',
				'favorite'    => isset( $data['favorite'] ) ? (int) (bool) $data['favorite'] : 0,
				'created_by'  => isset( $data['created_by'] ) ? absint( $data['created_by'] ) : get_current_user_id(),
				'created_at'  => KanbanWP_DB::now(),
				'updated_at'  => KanbanWP_DB::now(),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%d', '%s', '%s' )
		);

		if ( false === $inserted ) {
			return new WP_Error( 'kanbanwp_board_create_failed', __( 'Could not create the board.', 'kanbanwp' ) );
		}

		$board_id = (int) $wpdb->insert_id;

		if ( 'none' !== $template ) {
			self::apply_template( $board_id, $template );
		}

		// The creator becomes a board admin, so every board has someone who can
		// open "Manage members". This covers the admin form, duplicates, CLI,
		// AI and importers, not only the REST create route.
		$creator = isset( $data['created_by'] ) ? absint( $data['created_by'] ) : get_current_user_id();
		if ( $creator && class_exists( 'KanbanWP_Member' ) ) {
			KanbanWP_Member::add( $board_id, $creator, 'admin' );
		}

		/**
		 * Fires once after a board is created, from every create path
		 * (REST, admin form, duplicate, importers, AI, CLI).
		 *
		 * @param int $board_id New board ID.
		 */
		do_action( 'kanbanwp_board_created', $board_id );

		return $board_id;
	}

	/**
	 * Get a board by ID.
	 *
	 * @param int $id Board ID.
	 * @return stdClass|null Board row with decoded settings, or null.
	 */
	public static function get( $id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d',
				KanbanWP_DB::table( 'boards' ),
				absint( $id )
			)
		);

		return self::decode_row( $row );
	}

	/**
	 * Get a board by slug.
	 *
	 * @param string $slug Board slug.
	 * @return stdClass|null
	 */
	public static function get_by_slug( $slug ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE slug = %s',
				KanbanWP_DB::table( 'boards' ),
				sanitize_title( $slug )
			)
		);

		return self::decode_row( $row );
	}

	/**
	 * Update a board.
	 *
	 * @param int   $id   Board ID.
	 * @param array $data Fields to update.
	 * @return bool|WP_Error
	 */
	public static function update( $id, $data ) {
		global $wpdb;

		$id = absint( $id );
		if ( ! self::get( $id ) ) {
			return new WP_Error( 'kanbanwp_board_not_found', __( 'Board not found.', 'kanbanwp' ) );
		}

		$fields  = array();
		$formats = array();

		if ( isset( $data['name'] ) ) {
			$fields['name'] = sanitize_text_field( $data['name'] );
			$formats[]      = '%s';
		}
		if ( isset( $data['slug'] ) ) {
			$fields['slug'] = self::unique_slug( sanitize_title( $data['slug'] ), $id );
			$formats[]      = '%s';
		}
		if ( isset( $data['description'] ) ) {
			$fields['description'] = wp_kses_post( (string) $data['description'] );
			$formats[]             = '%s';
		}
		if ( isset( $data['settings'] ) && is_array( $data['settings'] ) ) {
			$fields['settings'] = KanbanWP_DB::maybe_json_encode( $data['settings'] );
			$formats[]          = '%s';
		}
		if ( isset( $data['archived'] ) ) {
			$fields['archived'] = (int) (bool) $data['archived'];
			$formats[]          = '%d';
		}
		if ( isset( $data['folder'] ) ) {
			$fields['folder'] = sanitize_text_field( $data['folder'] );
			$formats[]        = '%s';
		}
		if ( isset( $data['favorite'] ) ) {
			$fields['favorite'] = (int) (bool) $data['favorite'];
			$formats[]          = '%d';
		}

		if ( empty( $fields ) ) {
			return true;
		}

		$fields['updated_at'] = KanbanWP_DB::now();
		$formats[]            = '%s';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$updated = $wpdb->update(
			KanbanWP_DB::table( 'boards' ),
			$fields,
			array( 'id' => $id ),
			$formats,
			array( '%d' )
		);

		return false !== $updated;
	}

	/**
	 * Delete a board and all of its data (stages, tasks, comments, activity,
	 * members, labels, views, webhooks).
	 *
	 * @param int $id Board ID.
	 * @return bool
	 */
	public static function delete( $id ) {
		global $wpdb;

		$id = absint( $id );
		if ( ! self::get( $id ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$task_ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE board_id = %d',
				KanbanWP_DB::table( 'tasks' ),
				$id
			)
		);
		foreach ( $task_ids as $task_id ) {
			// Task::delete() also clears the assignee map and post links.
			KanbanWP_Task::delete( (int) $task_id );
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom tables.
		$wpdb->delete( KanbanWP_DB::table( 'stages' ), array( 'board_id' => $id ), array( '%d' ) );
		$wpdb->delete( KanbanWP_DB::table( 'labels' ), array( 'board_id' => $id ), array( '%d' ) );
		$wpdb->delete( KanbanWP_DB::table( 'board_members' ), array( 'board_id' => $id ), array( '%d' ) );
		$wpdb->delete( KanbanWP_DB::table( 'views' ), array( 'board_id' => $id ), array( '%d' ) );
		$wpdb->delete( KanbanWP_DB::table( 'webhooks' ), array( 'board_id' => $id ), array( '%d' ) );
		$wpdb->delete( KanbanWP_DB::table( 'activity' ), array( 'board_id' => $id ), array( '%d' ) );
		$wpdb->delete( KanbanWP_DB::table( 'boards' ), array( 'id' => $id ), array( '%d' ) );
		// phpcs:enable
		KanbanWP_Capabilities::forget_board( $id );

		return true;
	}

	/**
	 * List boards.
	 *
	 * Args: archived (0|1|'all', default 0), search, folder, favorite (0|1),
	 * orderby (name|created_at|updated_at|favorite), order (ASC|DESC),
	 * limit, offset.
	 *
	 * @param array $args Query args.
	 * @return array
	 */
	public static function all( $args = array() ) {
		global $wpdb;

		$args = wp_parse_args(
			$args,
			array(
				'archived' => 0,
				'search'   => '',
				'folder'   => '',
				'favorite' => null,
				'orderby'  => 'updated_at',
				'order'    => 'DESC',
				'limit'    => 100,
				'offset'   => 0,
			)
		);

		$orderby_whitelist = array( 'name', 'created_at', 'updated_at', 'favorite' );
		$orderby           = in_array( $args['orderby'], $orderby_whitelist, true ) ? $args['orderby'] : 'updated_at';
		$limit             = (int) $args['limit'];

		// Fixed queries: each filter is "( flag = 1 OR column = value )" or
		// "( %s = '' OR ... )", so an unused filter matches every row. The
		// folder filter is switched on from the raw argument, so a folder name
		// that sanitizes to '' still filters.
		$search     = '' !== $args['search'] ? '%' . $wpdb->esc_like( $args['search'] ) . '%' : '';
		$use_folder = '' !== (string) $args['folder'] ? 1 : 0;
		$folder     = $use_folder ? sanitize_text_field( $args['folder'] ) : '';
		$values     = array(
			KanbanWP_DB::table( 'boards' ),
			'all' === $args['archived'] ? 1 : 0,
			(int) (bool) $args['archived'],
			$search,
			$search,
			$search,
			$use_folder,
			$folder,
			null === $args['favorite'] ? 1 : 0,
			(int) (bool) $args['favorite'],
			$orderby,
			// No limit: every row from the first, as before (the offset only pages a limited list).
			$limit > 0 ? $limit : PHP_INT_MAX,
			$limit > 0 ? max( 0, (int) $args['offset'] ) : 0,
		);

		if ( 'ASC' === strtoupper( (string) $args['order'] ) ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Custom table. Fixed query; one value per placeholder in $values.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM %i
					WHERE ( %d = 1 OR archived = %d )
						AND ( %s = '' OR name LIKE %s OR description LIKE %s )
						AND ( %d = 0 OR folder = %s )
						AND ( %d = 1 OR favorite = %d )
					ORDER BY %i ASC, id ASC
					LIMIT %d OFFSET %d",
					...$values
				)
			);
			// phpcs:enable
		} else {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Custom table. Fixed query; one value per placeholder in $values.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM %i
					WHERE ( %d = 1 OR archived = %d )
						AND ( %s = '' OR name LIKE %s OR description LIKE %s )
						AND ( %d = 0 OR folder = %s )
						AND ( %d = 1 OR favorite = %d )
					ORDER BY %i DESC, id DESC
					LIMIT %d OFFSET %d",
					...$values
				)
			);
			// phpcs:enable
		}

		$boards = array();
		foreach ( (array) $rows as $row ) {
			$boards[] = self::decode_row( $row );
		}
		return $boards;
	}

	/**
	 * Count non-archived tasks on a board.
	 *
	 * @param int  $id Board ID.
	 * @param bool $include_internal Whether to count internal tasks.
	 * @return int
	 */
	public static function count_tasks( $id, $include_internal = true ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE board_id = %d AND archived = 0 AND ( %d = 1 OR internal = 0 )',
				KanbanWP_DB::table( 'tasks' ),
				absint( $id ),
				$include_internal ? 1 : 0
			)
		);
	}

	/**
	 * Available board templates with stage definitions and label seeds.
	 *
	 * @return array
	 */
	public static function templates() {
		return array(
			'editorial' => array(
				'label'  => __( 'Editorial', 'kanbanwp' ),
				'stages' => array(
					array(
						'name'  => __( 'Ideas', 'kanbanwp' ),
						'color' => '#8e44ad',
					),
					array(
						'name'  => __( 'Drafting', 'kanbanwp' ),
						'color' => '#3498db',
					),
					array(
						'name'  => __( 'In Review', 'kanbanwp' ),
						'color' => '#f39c12',
					),
					array(
						'name'  => __( 'Scheduled', 'kanbanwp' ),
						'color' => '#16a085',
					),
					array(
						'name'  => __( 'Published', 'kanbanwp' ),
						'color' => '#27ae60',
					),
				),
				'labels' => array(
					array(
						'name'  => __( 'Article', 'kanbanwp' ),
						'color' => '#3498db',
					),
					array(
						'name'  => __( 'Video', 'kanbanwp' ),
						'color' => '#c0392b',
					),
					array(
						'name'  => __( 'Newsletter', 'kanbanwp' ),
						'color' => '#f39c12',
					),
				),
			),
			'client'    => array(
				'label'  => __( 'Client', 'kanbanwp' ),
				'stages' => array(
					array(
						'name'  => __( 'Backlog', 'kanbanwp' ),
						'color' => '#95a5a6',
					),
					array(
						'name'  => __( 'In Progress', 'kanbanwp' ),
						'color' => '#3498db',
					),
					array(
						'name'  => __( 'In Review', 'kanbanwp' ),
						'color' => '#f39c12',
					),
					array(
						'name'  => __( 'Approved', 'kanbanwp' ),
						'color' => '#16a085',
					),
					array(
						'name'  => __( 'Done', 'kanbanwp' ),
						'color' => '#27ae60',
					),
				),
				'labels' => array(
					array(
						'name'  => __( 'Feedback', 'kanbanwp' ),
						'color' => '#f39c12',
					),
					array(
						'name'  => __( 'Revision', 'kanbanwp' ),
						'color' => '#c0392b',
					),
					array(
						'name'  => __( 'Approved', 'kanbanwp' ),
						'color' => '#27ae60',
					),
				),
			),
			'sales'     => array(
				'label'  => __( 'Sales', 'kanbanwp' ),
				'stages' => array(
					array(
						'name'  => __( 'Lead', 'kanbanwp' ),
						'color' => '#95a5a6',
					),
					array(
						'name'  => __( 'Contacted', 'kanbanwp' ),
						'color' => '#3498db',
					),
					array(
						'name'  => __( 'Proposal', 'kanbanwp' ),
						'color' => '#8e44ad',
					),
					array(
						'name'  => __( 'Negotiation', 'kanbanwp' ),
						'color' => '#f39c12',
					),
					array(
						'name'  => __( 'Won', 'kanbanwp' ),
						'color' => '#27ae60',
					),
					array(
						'name'  => __( 'Lost', 'kanbanwp' ),
						'color' => '#c0392b',
					),
				),
				'labels' => array(
					array(
						'name'  => __( 'Hot', 'kanbanwp' ),
						'color' => '#c0392b',
					),
					array(
						'name'  => __( 'Warm', 'kanbanwp' ),
						'color' => '#f39c12',
					),
					array(
						'name'  => __( 'Cold', 'kanbanwp' ),
						'color' => '#3498db',
					),
				),
			),
			'bugs'      => array(
				'label'  => __( 'Bugs', 'kanbanwp' ),
				'stages' => array(
					array(
						'name'  => __( 'New', 'kanbanwp' ),
						'color' => '#c0392b',
					),
					array(
						'name'  => __( 'Triaged', 'kanbanwp' ),
						'color' => '#f39c12',
					),
					array(
						'name'  => __( 'In Progress', 'kanbanwp' ),
						'color' => '#3498db',
					),
					array(
						'name'  => __( 'In QA', 'kanbanwp' ),
						'color' => '#8e44ad',
					),
					array(
						'name'  => __( 'Resolved', 'kanbanwp' ),
						'color' => '#27ae60',
					),
				),
				'labels' => array(
					array(
						'name'  => __( 'Critical', 'kanbanwp' ),
						'color' => '#c0392b',
					),
					array(
						'name'  => __( 'Minor', 'kanbanwp' ),
						'color' => '#95a5a6',
					),
					array(
						'name'  => __( 'Enhancement', 'kanbanwp' ),
						'color' => '#3498db',
					),
				),
			),
			'blank'     => array(
				'label'  => __( 'Blank', 'kanbanwp' ),
				'stages' => array(
					array(
						'name'  => __( 'To Do', 'kanbanwp' ),
						'color' => '#95a5a6',
					),
					array(
						'name'  => __( 'Doing', 'kanbanwp' ),
						'color' => '#3498db',
					),
					array(
						'name'  => __( 'Done', 'kanbanwp' ),
						'color' => '#27ae60',
					),
				),
				'labels' => array(
					array(
						'name'  => __( 'High Priority', 'kanbanwp' ),
						'color' => '#c0392b',
					),
					array(
						'name'  => __( 'Low Priority', 'kanbanwp' ),
						'color' => '#95a5a6',
					),
				),
			),
		);
	}

	/**
	 * Build stages and labels on a board from a template.
	 *
	 * @param int    $board_id Board ID.
	 * @param string $key      Template key.
	 * @return bool
	 */
	public static function apply_template( $board_id, $key ) {
		$templates = self::templates();
		$key       = sanitize_key( $key );

		if ( ! isset( $templates[ $key ] ) ) {
			return false;
		}

		$position = 0;
		foreach ( $templates[ $key ]['stages'] as $stage ) {
			KanbanWP_Stage::create(
				array(
					'board_id'  => $board_id,
					'name'      => $stage['name'],
					'position'  => $position,
					'wip_limit' => (int) kanbanwp_get_setting( 'general.default_wip_limit', 0 ),
					'color'     => $stage['color'],
				)
			);
			++$position;
		}

		foreach ( $templates[ $key ]['labels'] as $label ) {
			KanbanWP_Label::create(
				array(
					'board_id' => $board_id,
					'name'     => $label['name'],
					'color'    => $label['color'],
				)
			);
		}

		return true;
	}

	/**
	 * Duplicate a board with its stages, labels and tasks (including subtasks).
	 *
	 * @param int    $id       Source board ID.
	 * @param string $new_name Name for the copy. Defaults to "Name (copy)".
	 * @return int|WP_Error New board ID or WP_Error.
	 */
	public static function duplicate( $id, $new_name = '' ) {
		$board = self::get( $id );
		if ( ! $board ) {
			return new WP_Error( 'kanbanwp_board_not_found', __( 'Board not found.', 'kanbanwp' ) );
		}

		if ( '' === $new_name ) {
			/* translators: %s: name of the board being copied. */
			$new_name = sprintf( __( '%s (copy)', 'kanbanwp' ), $board->name );
		}

		// The copy never inherits the public share link. Stage IDs in
		// stage_post_sync are remapped once the stages exist.
		$settings = is_array( $board->settings ) ? $board->settings : array();
		unset( $settings['public_token'] );
		$post_sync = isset( $settings['stage_post_sync'] ) && is_array( $settings['stage_post_sync'] ) ? $settings['stage_post_sync'] : array();
		unset( $settings['stage_post_sync'] );

		$new_id = self::create(
			array(
				'name'        => $new_name,
				'description' => $board->description,
				'template'    => 'none',
				'settings'    => $settings,
				'folder'      => $board->folder,
			)
		);
		if ( is_wp_error( $new_id ) ) {
			return $new_id;
		}

		// Labels (remap old ID => new ID).
		$label_map = array();
		foreach ( KanbanWP_Label::for_board( $id ) as $label ) {
			$new_label_id = KanbanWP_Label::create(
				array(
					'board_id' => $new_id,
					'name'     => $label->name,
					'color'    => $label->color,
				)
			);
			if ( ! is_wp_error( $new_label_id ) ) {
				$label_map[ (int) $label->id ] = (int) $new_label_id;
			}
		}

		// Stages (remap old ID => new ID).
		$stage_map = array();
		foreach ( KanbanWP_Stage::for_board( $id ) as $stage ) {
			$automation = is_array( $stage->automation ) ? $stage->automation : array();
			if ( isset( $automation['on_enter']['add_labels'] ) && is_array( $automation['on_enter']['add_labels'] ) ) {
				$new_labels = array();
				foreach ( $automation['on_enter']['add_labels'] as $old_label_id ) {
					if ( is_scalar( $old_label_id ) && isset( $label_map[ (int) $old_label_id ] ) ) {
						$new_labels[] = $label_map[ (int) $old_label_id ];
					}
				}
				$automation['on_enter']['add_labels'] = $new_labels;
			}
			$new_stage_id = KanbanWP_Stage::create(
				array(
					'board_id'   => $new_id,
					'name'       => $stage->name,
					'position'   => (int) $stage->position,
					'wip_limit'  => (int) $stage->wip_limit,
					'color'      => $stage->color,
					'automation' => $automation,
				)
			);
			if ( ! is_wp_error( $new_stage_id ) ) {
				$stage_map[ (int) $stage->id ] = (int) $new_stage_id;
			}
		}

		if ( $post_sync ) {
			$new_sync = array();
			foreach ( $post_sync as $old_stage_id => $status ) {
				if ( isset( $stage_map[ (int) $old_stage_id ] ) ) {
					$new_sync[ $stage_map[ (int) $old_stage_id ] ] = $status;
				}
			}
			if ( $new_sync ) {
				$settings['stage_post_sync'] = $new_sync;
				self::update( $new_id, array( 'settings' => $settings ) );
			}
		}

		// Tasks, parents first so subtask parent IDs can be remapped.
		$task_map = array();
		$tasks    = KanbanWP_Task::for_board(
			$id,
			array(
				'archived' => 'all',
				'limit'    => 0,
				'orderby'  => 'position',
				'order'    => 'ASC',
			)
		);
		usort(
			$tasks,
			function ( $a, $b ) {
				return (int) $a->parent_id - (int) $b->parent_id;
			}
		);

		foreach ( $tasks as $task ) {
			$labels = array();
			if ( is_array( $task->labels ) ) {
				foreach ( $task->labels as $label_id ) {
					$label_id = (int) $label_id;
					if ( isset( $label_map[ $label_id ] ) ) {
						$labels[] = (string) $label_map[ $label_id ];
					}
				}
			}

			$new_task_id = KanbanWP_Task::create(
				array(
					'board_id'       => $new_id,
					'stage_id'       => isset( $stage_map[ (int) $task->stage_id ] ) ? $stage_map[ (int) $task->stage_id ] : 0,
					'parent_id'      => isset( $task_map[ (int) $task->parent_id ] ) ? $task_map[ (int) $task->parent_id ] : 0,
					'title'          => $task->title,
					'description'    => $task->description,
					'priority'       => $task->priority,
					'position'       => (int) $task->position,
					'swimlane'       => $task->swimlane,
					'assignees'      => is_array( $task->assignees ) ? $task->assignees : array(),
					'start_date'     => $task->start_date,
					'due_date'       => $task->due_date,
					'labels'         => $labels,
					'checklist'      => is_array( $task->checklist ) ? $task->checklist : array(),
					'attachments'    => is_array( $task->attachments ) ? $task->attachments : array(),
					'custom_fields'  => is_array( $task->custom_fields ) ? $task->custom_fields : array(),
					'cover_image_id' => (int) $task->cover_image_id,
					'recurring'      => is_array( $task->recurring ) ? $task->recurring : array(),
					'watchers'       => is_array( $task->watchers ) ? $task->watchers : array(),
					'internal'       => (int) $task->internal,
					'archived'       => (int) $task->archived,
				)
			);
			if ( ! is_wp_error( $new_task_id ) ) {
				$task_map[ (int) $task->id ] = (int) $new_task_id;
			}
		}

		// Second pass: point parents and dependencies at the copied tasks.
		// Links to the original board's posts are not copied.
		foreach ( $tasks as $task ) {
			if ( ! isset( $task_map[ (int) $task->id ] ) ) {
				continue;
			}
			$update = array();
			if ( (int) $task->parent_id ) {
				$update['parent_id'] = isset( $task_map[ (int) $task->parent_id ] ) ? $task_map[ (int) $task->parent_id ] : 0;
			}
			if ( is_array( $task->dependencies ) && $task->dependencies ) {
				$deps = array();
				foreach ( $task->dependencies as $dep_id ) {
					if ( is_scalar( $dep_id ) && isset( $task_map[ (int) $dep_id ] ) ) {
						$deps[] = $task_map[ (int) $dep_id ];
					}
				}
				$update['dependencies'] = $deps;
			}
			if ( $update ) {
				KanbanWP_Task::update( $task_map[ (int) $task->id ], $update );
			}
		}

		return $new_id;
	}

	/**
	 * Make a slug unique across boards.
	 *
	 * @param string $slug       Desired slug.
	 * @param int    $exclude_id Board ID to exclude from the check.
	 * @return string
	 */
	protected static function unique_slug( $slug, $exclude_id = 0 ) {
		global $wpdb;

		if ( '' === $slug ) {
			$slug = 'board';
		}

		$base    = $slug;
		$counter = 2;
		while ( true ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
			$exists = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT id FROM %i WHERE slug = %s AND id != %d',
					KanbanWP_DB::table( 'boards' ),
					$slug,
					absint( $exclude_id )
				)
			);
			if ( ! $exists ) {
				return $slug;
			}
			$slug = $base . '-' . $counter;
			++$counter;
		}
	}

	/**
	 * Decode JSON fields on a board row.
	 *
	 * @param stdClass|null $row Board row.
	 * @return stdClass|null
	 */
	protected static function decode_row( $row ) {
		if ( ! $row ) {
			return null;
		}
		$row->settings = KanbanWP_DB::maybe_json_decode( $row->settings );
		if ( ! is_array( $row->settings ) ) {
			$row->settings = array();
		}
		return $row;
	}
}
