<?php
/**
 * Custom OpenAI-compatible provider client.
 *
 * Works with any service that speaks the OpenAI chat completions API at a
 * user-supplied base URL, e.g. OpenRouter (https://openrouter.ai/api/v1),
 * Together, Groq, Mistral, or a local Ollama / LM Studio server.
 *
 * POST {base_url}/chat/completions
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The plugin loader includes files alphabetically, so "custom" would load
// before its parent "openai".
require_once __DIR__ . '/class-kanbanwp-ai-openai.php';

class KanbanWP_AI_Custom extends KanbanWP_AI_OpenAI {

	/**
	 * Most OpenAI-compatible APIs accept max_tokens.
	 *
	 * @return string
	 */
	protected static function token_limit_param() {
		return 'max_tokens';
	}

	/**
	 * Base URL to use instead of the saved setting (connection test with
	 * not-yet-saved form values).
	 *
	 * @var string|null
	 */
	public static $base_url_override = null;

	/**
	 * Normalise a base URL: http(s) only, no trailing slash, and without a
	 * pasted "/chat/completions" suffix.
	 *
	 * @param string $url Raw URL.
	 * @return string Empty when invalid.
	 */
	public static function clean_base_url( $url ) {
		$url = esc_url_raw( trim( (string) $url ), array( 'http', 'https' ) );
		$url = untrailingslashit( $url );
		$url = preg_replace( '#/chat/completions$#', '', $url );
		return (string) $url;
	}

	/**
	 * Saved (or overridden) base URL, cleaned.
	 *
	 * Plain http and local hosts are allowed on purpose, for Ollama and
	 * LM Studio. Only users with kanbanwp_manage can set this URL. On
	 * multisite, requests to local hosts are blocked unless the network
	 * operator allows them (see KanbanWP_AI_Provider::allow_local_urls()).
	 *
	 * @return string
	 */
	protected static function base_url() {
		$base = null !== self::$base_url_override ? self::$base_url_override : kanbanwp_get_setting( 'ai_base_url', '' );
		return self::clean_base_url( $base );
	}

	/**
	 * @inheritDoc
	 */
	protected static function endpoint() {
		return self::base_url() . '/chat/completions';
	}

	/**
	 * OpenRouter uses these to attribute traffic. They carry the site URL and
	 * name, so they are sent to openrouter.ai only.
	 *
	 * @inheritDoc
	 */
	protected static function extra_headers() {
		$host = strtolower( (string) wp_parse_url( self::base_url(), PHP_URL_HOST ) );
		if ( 'openrouter.ai' !== $host && '.openrouter.ai' !== substr( $host, -14 ) ) {
			return array();
		}
		return array(
			'HTTP-Referer' => home_url(),
			'X-Title'      => get_bloginfo( 'name' ),
		);
	}

	/**
	 * @inheritDoc
	 */
	protected static function label() {
		return __( 'custom provider', 'kanbanwp' );
	}
}
