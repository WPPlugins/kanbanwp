<?php
/**
 * KanbanWP — Trello JSON importer.
 *
 * Parses a Trello board export (JSON):
 *  - lists (ordered by pos) -> stages
 *  - cards -> tasks (name, desc, due, labels, checklists, members)
 *  - card comments (actions of type commentCard) -> comments
 *  - Trello members -> matched to WP users by username, else recorded as
 *    text in the task description
 *
 * Usage: KanbanWP_Importer_Trello::import( $json_string_or_array, $args )
 * $args: board_title (string), include_archived (bool, default false).
 *
 * Returns array( 'board_id' => int, 'imported' => array( 'stages' => n,
 * 'tasks' => n, 'comments' => n, 'labels' => n ), 'report' => array(...) )
 * or WP_Error.
 *
 * Conventions (verified against workstream A): models return OBJECTS and
 * create() returns int|WP_Error; boards/stages/labels use the 'name' field;
 * task assignees/labels are arrays of IDs (string-cast by the model).
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class KanbanWP_Importer_Trello {

	/**
	 * Detect whether data looks like a Trello export.
	 *
	 * @param mixed $data Decoded JSON or raw JSON string.
	 * @return bool
	 */
	public static function detect( $data ) {
		if ( is_string( $data ) ) {
			$data = json_decode( $data, true );
		}
		return is_array( $data ) && isset( $data['lists'] ) && isset( $data['cards'] ) && is_array( $data['lists'] ) && is_array( $data['cards'] );
	}

	/**
	 * Import a Trello export.
	 *
	 * @param string|array $file_or_data JSON string, decoded array, or a file
	 *                                   path when $args['from_file'] is true.
	 * @param array        $args         {board_title:string, include_archived:bool, from_file:bool}.
	 * @return array|WP_Error
	 */
	public static function import( $file_or_data, $args = array() ) {
		$data = self::normalize( $file_or_data, ! empty( $args['from_file'] ) );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( ! self::detect( $data ) ) {
			return new WP_Error( 'kanbanwp_trello_invalid', __( 'This does not look like a Trello board export (missing lists/cards).', 'kanbanwp' ) );
		}

		$include_archived = ! empty( $args['include_archived'] );
		$board_title      = isset( $args['board_title'] ) && is_scalar( $args['board_title'] ) ? sanitize_text_field( (string) $args['board_title'] ) : '';
		if ( '' === $board_title ) {
			$board_title = sanitize_text_field( self::str_field( $data, 'name' ) );
		}
		if ( '' === $board_title ) {
			$board_title = __( 'Trello import', 'kanbanwp' );
		}

		$created = KanbanWP_Board::create(
			array(
				'name'        => $board_title,
				'description' => sanitize_textarea_field( self::str_field( $data, 'desc' ) ),
				'template'    => 'none',
			)
		);
		if ( is_wp_error( $created ) || ! $created ) {
			return new WP_Error( 'kanbanwp_import_board_failed', __( 'Could not create the board.', 'kanbanwp' ) );
		}
		$board_id = (int) $created;

		// Members: Trello member ID -> WP user ID (or username for text fallback).
		$member_map = array();
		foreach ( (array) ( isset( $data['members'] ) ? $data['members'] : array() ) as $member ) {
			$member_id = is_array( $member ) ? self::id_key( isset( $member['id'] ) ? $member['id'] : null ) : null;
			if ( null === $member_id ) {
				continue;
			}
			$username                 = self::str_field( $member, 'username' );
			$user                     = '' !== $username ? get_user_by( 'login', $username ) : false;
			$member_map[ $member_id ] = array(
				'user_id'   => $user ? (int) $user->ID : 0,
				'username'  => $username,
				'full_name' => self::str_field( $member, 'fullName' ),
			);
		}

		// Lists -> stages (ordered by pos). Lists without a usable ID are skipped.
		$lists = array();
		foreach ( (array) $data['lists'] as $list ) {
			if ( is_array( $list ) && null !== self::id_key( isset( $list['id'] ) ? $list['id'] : null ) ) {
				$lists[] = $list;
			}
		}
		usort(
			$lists,
			function ( $a, $b ) {
				$pa = isset( $a['pos'] ) && is_scalar( $a['pos'] ) ? (float) $a['pos'] : 0;
				$pb = isset( $b['pos'] ) && is_scalar( $b['pos'] ) ? (float) $b['pos'] : 0;
				if ( $pa === $pb ) {
					return 0;
				}
				return $pa < $pb ? -1 : 1;
			}
		);
		$stage_map  = array();
		$position   = 0;
		$num_stages = 0;
		foreach ( $lists as $list ) {
			if ( ! empty( $list['closed'] ) ) {
				continue;
			}
			$list_name = sanitize_text_field( self::str_field( $list, 'name' ) );
			$sres      = KanbanWP_Stage::create(
				array(
					'board_id' => $board_id,
					'name'     => '' !== $list_name ? $list_name : __( 'Untitled list', 'kanbanwp' ),
					'position' => $position++,
				)
			);
			if ( is_wp_error( $sres ) || ! $sres ) {
				continue;
			}
			$stage_map[ self::id_key( $list['id'] ) ] = (int) $sres;
			++$num_stages;
		}
		if ( ! $stage_map ) {
			KanbanWP_Board::delete( $board_id );
			return new WP_Error( 'kanbanwp_import_no_stages', __( 'The Trello export has no open lists to import.', 'kanbanwp' ) );
		}

		// Board labels.
		$label_map    = array();
		$num_labels   = 0;
		$label_defs   = array();
		$label_colors = array(); // Label ID => Trello color name, for current exports.
		foreach ( (array) ( isset( $data['labelNames'] ) ? $data['labelNames'] : array() ) as $color => $name ) {
			if ( is_scalar( $name ) && '' !== (string) $name ) {
				$label_defs[ $color ] = sanitize_text_field( (string) $name );
			}
		}
		foreach ( (array) ( isset( $data['cards'] ) ? $data['cards'] : array() ) as $card ) {
			if ( ! is_array( $card ) ) {
				continue;
			}
			foreach ( (array) ( isset( $card['labels'] ) ? $card['labels'] : array() ) as $label ) {
				$label_id   = is_array( $label ) ? self::id_key( isset( $label['id'] ) ? $label['id'] : null ) : null;
				$label_name = self::str_field( $label, 'name' );
				if ( null !== $label_id && ! isset( $label_defs[ $label_id ] ) && '' !== $label_name ) {
					$label_defs[ $label_id ]   = sanitize_text_field( $label_name );
					$label_colors[ $label_id ] = self::str_field( $label, 'color' );
				}
			}
		}
		foreach ( $label_defs as $key => $name ) {
			// labelNames is keyed by color name; card labels by label ID.
			$lid = self::ensure_label( $board_id, $name, self::trello_color( isset( $label_colors[ $key ] ) ? $label_colors[ $key ] : $key ) );
			if ( $lid ) {
				$label_map[ $key ] = $lid;
				++$num_labels;
			}
		}

		// Checklists keyed by ID for quick lookup.
		$checklists = array();
		foreach ( (array) ( isset( $data['checklists'] ) ? $data['checklists'] : array() ) as $checklist ) {
			$checklist_id = is_array( $checklist ) ? self::id_key( isset( $checklist['id'] ) ? $checklist['id'] : null ) : null;
			if ( null !== $checklist_id ) {
				$checklists[ $checklist_id ] = $checklist;
			}
		}

		// Comments grouped by card ID.
		$comments_by_card = array();
		foreach ( (array) ( isset( $data['actions'] ) ? $data['actions'] : array() ) as $action ) {
			if ( ! is_array( $action ) || 'commentCard' !== ( isset( $action['type'] ) ? $action['type'] : '' ) ) {
				continue;
			}
			$card_id = isset( $action['data']['card'] ) && is_array( $action['data']['card'] ) ? self::id_key( isset( $action['data']['card']['id'] ) ? $action['data']['card']['id'] : null ) : null;
			$text    = isset( $action['data'] ) ? self::str_field( $action['data'], 'text' ) : '';
			if ( null === $card_id || '' === $text ) {
				continue;
			}
			$auth_id    = 0;
			$creator_id = isset( $action['memberCreator'] ) && is_array( $action['memberCreator'] ) ? self::id_key( isset( $action['memberCreator']['id'] ) ? $action['memberCreator']['id'] : null ) : null;
			if ( null !== $creator_id && isset( $member_map[ $creator_id ] ) ) {
				$auth_id = $member_map[ $creator_id ]['user_id'];
			}
			$comments_by_card[ $card_id ][] = array(
				'text'    => $text,
				'user_id' => $auth_id,
			);
		}

		$num_tasks    = 0;
		$num_comments = 0;
		$skipped      = 0;
		$card_pos     = array();
		foreach ( (array) $data['cards'] as $card ) {
			$list_id = is_array( $card ) ? self::id_key( isset( $card['idList'] ) ? $card['idList'] : null ) : null;
			if ( null === $list_id || ! isset( $stage_map[ $list_id ] ) ) {
				++$skipped;
				continue;
			}
			if ( ! empty( $card['closed'] ) && ! $include_archived ) {
				++$skipped;
				continue;
			}
			$stage_id = $stage_map[ $list_id ];
			$card_id  = self::id_key( isset( $card['id'] ) ? $card['id'] : null );
			if ( ! isset( $card_pos[ $stage_id ] ) ) {
				$card_pos[ $stage_id ] = 0;
			}

			$description = self::str_field( $card, 'desc' );

			// Checklists appended as task-list markdown.
			foreach ( (array) ( isset( $card['idChecklists'] ) ? $card['idChecklists'] : array() ) as $clid ) {
				$clid = self::id_key( $clid );
				if ( null === $clid || ! isset( $checklists[ $clid ] ) ) {
					continue;
				}
				$cl           = $checklists[ $clid ];
				$cl_name      = self::str_field( $cl, 'name' );
				$description .= "\n\n**" . ( '' !== $cl_name ? $cl_name : __( 'Checklist', 'kanbanwp' ) ) . "**\n";
				foreach ( (array) ( isset( $cl['checkItems'] ) ? $cl['checkItems'] : array() ) as $item ) {
					$box          = 'complete' === self::str_field( $item, 'state' ) ? '[x]' : '[ ]';
					$description .= '- ' . $box . ' ' . self::str_field( $item, 'name' ) . "\n";
				}
			}

			// Members: matched WP users become assignees; others become text.
			$assignees       = array();
			$unmatched_names = array();
			foreach ( (array) ( isset( $card['idMembers'] ) ? $card['idMembers'] : array() ) as $mid ) {
				$mid = self::id_key( $mid );
				if ( null !== $mid && isset( $member_map[ $mid ] ) ) {
					if ( $member_map[ $mid ]['user_id'] ) {
						$assignees[] = (string) $member_map[ $mid ]['user_id'];
					} elseif ( '' !== $member_map[ $mid ]['username'] ) {
						$unmatched_names[] = '@' . $member_map[ $mid ]['username'];
					}
				}
			}
			if ( $unmatched_names ) {
				$description .= "\n\n" . __( 'Trello members (no matching WP user):', 'kanbanwp' ) . ' ' . implode( ', ', $unmatched_names );
			}

			// Labels.
			$task_labels = array();
			$label_names = array();
			foreach ( (array) ( isset( $card['labels'] ) ? $card['labels'] : array() ) as $label ) {
				if ( ! is_array( $label ) ) {
					continue;
				}
				$key = self::id_key( isset( $label['id'] ) ? $label['id'] : ( isset( $label['color'] ) ? $label['color'] : null ) );
				if ( null !== $key && isset( $label_map[ $key ] ) ) {
					$task_labels[] = (string) $label_map[ $key ];
				} elseif ( '' !== self::str_field( $label, 'name' ) ) {
					$label_names[] = self::str_field( $label, 'name' );
				} elseif ( '' !== self::str_field( $label, 'color' ) ) {
					$label_names[] = self::str_field( $label, 'color' );
				}
			}
			foreach ( (array) ( isset( $card['idLabels'] ) ? $card['idLabels'] : array() ) as $lid ) {
				$lid = self::id_key( $lid );
				if ( null !== $lid && isset( $label_map[ $lid ] ) ) {
					$task_labels[] = (string) $label_map[ $lid ];
				}
			}
			$task_labels = array_values( array_unique( $task_labels ) );
			if ( $label_names ) {
				$description .= "\n\n" . __( 'Labels:', 'kanbanwp' ) . ' ' . implode( ', ', array_unique( $label_names ) );
			}

			$due_date = '';
			$due_raw  = self::str_field( $card, 'due' );
			if ( '' !== $due_raw ) {
				$ts = strtotime( $due_raw );
				if ( $ts ) {
					// Trello stores UTC; the due_date column is a DATE in site time.
					$due_date = wp_date( 'Y-m-d', $ts );
				}
			}
			$card_name = sanitize_text_field( self::str_field( $card, 'name' ) );

			$task_args = array(
				'board_id'    => $board_id,
				'stage_id'    => $stage_id,
				'title'       => '' !== $card_name ? $card_name : __( 'Untitled card', 'kanbanwp' ),
				'description' => $description,
				'due_date'    => $due_date,
				'position'    => $card_pos[ $stage_id ]++,
				'assignees'   => array_values( array_unique( $assignees ) ),
				'labels'      => $task_labels,
			);

			$tres = KanbanWP_Task::create( $task_args );
			if ( is_wp_error( $tres ) || ! $tres ) {
				++$skipped;
				continue;
			}
			$task_id = (int) $tres;
			++$num_tasks;

			if ( ! empty( $card['closed'] ) && is_callable( array( 'KanbanWP_Task', 'set_completed' ) ) ) {
				KanbanWP_Task::set_completed( $task_id, true );
			}

			// Comments.
			if ( null !== $card_id && isset( $comments_by_card[ $card_id ] ) && is_callable( array( 'KanbanWP_Comment', 'create' ) ) ) {
				foreach ( $comments_by_card[ $card_id ] as $c ) {
					$cres = KanbanWP_Comment::create(
						array(
							'task_id' => $task_id,
							'user_id' => $c['user_id'],
							'content' => $c['text'],
						)
					);
					if ( ! is_wp_error( $cres ) && $cres ) {
						++$num_comments;
					}
				}
			}
		}

		return array(
			'board_id' => $board_id,
			'imported' => array(
				'stages'   => $num_stages,
				'tasks'    => $num_tasks,
				'comments' => $num_comments,
				'labels'   => $num_labels,
			),
			'report'   => array(
				'skipped_cards' => $skipped,
			),
		);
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
					return new WP_Error( 'kanbanwp_trello_read', __( 'Could not read the import file.', 'kanbanwp' ) );
				}
			}
			$data = json_decode( $raw, true );
			if ( ! is_array( $data ) ) {
				return new WP_Error( 'kanbanwp_trello_json', __( 'Could not parse the Trello JSON file.', 'kanbanwp' ) );
			}
			return $data;
		}
		return new WP_Error( 'kanbanwp_trello_input', __( 'Invalid import input.', 'kanbanwp' ) );
	}

	/**
	 * A scalar field from an imported row as a string ('' when missing or
	 * not a scalar).
	 *
	 * @param mixed  $row Row.
	 * @param string $key Field.
	 * @return string
	 */
	protected static function str_field( $row, $key ) {
		if ( ! is_array( $row ) || ! isset( $row[ $key ] ) || ! is_scalar( $row[ $key ] ) ) {
			return '';
		}
		return (string) $row[ $key ];
	}

	/**
	 * Normalize a Trello ID to a string map key, or null when it is missing
	 * or not a scalar.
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
	 * Create a board label if the model supports it; otherwise return 0.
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

	/**
	 * Map a Trello label key to a hex color.
	 *
	 * @param string $key Trello color name or label ID.
	 * @return string Hex color.
	 */
	protected static function trello_color( $key ) {
		$colors = array(
			'green'  => '#61bd4f',
			'yellow' => '#f2d600',
			'orange' => '#ff9f1a',
			'red'    => '#eb5a46',
			'purple' => '#c377e0',
			'blue'   => '#0079bf',
			'sky'    => '#00b8d9',
			'lime'   => '#51e898',
			'pink'   => '#ff78cb',
			'black'  => '#344563',
		);
		$key    = preg_replace( '/_(dark|light)$/', '', (string) $key ); // Shades such as "green_dark".
		return isset( $colors[ $key ] ) ? $colors[ $key ] : '#b3bac5';
	}
}
