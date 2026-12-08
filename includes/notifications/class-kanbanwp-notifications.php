<?php
/**
 * KanbanWP — Notifications engine.
 *
 * Hooks the events fired by the board app (workstream B):
 *  - kanbanwp_task_created($task_id, $task)
 *  - kanbanwp_task_updated($task_id, $task, $changes)
 *  - kanbanwp_task_moved($task_id, $task, $old_stage_id, $new_stage_id)
 *  - kanbanwp_task_deleted($task_id, $board_id)
 *  - kanbanwp_comment_added($comment_id, $comment)
 *  - kanbanwp_board_created($board_id)
 *  - kanbanwp_task_assigned($task_id, $user_id, $assigner_id)
 *
 * Delivery channels:
 *  - In-app notifications via KanbanWP_Notification::create().
 *  - Email via wp_mail() when the 'email_notifications' setting is on.
 *  - Slack / Discord webhooks (non-blocking wp_remote_post) on task
 *    created, task assigned, and comment added.
 *  - Daily / weekly digest emails (WP-Cron) when 'digest_frequency' is set.
 *
 * Also adds an admin-bar bell with the unread count, a "mark all read"
 * admin-post action, and a polling script (assets/js/kanbanwp-notifications.js).
 *
 * Assignees are read from the task's own assignees column. (Before 1.0.11
 * they were also copied into one site-wide option, rewritten on every
 * assignment; that option is deleted on upgrade.)
 *
 * Conventions (verified against workstream A): models return OBJECTS
 * ($task->id, $board->name); task assignees/watchers are JSON arrays of
 * STRING IDs — cast both sides to string before strict comparison;
 * activity action keys use underscores.
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class KanbanWP_Notifications {

	/**
	 * Whether boot() already ran.
	 *
	 * @var bool
	 */
	protected static $booted = false;

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'kanbanwp_init', array( __CLASS__, 'boot' ) );
		add_action( 'init', array( __CLASS__, 'boot' ), 20 );
	}

	/**
	 * Attach event listeners (once).
	 */
	public static function boot() {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		add_action( 'kanbanwp_task_created', array( __CLASS__, 'on_task_created' ), 10, 2 );
		add_action( 'kanbanwp_task_moved', array( __CLASS__, 'on_task_moved' ), 10, 4 );
		add_action( 'kanbanwp_comment_added', array( __CLASS__, 'on_comment_added' ), 10, 2 );
		add_action( 'kanbanwp_board_created', array( __CLASS__, 'on_board_created' ), 10, 1 );
		add_action( 'kanbanwp_task_assigned', array( __CLASS__, 'on_task_assigned' ), 10, 3 );

		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), 90 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_js' ) );
		add_action( 'admin_post_kanbanwp_mark_all_read', array( __CLASS__, 'handle_mark_all_read' ) );

		add_action( 'kanbanwp_daily_digest', array( __CLASS__, 'send_daily_digest' ) );
		add_action( 'kanbanwp_weekly_digest', array( __CLASS__, 'send_weekly_digest' ) );
		add_action( 'update_option_kanbanwp_settings', array( __CLASS__, 'on_settings_updated' ), 10, 2 );
		// Scheduling reads the cron_schedules filter, where other plugins
		// translate labels; that must not run before init.
		if ( did_action( 'init' ) ) {
			self::maybe_schedule_digests();
		} else {
			add_action( 'init', array( __CLASS__, 'maybe_schedule_digests' ) );
		}
	}

	/*
	--------------------------------------------------------------------- */
	/*
	Event handlers                                                        */
	/* --------------------------------------------------------------------- */

	/**
	 * Task created: notify assignees (if any).
	 *
	 * @param int   $task_id Task ID.
	 * @param mixed $task    Task object (or array).
	 */
	public static function on_task_created( $task_id, $task ) {
		$task = kanbanwp_d_obj( $task );
		if ( empty( $task->board_id ) ) {
			return;
		}
		$board_id = (int) $task->board_id;
		$internal = ! empty( $task->internal );
		foreach ( self::recipients_for_task( $task, array( get_current_user_id() ) ) as $user_id ) {
			self::notify(
				$user_id,
				'created',
				function () use ( $task, $board_id ) {
					return array(
						sprintf(
							/* translators: %s: task title */
							__( 'New task: %s', 'kanbanwp' ),
							isset( $task->title ) ? $task->title : ''
						),
						sprintf(
							/* translators: 1: user name, 2: board name */
							__( '%1$s created this task on "%2$s".', 'kanbanwp' ),
							self::actor_name(),
							self::board_name( $board_id )
						),
					);
				},
				$board_id,
				(int) $task_id,
				$internal
			);
		}
		if ( $internal ) {
			return; // Internal tasks never go to Slack / Discord.
		}
		self::webhook(
			sprintf(
				/* translators: 1: user, 2: task, 3: board */
				__( ':new: %1$s created task "%2$s" on "%3$s"', 'kanbanwp' ),
				self::actor_name(),
				isset( $task->title ) ? $task->title : '',
				self::board_name( $board_id )
			),
			kanbanwp_d_board_url( $board_id, (int) $task_id )
		);
	}

	/**
	 * Task moved: notify watchers (participants).
	 *
	 * @param int   $task_id      Task ID.
	 * @param mixed $task         Task object (or array).
	 * @param int   $old_stage_id Old stage ID.
	 * @param int   $new_stage_id New stage ID.
	 */
	public static function on_task_moved( $task_id, $task, $old_stage_id, $new_stage_id ) {
		$task = kanbanwp_d_obj( $task );
		if ( empty( $task->board_id ) ) {
			return;
		}
		$board_id = (int) $task->board_id;
		foreach ( self::recipients_for_task( $task, array( get_current_user_id() ) ) as $user_id ) {
			self::notify(
				$user_id,
				'moved',
				function () use ( $task, $old_stage_id, $new_stage_id ) {
					return array(
						sprintf(
							/* translators: %s: task title */
							__( 'Task moved: %s', 'kanbanwp' ),
							isset( $task->title ) ? $task->title : ''
						),
						sprintf(
							/* translators: 1: user, 2: old stage, 3: new stage */
							__( '%1$s moved this task from "%2$s" to "%3$s".', 'kanbanwp' ),
							self::actor_name(),
							self::stage_name( (int) $old_stage_id ),
							self::stage_name( (int) $new_stage_id )
						),
					);
				},
				$board_id,
				(int) $task_id,
				! empty( $task->internal )
			);
		}
	}

	/**
	 * Comment added: notify assignees, participants, and @mentioned users.
	 *
	 * @param int   $comment_id Comment ID.
	 * @param mixed $comment    Comment object (or array).
	 */
	public static function on_comment_added( $comment_id, $comment ) {
		$comment = kanbanwp_d_obj( $comment );
		if ( empty( $comment->task_id ) ) {
			return;
		}
		if ( ! is_callable( array( 'KanbanWP_Task', 'get' ) ) ) {
			return;
		}
		$task = KanbanWP_Task::get( (int) $comment->task_id );
		if ( ! $task ) {
			return;
		}
		$task     = kanbanwp_d_obj( $task );
		$board_id = (int) $task->board_id;
		$actor_id = get_current_user_id();
		$seen     = array( $actor_id );

		if ( function_exists( 'kanbanwp_get_setting' ) && ! kanbanwp_get_setting( 'notify_on_comment', true ) ) {
			return;
		}

		$content = isset( $comment->content ) ? $comment->content : '';
		// Internal comments, and comments on internal tasks, only go to users
		// who can see internal items, and never to Slack / Discord.
		$internal = ! empty( $comment->internal ) || ! empty( $task->internal );

		// Assignees + participants.
		foreach ( self::recipients_for_task( $task, $seen ) as $user_id ) {
			$seen[] = $user_id;
			self::notify(
				$user_id,
				'comment',
				function () use ( $task, $content ) {
					return array(
						sprintf(
							/* translators: %s: task title */
							__( 'New comment on %s', 'kanbanwp' ),
							isset( $task->title ) ? $task->title : ''
						),
						sprintf(
							/* translators: 1: user, 2: comment excerpt */
							__( '%1$s commented: "%2$s"', 'kanbanwp' ),
							self::actor_name(),
							wp_trim_words( wp_strip_all_tags( $content ), 30 )
						),
					);
				},
				$board_id,
				(int) $task->id,
				$internal
			);
		}

		// @mentions (also stored on the comment by the model, but parse anyway).
		if ( function_exists( 'kanbanwp_get_setting' ) && kanbanwp_get_setting( 'notify_on_mention', true ) ) {
			$mentioned = kanbanwp_d_json_id_list( isset( $comment->mentions ) ? $comment->mentions : null );
			foreach ( self::mentioned_users( $content ) as $uid ) {
				$mentioned[] = (string) $uid;
			}
			foreach ( array_unique( $mentioned ) as $sid ) {
				$user_id = (int) $sid;
				if ( ! $user_id || in_array( $user_id, $seen, true ) ) {
					continue;
				}
				if ( ! KanbanWP_Capabilities::user_can_board( $user_id, $board_id, 'view' ) ) {
					continue;
				}
				if ( $internal && ! KanbanWP_Capabilities::can_view_internal( $user_id, $board_id ) ) {
					continue;
				}
				$seen[] = $user_id;
				self::notify(
					$user_id,
					'mention',
					function () use ( $task, $content ) {
						return array(
							sprintf(
								/* translators: %s: task title */
								__( 'You were mentioned on %s', 'kanbanwp' ),
								isset( $task->title ) ? $task->title : ''
							),
							sprintf(
								/* translators: 1: user, 2: comment excerpt */
								__( '%1$s mentioned you: "%2$s"', 'kanbanwp' ),
								self::actor_name(),
								wp_trim_words( wp_strip_all_tags( $content ), 30 )
							),
						);
					},
					$board_id,
					(int) $task->id,
					$internal
				);
			}
		}

		if ( $internal ) {
			return;
		}
		self::webhook(
			sprintf(
				/* translators: 1: user, 2: task, 3: comment excerpt */
				__( ':speech_balloon: %1$s commented on "%2$s": "%3$s"', 'kanbanwp' ),
				self::actor_name(),
				isset( $task->title ) ? $task->title : '',
				wp_trim_words( wp_strip_all_tags( $content ), 20 )
			),
			kanbanwp_d_board_url( $board_id, (int) $task->id )
		);
	}

	/**
	 * Board created: reserved for future "notify all members" behavior.
	 *
	 * @param int $board_id Board ID.
	 */
	public static function on_board_created( $board_id ) {
	}

	/**
	 * Task assigned: notify the assignee.
	 *
	 * @param int $task_id     Task ID.
	 * @param int $user_id     Assignee user ID.
	 * @param int $assigner_id User ID who assigned.
	 */
	public static function on_task_assigned( $task_id, $user_id, $assigner_id ) {
		if ( function_exists( 'kanbanwp_get_setting' ) && ! kanbanwp_get_setting( 'notify_on_assign', true ) ) {
			return;
		}
		if ( (int) $user_id === (int) $assigner_id || (int) $user_id === get_current_user_id() ) {
			return;
		}
		if ( ! is_callable( array( 'KanbanWP_Task', 'get' ) ) ) {
			return;
		}
		$task = KanbanWP_Task::get( (int) $task_id );
		if ( ! $task ) {
			return;
		}
		$task = kanbanwp_d_obj( $task );
		self::notify(
			(int) $user_id,
			'assigned',
			function () use ( $task, $assigner_id ) {
				return array(
					sprintf(
						/* translators: %s: task title */
						__( 'Assigned to you: %s', 'kanbanwp' ),
						isset( $task->title ) ? $task->title : ''
					),
					sprintf(
						/* translators: 1: assigner, 2: board */
						__( '%1$s assigned this task to you on "%2$s".', 'kanbanwp' ),
						self::user_name( (int) $assigner_id ),
						self::board_name( (int) $task->board_id )
					),
				);
			},
			(int) $task->board_id,
			(int) $task_id,
			! empty( $task->internal )
		);
		if ( ! empty( $task->internal ) ) {
			return;
		}
		self::webhook(
			sprintf(
				/* translators: 1: user, 2: task */
				__( ':bust_in_silhouette: %1$s was assigned to "%2$s"', 'kanbanwp' ),
				self::user_name( (int) $user_id ),
				isset( $task->title ) ? $task->title : ''
			),
			kanbanwp_d_board_url( (int) $task->board_id, (int) $task_id )
		);
	}

	/*
	--------------------------------------------------------------------- */
	/*
	Recipients                                                              */
	/* --------------------------------------------------------------------- */

	/**
	 * Users to notify about a task: assignees + watchers + commenters + creator.
	 *
	 * @param object $task    Task object.
	 * @param array  $exclude User IDs to exclude.
	 * @return int[]
	 */
	protected static function recipients_for_task( $task, $exclude = array() ) {
		$users = array();
		// Task 'assignees' and 'watchers' columns: JSON arrays of STRING IDs.
		foreach ( kanbanwp_d_json_id_list( isset( $task->assignees ) ? $task->assignees : null ) as $sid ) {
			$users[ (int) $sid ] = true;
		}
		foreach ( kanbanwp_d_json_id_list( isset( $task->watchers ) ? $task->watchers : null ) as $sid ) {
			$users[ (int) $sid ] = true;
		}
		if ( isset( $task->id ) && is_callable( array( 'KanbanWP_Comment', 'for_task' ) ) ) {
			foreach ( (array) KanbanWP_Comment::for_task( (int) $task->id ) as $c ) {
				$c = kanbanwp_d_obj( $c );
				if ( ! empty( $c->user_id ) ) {
					$users[ (int) $c->user_id ] = true;
				}
			}
		}
		if ( ! empty( $task->created_by ) ) {
			$users[ (int) $task->created_by ] = true;
		}
		$exclude = array_map( 'intval', (array) $exclude );
		$out     = array();
		foreach ( array_keys( $users ) as $uid ) {
			if ( $uid && ! in_array( $uid, $exclude, true ) ) {
				$out[] = $uid;
			}
		}
		return $out;
	}

	/**
	 * Find @mentioned WP users in text (matched by user_login).
	 *
	 * @param string $content Content.
	 * @return int[]
	 */
	protected static function mentioned_users( $content ) {
		$users = array();
		if ( preg_match_all( '/@([A-Za-z0-9_.\-]+)/', (string) $content, $m ) ) {
			// Each name costs a user lookup; only the first few count.
			foreach ( array_slice( array_unique( $m[1] ), 0, KanbanWP_REST_Comments::MAX_MENTIONS ) as $login ) {
				$user = get_user_by( 'login', $login );
				if ( $user ) {
					$users[] = (int) $user->ID;
				}
			}
		}
		return $users;
	}

	/**
	 * Task's assignee IDs as strings (model column + tracked map, merged).
	 *
	 * @param object $task Task object.
	 * @return string[]
	 */
	protected static function task_assignee_ids( $task ) {
		return kanbanwp_d_json_id_list( isset( $task->assignees ) ? $task->assignees : null );
	}

	/*
	--------------------------------------------------------------------- */
	/*
	Delivery                                                                */
	/* --------------------------------------------------------------------- */

	/**
	 * Create an in-app notification + optional email.
	 *
	 * The title and message are built by $build after switching to the
	 * recipient's locale, so each user gets them in their own language.
	 *
	 * @param int      $user_id  User ID.
	 * @param string   $type     Notification type.
	 * @param callable $build    Returns array( title, message ).
	 * @param int      $board_id Board ID.
	 * @param int      $task_id  Task ID.
	 * @param bool     $internal Whether the item is internal (task or comment).
	 */
	protected static function notify( $user_id, $type, $build, $board_id, $task_id, $internal = false ) {
		$user_id = (int) $user_id;
		if ( ! $user_id || ! KanbanWP_Capabilities::user_can_board( $user_id, (int) $board_id, 'view' ) ) {
			return;
		}
		if ( $internal && ! KanbanWP_Capabilities::can_view_internal( $user_id, (int) $board_id ) ) {
			return;
		}
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}
		$link = self::board_url_for_user( (int) $board_id, (int) $task_id, $user_id );

		$switched                = switch_to_user_locale( $user_id );
		list( $title, $message ) = call_user_func( $build );

		if ( class_exists( 'KanbanWP_Notification' ) && is_callable( array( 'KanbanWP_Notification', 'create' ) ) ) {
			KanbanWP_Notification::create(
				array(
					'user_id' => $user_id,
					'type'    => sanitize_key( $type ),
					'title'   => $title,
					'body'    => $message,
					'link'    => $link,
				)
			);
		}

		if ( function_exists( 'kanbanwp_get_setting' ) && kanbanwp_get_setting( 'email_notifications', true ) ) {
			$subject = '[KanbanWP] ' . $title;
			$body    = sprintf(
				/* translators: 1: name, 2: message, 3: link */
				__( "Hi %1\$s,\n\n%2\$s\n\nView: %3\$s\n\n— KanbanWP", 'kanbanwp' ),
				$user->display_name,
				$message,
				$link
			);
			wp_mail( $user->user_email, $subject, $body );
		}

		if ( $switched ) {
			restore_previous_locale();
		}
	}

	/**
	 * Board link for one user.
	 *
	 * The wp-admin board screen needs kanbanwp_manage. Other users get the
	 * home page (or $fallback), unless the 'kanbanwp_board_url_for_user'
	 * filter points them at a page that shows the board, such as one with
	 * the [kanbanwp_board] shortcode.
	 *
	 * @param int         $board_id Board ID.
	 * @param int|null    $task_id  Task ID, or null.
	 * @param int         $user_id  User the link is for.
	 * @param string|null $fallback Link for users who can't open the admin board. Null means home_url( '/' ).
	 * @return string
	 */
	public static function board_url_for_user( $board_id, $task_id, $user_id, $fallback = null ) {
		$task_id = $task_id ? (int) $task_id : null;
		if ( user_can( (int) $user_id, 'kanbanwp_manage' ) ) {
			$url = kanbanwp_d_board_url( (int) $board_id, $task_id );
		} else {
			$url = null === $fallback ? home_url( '/' ) : (string) $fallback;
		}
		/**
		 * Filters the board link one user gets in notifications, digest
		 * emails and the block editor sidebar.
		 *
		 * @param string   $url      Board link. An empty string hides the sidebar's "Open board" button.
		 * @param int      $board_id Board ID.
		 * @param int|null $task_id  Task ID, or null.
		 * @param int      $user_id  User ID.
		 */
		return (string) apply_filters( 'kanbanwp_board_url_for_user', $url, (int) $board_id, $task_id, (int) $user_id );
	}

	/**
	 * Notification link to show one user. Older notifications stored the
	 * wp-admin board link; users who can't open it get board_url_for_user().
	 *
	 * @param string $link    Stored link.
	 * @param int    $user_id User ID.
	 * @return string
	 */
	protected static function link_for_user( $link, $user_id ) {
		$link = (string) $link;
		if ( '' === $link || user_can( (int) $user_id, 'kanbanwp_manage' ) || false === strpos( $link, 'page=kanbanwp-board' ) ) {
			return $link;
		}
		$query = array();
		wp_parse_str( (string) wp_parse_url( $link, PHP_URL_QUERY ), $query );
		$board_id = isset( $query['board'] ) && is_scalar( $query['board'] ) ? absint( $query['board'] ) : 0;
		$task_id  = isset( $query['task'] ) && is_scalar( $query['task'] ) ? absint( $query['task'] ) : 0;
		return self::board_url_for_user( $board_id, $task_id, $user_id );
	}

	/**
	 * Post to Slack / Discord webhooks (non-blocking).
	 *
	 * Task titles can come from people outside the team (an order's billing
	 * name, a form submission), so Discord is told to ping nobody: without
	 * allowed_mentions, "@everyone" in a title would notify the whole server.
	 * Slack doesn't turn plain-text "@here" into a mention in webhook posts.
	 *
	 * @param string $text Message text.
	 * @param string $link Related URL.
	 */
	protected static function webhook( $text, $link ) {
		if ( ! function_exists( 'kanbanwp_get_setting' ) ) {
			return;
		}
		$message  = $text . ' ' . $link;
		$payloads = array(
			'slack_webhook'   => array( 'text' => $message ),
			'discord_webhook' => array(
				'content'          => $message,
				'allowed_mentions' => array( 'parse' => array() ),
			),
		);
		foreach ( $payloads as $key => $payload ) {
			$url = trim( (string) kanbanwp_get_setting( $key, '' ) );
			if ( '' === $url ) {
				continue;
			}
			wp_safe_remote_post(
				esc_url_raw( $url ),
				array(
					'method'   => 'POST',
					'timeout'  => 3,
					'blocking' => false,
					'headers'  => array( 'Content-Type' => 'application/json' ),
					'body'     => wp_json_encode( $payload ),
				)
			);
		}
	}

	/*
	--------------------------------------------------------------------- */
	/*
	Digests                                                                 */
	/* --------------------------------------------------------------------- */

	/**
	 * Schedule digest cron events according to settings.
	 */
	public static function maybe_schedule_digests() {
		if ( ! function_exists( 'kanbanwp_get_setting' ) ) {
			return;
		}
		$freq = kanbanwp_get_setting( 'digest_frequency', 'none' );
		$time = kanbanwp_get_setting( 'digest_time', '08:00' );
		if ( ! preg_match( '/^([01]\d|2[0-3]):([0-5]\d)$/', $time ) ) {
			$time = '08:00';
		}

		if ( 'daily' === $freq ) {
			if ( ! wp_next_scheduled( 'kanbanwp_daily_digest' ) ) {
				wp_schedule_event( self::next_time_today( $time ), 'daily', 'kanbanwp_daily_digest' );
			}
		} else {
			wp_clear_scheduled_hook( 'kanbanwp_daily_digest' );
		}

		if ( 'weekly' === $freq ) {
			if ( ! wp_next_scheduled( 'kanbanwp_weekly_digest' ) ) {
				wp_schedule_event( self::next_time_weekly( $time ), 'weekly', 'kanbanwp_weekly_digest' );
			}
		} else {
			wp_clear_scheduled_hook( 'kanbanwp_weekly_digest' );
		}
	}

	/**
	 * Reschedule digests when the digest frequency or time changes.
	 *
	 * @param mixed $old_value Previous settings.
	 * @param mixed $new_value New settings.
	 */
	public static function on_settings_updated( $old_value, $new_value ) {
		$keys = array( 'digest_frequency', 'digest_time' );
		foreach ( $keys as $key ) {
			if ( self::find_setting( $old_value, $key ) !== self::find_setting( $new_value, $key ) ) {
				wp_clear_scheduled_hook( 'kanbanwp_daily_digest' );
				wp_clear_scheduled_hook( 'kanbanwp_weekly_digest' );
				self::maybe_schedule_digests();
				return;
			}
		}
	}

	/**
	 * Find a flat key in a settings array (top level or one section deep).
	 *
	 * @param mixed  $settings Settings array.
	 * @param string $key      Key.
	 * @return mixed|null
	 */
	protected static function find_setting( $settings, $key ) {
		if ( ! is_array( $settings ) ) {
			return null;
		}
		if ( array_key_exists( $key, $settings ) ) {
			return $settings[ $key ];
		}
		foreach ( $settings as $section ) {
			if ( is_array( $section ) && array_key_exists( $key, $section ) ) {
				return $section[ $key ];
			}
		}
		return null;
	}

	/**
	 * Next timestamp today at HH:MM (site time), or tomorrow if passed.
	 *
	 * @param string $time HH:MM.
	 * @return int
	 */
	protected static function next_time_today( $time ) {
		$parts = explode( ':', $time );
		$now   = new DateTime( 'now', wp_timezone() );
		$next  = clone $now;
		$next->setTime( (int) $parts[0], (int) $parts[1], 0 );
		if ( $next <= $now ) {
			$next->modify( '+1 day' );
			$next->setTime( (int) $parts[0], (int) $parts[1], 0 );
		}
		return $next->getTimestamp();
	}

	/**
	 * Next Monday at HH:MM (site time); today when it is Monday and the time
	 * has not passed yet.
	 *
	 * @param string $time HH:MM.
	 * @return int
	 */
	protected static function next_time_weekly( $time ) {
		$parts = explode( ':', $time );
		$now   = new DateTime( 'now', wp_timezone() );
		$next  = clone $now;
		$next->setTime( (int) $parts[0], (int) $parts[1], 0 );
		$guard = 0;
		while ( ( '1' !== $next->format( 'N' ) || $next <= $now ) && $guard < 8 ) {
			$next->modify( '+1 day' );
			$next->setTime( (int) $parts[0], (int) $parts[1], 0 );
			++$guard;
		}
		return $next->getTimestamp();
	}

	/**
	 * Send the daily digest.
	 */
	public static function send_daily_digest() {
		self::send_digest( 'daily', DAY_IN_SECONDS );
	}

	/**
	 * Send the weekly digest.
	 */
	public static function send_weekly_digest() {
		self::send_digest( 'weekly', WEEK_IN_SECONDS );
	}

	/**
	 * Compile and send digests to board members.
	 *
	 * @param string $period 'daily'|'weekly'.
	 * @param int    $window Seconds of "recent" activity.
	 */
	protected static function send_digest( $period, $window ) {
		if ( ! function_exists( 'kanbanwp_get_setting' ) || ! kanbanwp_get_setting( 'email_notifications', true ) ) {
			return;
		}
		$user_ids = self::digest_recipients();
		if ( ! $user_ids ) {
			return;
		}
		$now = time();
		foreach ( $user_ids as $user_id ) {
			$user = get_userdata( $user_id );
			if ( ! $user ) {
				continue;
			}
			// Build the digest in the recipient's language.
			$switched = switch_to_user_locale( (int) $user_id );
			$lines    = self::digest_lines( $user_id, $now, $window );
			if ( $lines ) {
				$subject = 'daily' === $period ? __( '[KanbanWP] Your daily digest', 'kanbanwp' ) : __( '[KanbanWP] Your weekly digest', 'kanbanwp' );
				$body    = sprintf(
					/* translators: 1: name, 2: digest lines */
					__( "Hi %1\$s,\n\nHere is your KanbanWP digest:\n\n%2\$s\n— KanbanWP", 'kanbanwp' ),
					$user->display_name,
					implode( "\n", $lines )
				);
				wp_mail( $user->user_email, $subject, $body );
			}
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}

	/**
	 * Users who are members of any board.
	 *
	 * @return int[]
	 */
	protected static function digest_recipients() {
		$ids = array();
		if ( ! is_callable( array( 'KanbanWP_Board', 'all' ) ) || ! is_callable( array( 'KanbanWP_Member', 'for_board' ) ) ) {
			return $ids;
		}
		foreach ( (array) KanbanWP_Board::all() as $board ) {
			$board = kanbanwp_d_obj( $board );
			foreach ( (array) KanbanWP_Member::for_board( (int) $board->id ) as $member ) {
				$member = kanbanwp_d_obj( $member );
				if ( ! empty( $member->user_id ) ) {
					$ids[ (int) $member->user_id ] = true;
				}
			}
		}
		return array_keys( $ids );
	}

	/**
	 * Build digest lines for one user.
	 *
	 * @param int $user_id User ID.
	 * @param int $now     Current timestamp.
	 * @param int $window  Recent-activity window in seconds.
	 * @return string[]
	 */
	protected static function digest_lines( $user_id, $now, $window ) {
		$lines    = array();
		$user_id  = (int) $user_id;
		$today    = current_time( 'Y-m-d' );
		$week_end = gmdate( 'Y-m-d', strtotime( $today . ' +7 days' ) );
		if ( ! is_callable( array( 'KanbanWP_Board', 'all' ) ) || ! is_callable( array( 'KanbanWP_Task', 'for_board' ) ) ) {
			return $lines;
		}
		foreach ( (array) KanbanWP_Board::all() as $board ) {
			$board    = kanbanwp_d_obj( $board );
			$board_id = (int) $board->id;
			if ( ! KanbanWP_Capabilities::user_can_board( $user_id, $board_id, 'view' ) ) {
				continue;
			}
			$can_internal = KanbanWP_Capabilities::can_view_internal( $user_id, $board_id );
			// Only this user's tasks: the assignee filter runs in SQL.
			$task_args = array( 'assignee' => (int) $user_id );
			if ( ! $can_internal ) {
				$task_args['internal'] = 0;
			}
			$tasks = array();
			foreach ( (array) KanbanWP_Task::for_board( $board_id, $task_args ) as $task ) {
				$tasks[] = kanbanwp_d_obj( $task );
			}
			foreach ( $tasks as $task ) {
				if ( ! in_array( (string) $user_id, self::task_assignee_ids( $task ), true ) ) {
					continue;
				}
				if ( ! empty( $task->completed_at ) ) {
					continue;
				}
				// Due dates are site-local Y-m-d; overdue means before today.
				$due    = ! empty( $task->due_date ) ? substr( (string) $task->due_date, 0, 10 ) : '';
				$due_ts = '' !== $due ? strtotime( $due ) : 0;
				$title  = isset( $task->title ) ? $task->title : __( 'Untitled', 'kanbanwp' );
				$link   = self::board_url_for_user( $board_id, (int) $task->id, $user_id );
				if ( $due_ts && $due < $today ) {
					$lines[] = sprintf(
						/* translators: 1: task, 2: board, 3: link */
						__( 'OVERDUE: "%1$s" on "%2$s" — %3$s', 'kanbanwp' ),
						$title,
						self::board_name( $board_id ),
						$link
					);
				} elseif ( $due_ts && $due < $week_end ) {
					$lines[] = sprintf(
						/* translators: 1: task, 2: date, 3: board */
						__( 'Due %2$s: "%1$s" on "%3$s"', 'kanbanwp' ),
						$title,
						date_i18n( get_option( 'date_format' ), $due_ts ),
						self::board_name( $board_id )
					);
				}
			}
			// Recent comments on the user's tasks.
			if ( is_callable( array( 'KanbanWP_Comment', 'for_task' ) ) ) {
				foreach ( $tasks as $task ) {
					if ( ! in_array( (string) $user_id, self::task_assignee_ids( $task ), true ) ) {
						continue;
					}
					foreach ( (array) KanbanWP_Comment::for_task( (int) $task->id, $can_internal ) as $comment ) {
						$comment = kanbanwp_d_obj( $comment );
						// created_at is site-local time.
						$cts = ! empty( $comment->created_at ) ? (int) get_gmt_from_date( $comment->created_at, 'U' ) : 0;
						if ( $cts && $cts > $now - $window && (int) $comment->user_id !== $user_id ) {
							$lines[] = sprintf(
								/* translators: 1: user, 2: task */
								__( '%1$s commented on "%2$s"', 'kanbanwp' ),
								self::user_name( (int) $comment->user_id ),
								isset( $task->title ) ? $task->title : ''
							);
						}
					}
				}
			}
		}
		return array_slice( array_unique( $lines ), 0, 50 );
	}

	/*
	--------------------------------------------------------------------- */
	/*
	Admin bar + polling                                                     */
	/* --------------------------------------------------------------------- */

	/**
	 * Whether the current user gets the toolbar bell: plugin admins and
	 * members of at least one board. Other users never get notifications.
	 *
	 * @return bool
	 */
	protected static function shows_bell() {
		// Logged in, and still a user of this site.
		if ( ! current_user_can( 'kanbanwp_access' ) ) {
			return false;
		}
		if ( current_user_can( 'kanbanwp_manage' ) ) {
			return true;
		}
		return self::is_board_member( get_current_user_id() );
	}

	/**
	 * Whether a user is a member of at least one board (cached per request).
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	protected static function is_board_member( $user_id ) {
		static $cache = array();
		$user_id      = (int) $user_id;
		if ( ! $user_id || ! class_exists( 'KanbanWP_DB' ) ) {
			return false;
		}
		if ( ! isset( $cache[ $user_id ] ) ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table, indexed on user_id; cached per request above.
			$cache[ $user_id ] = (bool) $wpdb->get_var(
				$wpdb->prepare( 'SELECT 1 FROM %i WHERE user_id = %d LIMIT 1', KanbanWP_DB::table( 'board_members' ), $user_id )
			);
		}
		return $cache[ $user_id ];
	}

	/**
	 * Add the notifications bell to the admin bar.
	 *
	 * @param WP_Admin_Bar $bar Admin bar object.
	 */
	public static function admin_bar( $bar ) {
		if ( ! self::shows_bell() ) {
			return;
		}
		$user_id = get_current_user_id();
		$unread  = 0;
		if ( class_exists( 'KanbanWP_Notification' ) && is_callable( array( 'KanbanWP_Notification', 'unread_count' ) ) ) {
			$unread = (int) KanbanWP_Notification::unread_count( $user_id );
		}
		$title  = '<span class="kanbanwp-bell-label">' . esc_html__( 'KanbanWP', 'kanbanwp' ) . '</span>';
		$title .= ' <span class="kanbanwp-bell-count" data-count="' . esc_attr( (string) $unread ) . '"' . ( $unread ? '' : ' style="display:none"' ) . '>' . esc_html( number_format_i18n( $unread ) ) . '</span>';
		$bar->add_node(
			array(
				'id'    => 'kanbanwp-notifications',
				'title' => $title,
				// The boards screen needs kanbanwp_manage; for members the item only opens the menu.
				'href'  => current_user_can( 'kanbanwp_manage' ) ? esc_url( admin_url( 'admin.php?page=kanbanwp' ) ) : false,
				'meta'  => array( 'class' => 'kanbanwp-bell' ),
			)
		);
		if ( class_exists( 'KanbanWP_Notification' ) && is_callable( array( 'KanbanWP_Notification', 'for_user' ) ) ) {
			$latest = array_slice( (array) KanbanWP_Notification::for_user( $user_id, array( 'limit' => 5 ) ), 0, 5 );
			foreach ( $latest as $n ) {
				$n = kanbanwp_d_obj( $n );
				if ( empty( $n->id ) ) {
					continue;
				}
				$bar->add_node(
					array(
						'id'     => 'kanbanwp-notification-' . (int) $n->id,
						'parent' => 'kanbanwp-notifications',
						'title'  => esc_html( wp_trim_words( isset( $n->title ) ? $n->title : '', 10 ) ),
						'href'   => esc_url( self::link_for_user( isset( $n->link ) ? $n->link : '', $user_id ) ),
					)
				);
			}
		}
		$bar->add_node(
			array(
				'id'     => 'kanbanwp-notifications-read-all',
				'parent' => 'kanbanwp-notifications',
				'title'  => esc_html__( 'Mark all read', 'kanbanwp' ),
				'href'   => esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=kanbanwp_mark_all_read' ), 'kanbanwp_mark_all_read', 'kanbanwp_mark_all_read_nonce' ) ),
			)
		);
	}

	/**
	 * Enqueue the bell polling script on admin pages where the bell shows.
	 */
	public static function enqueue_js() {
		if ( ! is_admin_bar_showing() || ! self::shows_bell() ) {
			return;
		}
		wp_enqueue_script(
			'kanbanwp-notifications',
			kanbanwp_d_asset_url( 'assets/js/kanbanwp-notifications.js' ),
			array(),
			defined( 'KANBANWP_VERSION' ) ? KANBANWP_VERSION : '1.0.0',
			true
		);
		wp_localize_script(
			'kanbanwp-notifications',
			'kanbanwpNotifications',
			array(
				'restUrl' => esc_url_raw( rest_url( 'kanbanwp/v1' ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
			)
		);
	}

	/**
	 * Handle "mark all read" from the admin bar.
	 */
	public static function handle_mark_all_read() {
		check_admin_referer( 'kanbanwp_mark_all_read', 'kanbanwp_mark_all_read_nonce' );
		if ( ! current_user_can( 'kanbanwp_access' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'kanbanwp' ) );
		}
		if ( class_exists( 'KanbanWP_Notification' ) && is_callable( array( 'KanbanWP_Notification', 'mark_all_read' ) ) ) {
			KanbanWP_Notification::mark_all_read( get_current_user_id() );
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/*
	--------------------------------------------------------------------- */
	/*
	Helpers                                                                 */
	/* --------------------------------------------------------------------- */

	/**
	 * Display name of the current user (the actor).
	 *
	 * @return string
	 */
	protected static function actor_name() {
		return self::user_name( get_current_user_id() );
	}

	/**
	 * Display name of a user.
	 *
	 * @param int $user_id User ID.
	 * @return string
	 */
	protected static function user_name( $user_id ) {
		$user = get_userdata( (int) $user_id );
		if ( ! $user ) {
			return __( 'Someone', 'kanbanwp' );
		}
		return $user->display_name;
	}

	/**
	 * Board name.
	 *
	 * @param int $board_id Board ID.
	 * @return string
	 */
	protected static function board_name( $board_id ) {
		if ( is_callable( array( 'KanbanWP_Board', 'get' ) ) ) {
			$board = KanbanWP_Board::get( (int) $board_id );
			if ( $board && isset( $board->name ) && '' !== $board->name ) {
				return $board->name;
			}
		}
		return sprintf(
			/* translators: %d: board ID. */
			__( 'Board %d', 'kanbanwp' ),
			(int) $board_id
		);
	}

	/**
	 * Stage name.
	 *
	 * @param int $stage_id Stage ID.
	 * @return string
	 */
	protected static function stage_name( $stage_id ) {
		if ( is_callable( array( 'KanbanWP_Stage', 'get' ) ) ) {
			$stage = KanbanWP_Stage::get( (int) $stage_id );
			if ( $stage && isset( $stage->name ) ) {
				return $stage->name;
			}
		}
		return sprintf(
			/* translators: %d: stage ID */
			__( 'Stage %d', 'kanbanwp' ),
			(int) $stage_id
		);
	}
}

KanbanWP_Notifications::init();
