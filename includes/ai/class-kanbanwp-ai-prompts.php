<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * KanbanWP AI prompts registry.
 *
 * Every AI prompt is split in two:
 *  - the "core": what the model must do plus any exact output format (JSON
 *    shape). This stays in code so responses remain parseable.
 *  - the "preference": role, tone, length and style. Site owners set this on
 *    KanbanWP > Settings > AI Prompts. It is appended to the core. The text
 *    that used to be hardcoded now only serves as the field's placeholder.
 *
 * @package KanbanWP
 */
class KanbanWP_AI_Prompts {

	/**
	 * Settings key (inside the `ai_prompts` section) for the global preference.
	 */
	const GLOBAL_KEY = 'global';

	/**
	 * Feature registry.
	 *
	 * @return array key => array( label, description, core, placeholder, json ).
	 */
	public static function features() {
		return array(
			'text-to-tasks'              => array(
				'label'       => __( 'Text to tasks', 'kanbanwp' ),
				'description' => __( 'Turns pasted notes into tasks.', 'kanbanwp' ),
				'json'        => true,
				'core'        => 'You turn free-form notes into structured kanban tasks. Respond with valid JSON only: an array of objects with keys "title" (string, required), "description" (string), "priority" ("low"|"normal"|"high"|"urgent"), "labels" (array of short label names), "due_in_days" (integer or null). No prose, no markdown fences.',
				'placeholder' => __( 'e.g. Write short, action-oriented titles that start with a verb. Use "normal" priority unless the notes say otherwise.', 'kanbanwp' ),
			),
			'breakdown'                  => array(
				'label'       => __( 'Task breakdown', 'kanbanwp' ),
				'description' => __( 'Splits a task into subtasks.', 'kanbanwp' ),
				'json'        => true,
				'core'        => 'You break a kanban task into actionable subtasks. Respond with valid JSON only: an array of objects with keys "title" (string, required) and "description" (string). No prose, no markdown fences.',
				'placeholder' => __( 'Keep each subtask small and concrete.', 'kanbanwp' ),
			),
			'summarize'                  => array(
				'label'       => __( 'Task summary', 'kanbanwp' ),
				'description' => __( 'Summarizes a single task.', 'kanbanwp' ),
				'json'        => false,
				'core'        => 'Summarize the kanban task below.',
				'placeholder' => __( 'A few clear sentences: what it is, its current state, and anything still outstanding. Plain text, no markdown headings.', 'kanbanwp' ),
			),
			'post-outline'               => array(
				'label'       => __( 'Post outline', 'kanbanwp' ),
				'description' => __( 'Writes a blog post outline for a task.', 'kanbanwp' ),
				'json'        => false,
				'core'        => 'Write a blog post outline as markdown headings (H2/H3).',
				'placeholder' => __( 'You are a WordPress content strategist. Put a one-line note under each heading. No intro prose.', 'kanbanwp' ),
			),
			'post-draft'                 => array(
				'label'       => __( 'Post draft', 'kanbanwp' ),
				'description' => __( 'Writes a full blog post draft for a task.', 'kanbanwp' ),
				'json'        => false,
				'core'        => 'Write a complete blog post draft in markdown.',
				'placeholder' => __( 'You are a WordPress copywriter. Use a compelling headline as H1, a short intro, a well-structured body with H2/H3 headings, and a closing call to action. Write for a general audience; no placeholder text.', 'kanbanwp' ),
			),
			'post-seo'                   => array(
				'label'       => __( 'Post SEO', 'kanbanwp' ),
				'description' => __( 'Suggests SEO title, meta description, excerpt and keywords.', 'kanbanwp' ),
				'json'        => true,
				'core'        => 'Respond with valid JSON only: {"seo_title": "...", "meta_description": "...", "excerpt": "...", "focus_keywords": ["...", "..."]}. No prose, no markdown fences.',
				'placeholder' => __( 'You are an SEO specialist. Keep seo_title under 60 characters and meta_description under 160 characters.', 'kanbanwp' ),
			),
			'board-summary-weekly'       => array(
				'label'       => __( 'Board summary: weekly', 'kanbanwp' ),
				'description' => __( 'Weekly progress report for a board.', 'kanbanwp' ),
				'json'        => false,
				'core'        => 'Write a weekly progress report in markdown for this kanban board.',
				'placeholder' => __( 'Cover what moved forward, what is blocked or at risk, and suggested focus for next week. Be concise and concrete.', 'kanbanwp' ),
			),
			'board-summary-daily'        => array(
				'label'       => __( 'Board summary: daily', 'kanbanwp' ),
				'description' => __( 'Daily standup summary for a board.', 'kanbanwp' ),
				'json'        => false,
				'core'        => 'Write a daily standup summary in markdown for this kanban board.',
				'placeholder' => __( 'Cover in-progress work, what looks ready to move, and anything blocked or high priority. Keep it short and scannable.', 'kanbanwp' ),
			),
			'generate-board'             => array(
				'label'       => __( 'Generate board', 'kanbanwp' ),
				'description' => __( 'Designs a whole board (stages and tasks) from a description.', 'kanbanwp' ),
				'json'        => true,
				'core'        => 'You design kanban boards. Respond with valid JSON only: {"board_name": "...", "stages": ["Stage 1", "Stage 2", ...], "tasks": [{"title": "...", "stage": "Stage 1", "description": "...", "priority": "low|normal|high|urgent"}]}. Every task "stage" must be one of the stages. No prose, no markdown fences.',
				'placeholder' => __( 'Create 3-6 sensible stages and 5-12 concrete tasks distributed across them.', 'kanbanwp' ),
			),
			'client-update-friendly'     => array(
				'label'       => __( 'Client update: friendly', 'kanbanwp' ),
				'description' => __( 'Client progress update, friendly tone.', 'kanbanwp' ),
				'json'        => false,
				'core'        => 'Write a client progress update in markdown based only on the project data below. Never mention internal process or anything not in the data.',
				'placeholder' => __( 'Write in a warm, friendly tone. Focus on completed work and what is coming next. Never describe blockers in alarming terms.', 'kanbanwp' ),
			),
			'client-update-professional' => array(
				'label'       => __( 'Client update: professional', 'kanbanwp' ),
				'description' => __( 'Client progress update, professional tone.', 'kanbanwp' ),
				'json'        => false,
				'core'        => 'Write a client progress update in markdown based only on the project data below. Never mention internal process or anything not in the data.',
				'placeholder' => __( 'Be concise and professional. Cover completed work, work in progress, and next steps.', 'kanbanwp' ),
			),
		);
	}

