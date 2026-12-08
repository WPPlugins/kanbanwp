<?php
/**
 * KanbanWP — Native JSON importer.
 *
 * Imports our own export format (produced by
 * KanbanWP_REST_Import_Export::export_board()):
 *
 *   {
 *     "version": "1.0.0",
 *     "exported_at": "2026-10-12 10:00:00",
 *     "board":  { "name": "...", ... },
 *     "stages": [ { "name": "...", "position": 0, ... } ],
 *     "tasks":  [ { "title": "...", "stage_id": 5, "comments": [ ... ], ... } ],
 *     "labels": [ ... ], "members": [ ... ], "views": [ ... ]
 *   }
 *
 * Old stage/task/label IDs are remapped to the newly created records.
 * User IDs (members, assignees, watchers, comment authors, view owners) are
 * kept only when the export's "site" matches this site's home URL: on
 * another site the same ID is a different person. Exports from other sites,
 * or older exports without "site", are imported without them.
 * Members are re-added via KanbanWP_Member::add() when the user still exists.
 * Views are restored via KanbanWP_View::create() best-effort.
 *
 * Usage: KanbanWP_Importer_JSON::import( $json_string_or_array, $args )
 * (pass a file path only together with $args['from_file'] = true)
 * $args: board_title (string, overrides the exported name).
 *
 * Returns array( 'board_id' => int, 'imported' => array( 'stages' => n,
 * 'tasks' => n, 'comments' => n, 'labels' => n ), 'report' => array(...) )
 * or WP_Error.
 *
 * Conventions (verified against workstream A): models return OBJECTS and
 * create() returns int|WP_Error; boards/stages/labels use the 'name' field.
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class KanbanWP_Importer_JSON {

	/**
	 * Detect whether data looks like a KanbanWP export.
	 *
	 * @param mixed $data Decoded array or raw JSON string.
	 * @return bool
	 */
	public static function detect( $data ) {
		if ( is_string( $data ) ) {
			$data = json_decode( $data, true );
		}
		return is_array( $data )
			&& isset( $data['board'] )
			&& isset( $data['stages'] ) && is_array( $data['stages'] )
			&& isset( $data['tasks'] ) && is_array( $data['tasks'] );
	}

	/**
	 * Import a KanbanWP JSON export.
	 *
	 * @param string|array $file_or_data JSON string, decoded array, or a file
	 *                                   path when $args['from_file'] is true.
	 * @param array        $args         {board_title:string, from_file:bool,
	 *                                   restore_users:bool}. Members,
	 *                                   assignees, watchers and comment
	 *                                   authors are restored only with
	 *                                   restore_users, and only from an
	 *                                   export of this site.
	 * @return array|WP_Error
	 */
	public static function import( $file_or_data, $args = array() ) {
		$data = self::normalize( $file_or_data, ! empty( $args['from_file'] ) );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$validation = self::validate( $data );
		if ( is_wp_error( $validation ) ) {
			return $validation;
		}

		$board_data  = (array) $data['board'];
		$board_title = isset( $args['board_title'] ) && is_scalar( $args['board_title'] ) ? sanitize_text_field( (string) $args['board_title'] ) : '';
		if ( '' === $board_title ) {
			$board_title = sanitize_text_field( self::str_field( $board_data, 'name' ) );
		}
		if ( '' === $board_title ) {
			$board_title = __( 'Imported board', 'kanbanwp' );
		}
		$created = KanbanWP_Board::create(
			array(
				'name'        => $board_title,
				'description' => sanitize_textarea_field( self::str_field( $board_data, 'description' ) ),
				'template'    => 'none',
			)
		);
		if ( is_wp_error( $created ) || ! $created ) {
			return new WP_Error( 'kanbanwp_import_board_failed', __( 'Could not create the board.', 'kanbanwp' ) );
		}
		$board_id = (int) $created;

		// User IDs only mean the same person on the site that made the export.
		// The file's own "site" value proves nothing (anyone can write it), so
		// users are restored only when the importing admin asks for it.
		$restore   = ! empty( $args['restore_users'] );
		$this_site = self::is_same_site( isset( $data['site'] ) ? $data['site'] : null );
		$same_site = $restore && $this_site;

		// Stages with ID remapping (keys are the old IDs as strings).
		$stage_map  = array();
		$num_stages = 0;
		$stages     = array();
		foreach ( (array) $data['stages'] as $old_stage ) {
			if ( is_array( $old_stage ) ) {
				$stages[] = $old_stage;
			}
		}
		usort(
			$stages,
			function ( $a, $b ) {
				$pa = isset( $a['position'] ) && is_scalar( $a['position'] ) ? (int) $a['position'] : 0;
				$pb = isset( $b['position'] ) && is_scalar( $b['position'] ) ? (int) $b['position'] : 0;
				if ( $pa === $pb ) {
					return 0;
				}
				return $pa < $pb ? -1 : 1;
			}
		);
		foreach ( $stages as $old_stage ) {
			$name  = self::str_field( $old_stage, 'name' );
			$color = sanitize_hex_color( self::str_field( $old_stage, 'color' ) );
			$sres  = KanbanWP_Stage::create(
				array(
					'board_id'  => $board_id,
					'name'      => '' !== $name ? sanitize_text_field( $name ) : __( 'Untitled stage', 'kanbanwp' ),
					'position'  => isset( $old_stage['position'] ) && is_scalar( $old_stage['position'] ) ? (int) $old_stage['position'] : $num_stages,
					'color'     => $color ? $color : '',
					'wip_limit' => isset( $old_stage['wip_limit'] ) && is_scalar( $old_stage['wip_limit'] ) ? absint( $old_stage['wip_limit'] ) : 0,
				)
			);
			if ( is_wp_error( $sres ) || ! $sres ) {
				continue;
			}
			$old_id = self::id_key( isset( $old_stage['id'] ) ? $old_stage['id'] : null );
			if ( null !== $old_id ) {
				$stage_map[ $old_id ] = (int) $sres;
			}
			++$num_stages;
		}
		if ( ! $stage_map ) {
			KanbanWP_Board::delete( $board_id );
			return new WP_Error( 'kanbanwp_import_no_stages', __( 'No stages could be imported.', 'kanbanwp' ) );
		}

		// Labels with ID remapping.
		$label_map  = array();
		$num_labels = 0;
		foreach ( (array) ( isset( $data['labels'] ) ? $data['labels'] : array() ) as $old_label ) {
			if ( ! is_array( $old_label ) ) {
				continue;
			}
			$name  = self::str_field( $old_label, 'name' );
			$color = sanitize_hex_color( self::str_field( $old_label, 'color' ) );
			$lid   = self::ensure_label(
				$board_id,
				'' !== $name ? sanitize_text_field( $name ) : __( 'Label', 'kanbanwp' ),
				$color ? $color : ''
			);
			if ( $lid ) {
				$old_id = self::id_key( isset( $old_label['id'] ) ? $old_label['id'] : null );
				if ( null !== $old_id ) {
					$label_map[ $old_id ] = $lid;
				}
				++$num_labels;
			}
		}

		// Tasks with comments. Parent and dependency IDs are remapped in a
		// second pass, once every task has its new ID.
		$num_tasks    = 0;
		$num_comments = 0;
		$skipped      = 0;
		$task_map     = array();
		$links        = array();
		foreach ( (array) $data['tasks'] as $old_task ) {
			if ( ! is_array( $old_task ) ) {
				++$skipped;
				continue;
			}
			$old_sid = self::id_key( isset( $old_task['stage_id'] ) ? $old_task['stage_id'] : null );
			if ( null === $old_sid || ! isset( $stage_map[ $old_sid ] ) ) {
				++$skipped;
				continue;
			}
			$stage_id = $stage_map[ $old_sid ];

			$priority = sanitize_key( self::str_field( $old_task, 'priority', 'normal' ) );
			if ( ! in_array( $priority, array( 'low', 'normal', 'high', 'urgent' ), true ) ) {
				$priority = 'normal';
			}

			$title     = self::str_field( $old_task, 'title' );
			$task_args = array(
				'board_id'    => $board_id,
				'stage_id'    => $stage_id,
				'title'       => '' !== $title ? sanitize_text_field( $title ) : __( 'Untitled task', 'kanbanwp' ),
				'description' => wp_kses_post( self::str_field( $old_task, 'description' ) ),
				'priority'    => $priority,
				'position'    => isset( $old_task['position'] ) && is_scalar( $old_task['position'] ) ? (int) $old_task['position'] : 0,
				'swimlane'    => sanitize_text_field( self::str_field( $old_task, 'swimlane' ) ),
				'internal'    => ! empty( $old_task['internal'] ) ? 1 : 0,
				'archived'    => ! empty( $old_task['archived'] ) ? 1 : 0,
			);
			foreach ( array( 'due_date', 'start_date' ) as $date_key ) {
				$raw_date = self::str_field( $old_task, $date_key );
				if ( '' !== $raw_date ) {
					$ts = strtotime( $raw_date );
					if ( $ts ) {
						// Task date columns are DATE (Y-m-d).
						$task_args[ $date_key ] = gmdate( 'Y-m-d', $ts );
					}
				}
			}
			// Same checks as the REST API: attachments must be media the
			// importing user can read, with URLs from the media library.
			if ( isset( $old_task['checklist'] ) && is_array( $old_task['checklist'] ) ) {
				$task_args['checklist'] = KanbanWP_REST_Tasks::clean_checklist( $old_task['checklist'] );
			}
			if ( isset( $old_task['custom_fields'] ) && is_array( $old_task['custom_fields'] ) ) {
				$task_args['custom_fields'] = KanbanWP_REST_Tasks::clean_custom_fields( $old_task['custom_fields'] );
			}
			if ( isset( $old_task['attachments'] ) && is_array( $old_task['attachments'] ) ) {
				$task_args['attachments'] = KanbanWP_REST_Tasks::clean_attachments( $old_task['attachments'] );
			}
			// Remap label IDs (stored as string IDs by the model).
			$label_ids = array();
			foreach ( (array) ( isset( $old_task['labels'] ) ? $old_task['labels'] : array() ) as $old_lid ) {
				$old_lid = self::id_key( $old_lid );
				if ( null !== $old_lid && isset( $label_map[ $old_lid ] ) ) {
					$label_ids[] = (string) $label_map[ $old_lid ];
				}
			}
			if ( $label_ids ) {
				$task_args['labels'] = array_values( array_unique( $label_ids ) );
			}
			// Remap assignees and watchers to existing users only (same site only).
			foreach ( $same_site ? array( 'assignees', 'watchers' ) : array() as $user_key ) {
				$user_ids = array();
				foreach ( (array) ( isset( $old_task[ $user_key ] ) ? $old_task[ $user_key ] : array() ) as $uid ) {
					if ( is_scalar( $uid ) && (int) $uid > 0 && get_userdata( (int) $uid ) ) {
						$user_ids[] = (string) (int) $uid;
					}
				}
				if ( $user_ids ) {
					$task_args[ $user_key ] = array_values( array_unique( $user_ids ) );
				}
			}

			$tres = KanbanWP_Task::create( $task_args );
			if ( is_wp_error( $tres ) || ! $tres ) {
				++$skipped;
				continue;
			}
			$task_id = (int) $tres;
			++$num_tasks;

			$old_task_id = self::id_key( isset( $old_task['id'] ) ? $old_task['id'] : null );
			if ( null !== $old_task_id ) {
				$task_map[ $old_task_id ] = $task_id;
			}
			$links[ $task_id ] = array(
				'parent_id'    => self::id_key( isset( $old_task['parent_id'] ) ? $old_task['parent_id'] : null ),
				'dependencies' => isset( $old_task['dependencies'] ) && is_array( $old_task['dependencies'] ) ? $old_task['dependencies'] : array(),
			);

			if ( ! empty( $old_task['completed_at'] ) && is_callable( array( 'KanbanWP_Task', 'set_completed' ) ) ) {
				KanbanWP_Task::set_completed( $task_id, true );
			}

			if ( isset( $old_task['comments'] ) && is_array( $old_task['comments'] ) && is_callable( array( 'KanbanWP_Comment', 'create' ) ) ) {
				foreach ( $old_task['comments'] as $old_comment ) {
					if ( ! is_array( $old_comment ) ) {
						continue;
					}
					$cuid = $same_site && isset( $old_comment['user_id'] ) && is_scalar( $old_comment['user_id'] ) ? (int) $old_comment['user_id'] : 0;
					$cres = KanbanWP_Comment::create(
						array(
							'task_id'  => $task_id,
							'user_id'  => $cuid > 0 && get_userdata( $cuid ) ? $cuid : 0,
							'content'  => wp_kses_post( self::str_field( $old_comment, 'content' ) ),
							'internal' => ! empty( $old_comment['internal'] ) ? 1 : 0,
						)
					);
					if ( ! is_wp_error( $cres ) && $cres ) {
						++$num_comments;
					}
				}
			}
		}

		// Second pass: remap subtask parents and dependencies to the new IDs.
		foreach ( $links as $task_id => $link ) {
			$update = array();
			if ( null !== $link['parent_id'] && '0' !== $link['parent_id'] ) {
				$update['parent_id'] = isset( $task_map[ $link['parent_id'] ] ) ? $task_map[ $link['parent_id'] ] : 0;
			}
			$deps = array();
			foreach ( $link['dependencies'] as $old_dep ) {
				$old_dep = self::id_key( $old_dep );
				if ( null !== $old_dep && isset( $task_map[ $old_dep ] ) ) {
					$deps[] = $task_map[ $old_dep ];
				}
			}
			if ( $deps ) {
				$update['dependencies'] = $deps;
			}
			if ( $update ) {
				KanbanWP_Task::update( $task_id, $update );
			}
		}

		// Members: re-add users that still exist (same site only).
		$members_added   = 0;
		$members_missing = 0;
		$members_skipped = 0;
		$members_granted = array();
		if ( ! $same_site ) {
			$members_skipped = count( isset( $data['members'] ) && is_array( $data['members'] ) ? $data['members'] : array() );
		} elseif ( is_callable( array( 'KanbanWP_Member', 'add' ) ) ) {
			foreach ( (array) ( isset( $data['members'] ) ? $data['members'] : array() ) as $member ) {
				if ( ! is_array( $member ) ) {
					++$members_missing;
					continue;
				}
				$uid  = isset( $member['user_id'] ) && is_scalar( $member['user_id'] ) ? (int) $member['user_id'] : 0;
				$user = $uid ? get_userdata( $uid ) : false;
				if ( ! $user || ! KanbanWP_Capabilities::belongs_to_site( $uid ) ) {
					++$members_missing;
					continue;
				}
				$role = sanitize_key( self::str_field( $member, 'role', 'member' ) );
				$ares = KanbanWP_Member::add( $board_id, $uid, $role );
				if ( is_wp_error( $ares ) || ! KanbanWP_Member::role_of( $board_id, $uid ) ) {
					++$members_missing;
				} else {
					++$members_added;
					$members_granted[] = array(
						'user_id' => $uid,
						'login'   => $user->user_login,
						'role'    => KanbanWP_Member::role_of( $board_id, $uid ),
					);
				}
			}
		}

		// Views: restore best-effort.
		$views_restored = 0;
		if ( class_exists( 'KanbanWP_View' ) && is_callable( array( 'KanbanWP_View', 'create' ) ) ) {
			foreach ( (array) ( isset( $data['views'] ) ? $data['views'] : array() ) as $old_view ) {
				if ( ! is_array( $old_view ) ) {
					continue;
				}
				$view_name = self::str_field( $old_view, 'name' );
				$old_owner = $same_site && isset( $old_view['user_id'] ) && is_scalar( $old_view['user_id'] ) ? (int) $old_view['user_id'] : 0;
				$vres      = KanbanWP_View::create(
					array(
						'board_id'  => $board_id,
						// Unknown or other-site owners: the importing user owns the view.
						'user_id'   => $old_owner > 0 && get_userdata( $old_owner ) ? $old_owner : get_current_user_id(),
						'name'      => '' !== $view_name ? sanitize_text_field( $view_name ) : __( 'Imported view', 'kanbanwp' ),
						'view_type' => sanitize_key( self::str_field( $old_view, 'view_type', 'kanban' ) ),
						'filters'   => isset( $old_view['filters'] ) && is_array( $old_view['filters'] ) ? $old_view['filters'] : array(),
						'shared'    => ! empty( $old_view['shared'] ) ? 1 : 0,
					)
				);
				if ( ! is_wp_error( $vres ) && $vres ) {
					++$views_restored;
				}
			}
		}

		$report = array(
			'skipped_tasks'   => $skipped,
			'members_added'   => $members_added,
			'members_missing' => $members_missing,
			'members_skipped' => $members_skipped,
			'views_restored'  => $views_restored,
			'users_mapped'    => $same_site,
			'members_granted' => $members_granted,
		);
		if ( ! $restore ) {
			$report['users_note'] = __( 'Board members, assignees, watchers and comment authors were not imported. To restore them from an export of this site, import again with "Restore members and authors" turned on.', 'kanbanwp' );
		} elseif ( ! $this_site ) {
			$report['users_note'] = __( 'This export is from another site (or from an older KanbanWP version that did not record the site), so board members, assignees, watchers and comment authors were not imported.', 'kanbanwp' );
		} elseif ( $members_granted ) {
			$report['users_note'] = sprintf(
				/* translators: %s: list of "login (role)" entries */
				__( 'Board access given to: %s.', 'kanbanwp' ),
				implode(
					', ',
					array_map(
						function ( $m ) {
							return $m['login'] . ' (' . $m['role'] . ')';
						},
						$members_granted
					)
				)
			);
		}
		if ( isset( $data['version'] ) && is_scalar( $data['version'] ) ) {
			$report['export_version'] = (string) $data['version'];
		}

		return array(
			'board_id' => $board_id,
			'imported' => array(
				'stages'   => $num_stages,
				'tasks'    => $num_tasks,
				'comments' => $num_comments,
				'labels'   => $num_labels,
			),
			'report'   => $report,
		);
	}

	/**
	 * Whether an export's "site" value is this site. The scheme and a
	 * trailing slash are ignored; a missing value counts as another site.
	 *
	 * @param mixed $site Exported home URL.
	 * @return bool
	 */
	protected static function is_same_site( $site ) {
		if ( ! is_string( $site ) || '' === $site ) {
			return false;
		}
		$normalize = function ( $url ) {
			return strtolower( untrailingslashit( (string) preg_replace( '#^https?://#i', '', trim( $url ) ) ) );
		};
		return $normalize( $site ) === $normalize( home_url() );
	}

	/**
	 * Validate the export structure.
	 *
	 * @param array $data Decoded data.
	 * @return true|WP_Error
	 */
	protected static function validate( $data ) {
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'kanbanwp_json_invalid', __( 'Invalid JSON data.', 'kanbanwp' ) );
		}
		if ( ! isset( $data['board'] ) || ! is_array( $data['board'] ) ) {
			return new WP_Error( 'kanbanwp_json_invalid', __( 'The export is missing the "board" object.', 'kanbanwp' ) );
		}
		if ( ! isset( $data['stages'] ) || ! is_array( $data['stages'] ) ) {
			return new WP_Error( 'kanbanwp_json_invalid', __( 'The export is missing the "stages" array.', 'kanbanwp' ) );
		}
		if ( ! isset( $data['tasks'] ) || ! is_array( $data['tasks'] ) ) {
			return new WP_Error( 'kanbanwp_json_invalid', __( 'The export is missing the "tasks" array.', 'kanbanwp' ) );
		}
		return true;
	}

	/**
	 * Normalize importer input to a decoded array.
	 *
	 * A string is treated as JSON content. It is read as a file path only
	 * when $from_file is true (admin upload handler and WP-CLI); REST never
	 * sets it, so request bodies can't read files from the server.
	 *
	 * @param mixed $file_or_data JSON string, file path, or array. REST can pass any JSON type; others are rejected.
	 * @param bool  $from_file    Whether a string is a file path.
	 * @return array|WP_Error
	 */
	protected static function normalize( $file_or_data, $from_file = false ) {
		if ( is_array( $file_or_data ) ) {
			return $file_or_data;
		}
		if ( is_string( $file_or_data ) ) {
			$raw = $file_or_data;
			if ( $from_file ) {
				$raw = is_file( $raw ) && is_readable( $raw ) ? file_get_contents( $raw ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file only (admin upload or WP-CLI path, never a URL); WP_Filesystem may need credentials.
				if ( false === $raw ) {
					return new WP_Error( 'kanbanwp_json_read', __( 'Could not read the import file.', 'kanbanwp' ) );
				}
			}
			$data = json_decode( $raw, true );
			if ( ! is_array( $data ) ) {
				return new WP_Error( 'kanbanwp_json_parse', __( 'Could not parse the JSON file.', 'kanbanwp' ) );
			}
			return $data;
		}
		return new WP_Error( 'kanbanwp_json_input', __( 'Invalid import input.', 'kanbanwp' ) );
	}

	/**
	 * A scalar field from an imported row as a string ('' or $default when
	 * missing or not a scalar).
	 *
	 * @param array  $row     Row.
	 * @param string $key     Field.
	 * @param string $default Default.
	 * @return string
	 */
	protected static function str_field( $row, $key, $default = '' ) {
		if ( ! is_array( $row ) || ! isset( $row[ $key ] ) || ! is_scalar( $row[ $key ] ) ) {
			return $default;
		}
		return (string) $row[ $key ];
	}

	/**
	 * Normalize an imported ID to a string map key, or null when it is not a
	 * usable scalar.
	 *
	 * @param mixed $value Raw ID.
	 * @return string|null
	 */
	protected static function id_key( $value ) {
		if ( ! is_scalar( $value ) || is_bool( $value ) ) {
			return null;
		}
		$value = trim( (string) $value );
		return '' === $value ? null : $value;
	}

	/**
	 * Create a board label when the model supports it.
	 *
	 * @param int    $board_id Board ID.
	 * @param string $name     Label name.
	 * @param string $color    Label color.
	 * @return int Label ID or 0.
	 */
	protected static function ensure_label( $board_id, $name, $color ) {
		if ( ! class_exists( 'KanbanWP_Label' ) || ! is_callable( array( 'KanbanWP_Label', 'create' ) ) ) {
			return 0;
		}
		$res = KanbanWP_Label::create(
			array(
				'board_id' => (int) $board_id,
				'name'     => $name,
				'color'    => $color,
			)
		);
		return ( is_wp_error( $res ) || ! $res ) ? 0 : (int) $res;
	}
}
