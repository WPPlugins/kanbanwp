<?php
/**
 * KanbanWP — Form submission bridge.
 *
 * Defines the `kanbanwp_form_submission` action. Any form plugin (Contact
 * Form 7, Gravity Forms, WPForms, Fluent Forms, or custom code) can turn a
 * submission into a KanbanWP task by firing:
 *
 *     do_action( 'kanbanwp_form_submission', array(
 *         'title'       => 'New lead: ACME Corp',  // required (string)
 *         'description' => 'They asked for a quote…', // optional (string)
 *         'board_id'    => 3,                     // required (int)
 *         'stage_id'    => 12,                    // optional (int; defaults to first stage)
 *         'email'       => 'jane@acme.test',     // optional (string; appended to description)
 *         'name'        => 'Jane Doe',            // optional (string; appended to description)
 *         'meta'        => array(                 // optional (array; appended as key: value lines)
 *             'source' => 'contact-form',
 *             'page'   => 'https://example.com/contact/',
 *         ),
 *     ) );
 *
 * Example — Contact Form 7:
 *
 *     add_action( 'wpcf7_mail_sent', function( $contact_form ) {
 *         $posted = WPCF7_Submission::get_instance()->get_posted_data();
 *         do_action( 'kanbanwp_form_submission', array(
 *             'title'       => 'Contact: ' . sanitize_text_field( $posted['your-subject'] ),
 *             'description' => sanitize_textarea_field( $posted['your-message'] ),
 *             'board_id'    => 3,
 *             'email'       => sanitize_email( $posted['your-email'] ),
 *             'name'        => sanitize_text_field( $posted['your-name'] ),
 *         ) );
 *     } );
 *
 * Behavior:
 *  - 'board_id' is required. If it is missing or invalid, the submission is
 *    skipped and the failure is logged (error_log) — nothing is created.
 *  - 'stage_id' falls back to the board's first stage.
 *  - 'email', 'name' and 'meta' are appended to the task description so the
 *    context is never lost.
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class KanbanWP_Forms {

	/**
	 * Register the action handler.
	 */
	public static function init() {
		add_action( 'kanbanwp_form_submission', array( __CLASS__, 'handle_submission' ), 10, 1 );
	}

	/**
	 * Turn a form submission into a task.
	 *
	 * @param array $submission Submission data (see file docblock).
	 * @return int|false Task ID on success, false when skipped.
	 */
	public static function handle_submission( $submission ) {
		if ( ! is_array( $submission ) ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( '[KanbanWP] kanbanwp_form_submission skipped: submission is not an array.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug-only log of skipped form submissions.
			}
			return false;
		}

		$board_id = isset( $submission['board_id'] ) ? absint( $submission['board_id'] ) : 0;
		if ( ! $board_id ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( '[KanbanWP] kanbanwp_form_submission skipped: missing required board_id.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug-only log of skipped form submissions.
			}
			return false;
		}
		if ( ! is_callable( array( 'KanbanWP_Board', 'get' ) ) || ! KanbanWP_Board::get( $board_id ) ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( sprintf( '[KanbanWP] kanbanwp_form_submission skipped: invalid board_id %d.', $board_id ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug-only log of skipped form submissions.
			}
			return false;
		}

		$stage_id = isset( $submission['stage_id'] ) ? absint( $submission['stage_id'] ) : 0;
		if ( ! $stage_id ) {
			$stage_id = self::first_stage_id( $board_id );
		}
		if ( ! $stage_id ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( sprintf( '[KanbanWP] kanbanwp_form_submission skipped: board %d has no stages.', $board_id ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug-only log of skipped form submissions.
			}
			return false;
		}

		$title = isset( $submission['title'] ) ? sanitize_text_field( (string) $submission['title'] ) : '';
		if ( '' === $title ) {
			$title = __( 'Untitled submission', 'kanbanwp' );
		}
		$description = isset( $submission['description'] ) ? sanitize_textarea_field( (string) $submission['description'] ) : '';

		$context = array();
		if ( ! empty( $submission['name'] ) ) {
			$context[] = __( 'Name', 'kanbanwp' ) . ': ' . sanitize_text_field( (string) $submission['name'] );
		}
		if ( ! empty( $submission['email'] ) ) {
			$context[] = __( 'Email', 'kanbanwp' ) . ': ' . sanitize_email( (string) $submission['email'] );
		}
		if ( ! empty( $submission['meta'] ) && is_array( $submission['meta'] ) ) {
			foreach ( $submission['meta'] as $key => $value ) {
				if ( is_scalar( $value ) ) {
					$context[] = sanitize_text_field( (string) $key ) . ': ' . sanitize_text_field( (string) $value );
				}
			}
		}
		if ( $context ) {
			$description .= ( '' !== $description ? "\n\n" : '' ) . implode( "\n", $context );
		}

		if ( ! is_callable( array( 'KanbanWP_Task', 'create' ) ) ) {
			return false;
		}
		$result = KanbanWP_Task::create(
			array(
				'board_id'    => $board_id,
				'stage_id'    => $stage_id,
				'title'       => $title,
				'description' => $description,
				'priority'    => 'normal',
				// Form entries hold personal data: hidden from clients and share links.
				'internal'    => 1,
				'created_by'  => get_current_user_id(),
			)
		);
		if ( is_wp_error( $result ) ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( '[KanbanWP] kanbanwp_form_submission failed: ' . $result->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug-only log of skipped form submissions.
			}
			return false;
		}
		$task_id = (int) $result;

		if ( is_callable( array( 'KanbanWP_Activity', 'log' ) ) ) {
			KanbanWP_Activity::log(
				array(
					'action'   => 'task_form_submission',
					'board_id' => $board_id,
					'task_id'  => $task_id,
					'user_id'  => get_current_user_id(),
					'details'  => array( 'source' => 'kanbanwp_form_submission' ),
				)
			);
		}

		// Same event as a task made on the board: notifications, Slack/Discord, webhooks.
		do_action( 'kanbanwp_task_created', $task_id, KanbanWP_Task::get( $task_id ) );

		return $task_id;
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
}

KanbanWP_Forms::init();