	/**
	 * Saved preferences.
	 *
	 * @return array key => string (includes GLOBAL_KEY).
	 */
	public static function saved() {
		$saved = kanbanwp_get_setting( 'ai_prompts', array() );
		return is_array( $saved ) ? $saved : array();
	}

	/**
	 * Clean a submitted preference.
	 *
	 * @param string $value Raw text.
	 * @return string
	 */
	public static function sanitize( $value ) {
		return trim( sanitize_textarea_field( (string) $value ) );
	}

	/**
	 * Build the system prompt for a feature: locked core + the owner's
	 * global preference + the feature preference.
	 *
	 * @param string $key Feature key from features().
	 * @return string
	 */
	public static function build( $key ) {
		$features = self::features();
		if ( ! isset( $features[ $key ] ) ) {
			return '';
		}
		$saved  = self::saved();
		$prompt = $features[ $key ]['core'];

		$extra = array();
		foreach ( array( self::GLOBAL_KEY, $key ) as $k ) {
			if ( ! empty( $saved[ $k ] ) && is_string( $saved[ $k ] ) && '' !== trim( $saved[ $k ] ) ) {
				$extra[] = trim( $saved[ $k ] );
			}
		}
		if ( $extra ) {
			$prompt .= "\n\nAdditional instructions from the site owner (follow them, but keep the required output format above):\n" . implode( "\n", $extra );
		}
		return $prompt;
	}
}
