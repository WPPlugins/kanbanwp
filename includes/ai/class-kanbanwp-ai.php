<?php
/**
 * KanbanWP AI gateway.
 *
 * Central entry point for every AI feature in KanbanWP. It enforces, in order:
 *
 *  1. Configuration  - a provider and API key must be saved in settings.
 *  2. Permission     - the user's roles must intersect `ai_allowed_roles`,
 *                      or the user must be a plugin admin.
 *  3. Token budget   - the user's monthly token usage must be below
 *                      `ai_monthly_token_cap` (0 = unlimited).
 *
 * Then it delegates to the provider client and logs usage via
 * KanbanWP_AI_Usage::log().
 *
 * API keys are never exposed to the client, never logged and never rendered
 * in HTML. They only ever travel inside server-side wp_remote_post() calls.
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Base class shared by the provider clients.
 */
abstract class KanbanWP_AI_Provider {

	/**
	 * Send a chat request to the provider.
	 *
	 * @param string $api_key    Provider API key (server-side only).
	 * @param string $model      Model identifier.
	 * @param string $system     System prompt (may be empty).
	 * @param array  $messages   List of array( 'role' => 'user|assistant', 'content' => string ).
	 * @param int    $max_tokens Max completion tokens.
	 * @param bool   $json_mode  Whether to request a JSON response.
	 * @return array|WP_Error array( 'content' => string, 'tokens_in' => int, 'tokens_out' => int, 'model' => string ).
	 */
	abstract public static function chat( $api_key, $model, $system, $messages, $max_tokens, $json_mode );

	/**
	 * Wrapper around wp_remote_post with a generous timeout for LLM calls.
	 *
	 * Local and private addresses (Ollama, LM Studio) are allowed only when
	 * allow_local_urls() says so. Otherwise the request goes through
	 * wp_safe_remote_post(), which blocks private, loopback and link-local
	 * addresses after DNS resolution and on every redirect.
	 *
	 * @param string $url  Endpoint URL.
	 * @param array  $args wp_remote_post() args.
	 * @return array|WP_Error
	 */
	protected static function remote_post( $url, $args ) {
		$args = wp_parse_args(
			$args,
			array(
				'timeout' => 60,
				'headers' => array(),
			)
		);
		if ( self::allow_local_urls() ) {
			// Don't follow redirects to another host.
			$args['redirection'] = 0;
			return wp_remote_post( $url, $args );
		}
		$args['reject_unsafe_urls'] = true;
		return wp_safe_remote_post( $url, $args );
	}

	/**
	 * Whether the AI base URL may point at this server or the local network.
	 *
	 * On a single site the plugin admin runs the server, so yes. On
	 * multisite each site's administrator can set the URL, so only when the
	 * network operator allows it with the KANBANWP_AI_ALLOW_LOCAL_URLS
	 * constant or the kanbanwp_ai_allow_local_urls filter.
	 *
	 * @return bool
	 */
	public static function allow_local_urls() {
		$allow = ! is_multisite() || ( defined( 'KANBANWP_AI_ALLOW_LOCAL_URLS' ) && KANBANWP_AI_ALLOW_LOCAL_URLS );
		/**
		 * Filters whether AI requests may go to local or private addresses.
		 *
		 * @param bool $allow Default true on single site, false on multisite.
		 */
		return (bool) apply_filters( 'kanbanwp_ai_allow_local_urls', $allow );
	}

	/**
	 * Build a WP_Error from a provider HTTP error response.
	 *
	 * Surfaces the provider's message while making sure nothing that looks
	 * like an API key ever leaves the server inside an error.
	 *
	 * @param array  $response       wp_remote_post() response.
	 * @param string $provider_label Human readable provider name.
	 * @return WP_Error
	 */
	protected static function api_error_message( $response, $provider_label ) {
		$code    = (int) wp_remote_retrieve_response_code( $response );
		$data    = json_decode( wp_remote_retrieve_body( $response ), true );
		$message = '';
		if ( is_array( $data ) ) {
			if ( isset( $data['error']['message'] ) ) {
				$message = (string) $data['error']['message'];
			} elseif ( isset( $data['error'] ) && is_string( $data['error'] ) ) {
				$message = $data['error'];
			} elseif ( isset( $data['message'] ) ) {
				$message = (string) $data['message'];
			}
		}
		// Redact anything that looks like a key before it can leak into logs/UI.
		$message = preg_replace( '/sk-[A-Za-z0-9\-_]{4,}/', '[redacted]', $message );
		$message = preg_replace( '/[A-Za-z0-9\-_]{32,}/', '[redacted]', $message );
		if ( '' === trim( $message ) ) {
			$message = sprintf(
				/* translators: %1$s: provider name, %2$d: HTTP status code */
				__( 'The %1$s API returned HTTP %2$d.', 'kanbanwp' ),
				$provider_label,
				$code
			);
		}
		return new WP_Error(
			'kanbanwp_ai_api_error',
			$message,
			array(
				'status'    => 502,
				'http_code' => $code,
			)
		);
	}

	/**
	 * Normalise role names to the user/assistant pair every provider understands.
	 *
	 * @param array $messages Raw messages.
	 * @return array
	 */
	protected static function normalise_messages( $messages ) {
		$out = array();
		foreach ( (array) $messages as $m ) {
			if ( ! is_array( $m ) || ! isset( $m['content'] ) ) {
				continue;
			}
			$role  = isset( $m['role'] ) ? $m['role'] : 'user';
			$role  = ( 'assistant' === $role ) ? 'assistant' : 'user';
			$out[] = array(
				'role'    => $role,
				'content' => (string) $m['content'],
			);
		}
		return $out;
	}
}

/**
 * Main AI gateway.
 */
class KanbanWP_AI {

	/**
	 * Map of provider key => client class.
	 *
	 * @return array
	 */
	public static function providers() {
		return array(
			'openai'    => 'KanbanWP_AI_OpenAI',
			'anthropic' => 'KanbanWP_AI_Anthropic',
			'gemini'    => 'KanbanWP_AI_Gemini',
			'custom'    => 'KanbanWP_AI_Custom',
		);
	}

	/**
	 * Currently selected provider key.
	 *
	 * @return string
	 */
	public static function current_provider() {
		$provider  = sanitize_key( (string) kanbanwp_get_setting( 'ai_provider', 'openai' ) );
		$providers = self::providers();
		return isset( $providers[ $provider ] ) ? $provider : 'openai';
	}

	/**
	 * Whether AI is configured (provider + a readable API key present).
	 *
	 * @return bool
	 */
	public static function is_configured() {
		$key = trim( self::api_key() );
		if ( '' === $key ) {
			return false;
		}
		if ( 'custom' === self::current_provider() ) {
			// A custom provider has no built-in endpoint or default model.
			$base = KanbanWP_AI_Custom::clean_base_url( kanbanwp_get_setting( 'ai_base_url', '' ) );
			return '' !== $base && '' !== trim( (string) kanbanwp_get_setting( 'ai_model', '' ) );
		}
		return true;
	}

	/**
	 * Whether a key is saved but can no longer be decrypted (for example the
	 * site's auth salt changed or the site was migrated).
	 *
	 * @return bool
	 */
	public static function key_needs_reentry() {
		$stored = (string) kanbanwp_get_setting( 'ai_api_key', '' );
		return '' !== $stored && '' === trim( self::decrypt_key( $stored ) );
	}

	/**
	 * Why AI cannot run right now, or null when it is configured.
	 *
	 * @return WP_Error|null
	 */
	public static function config_error() {
		if ( self::key_needs_reentry() ) {
			return new WP_Error(
				'kanbanwp_ai_key_unreadable',
				__( 'The saved AI API key can no longer be read, usually because the site was moved or its security keys changed. An administrator needs to enter the API key again in KanbanWP > Settings > AI.', 'kanbanwp' ),
				array( 'status' => 503 )
			);
		}
		if ( ! self::is_configured() ) {
			return new WP_Error(
				'kanbanwp_ai_not_configured',
				__( 'AI is not configured. Add a provider API key in KanbanWP settings (a custom provider also needs a base URL and a model).', 'kanbanwp' ),
				array( 'status' => 503 )
			);
		}
		return null;
	}

	/**
	 * Whether a user can use AI features right now: AI is configured with a
	 * readable key and the user passes the same role check the /ai/* routes
	 * use (board access is checked per request by those routes).
	 *
	 * @param int $user_id User ID. Default current user.
	 * @return bool
	 */
	public static function user_can_use( $user_id = 0 ) {
		$user_id = $user_id ? absint( $user_id ) : get_current_user_id();
		return $user_id && self::is_configured() && self::user_allowed( $user_id );
	}

	/**
	 * Whether a user may use AI features.
	 *
	 * The user's roles must intersect the `ai_allowed_roles` setting, or the
	 * user must be a plugin admin. Filterable via `kanbanwp_ai_allowed`.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function user_allowed( $user_id ) {
		$user_id = absint( $user_id );
		if ( ! $user_id ) {
			return false;
		}
		$filtered = apply_filters( 'kanbanwp_ai_allowed', null, $user_id );
		if ( null !== $filtered ) {
			return (bool) $filtered;
		}
		if ( class_exists( 'KanbanWP_Capabilities' ) && KanbanWP_Capabilities::is_plugin_admin( $user_id ) ) {
			return true;
		}
		$roles = (array) kanbanwp_get_setting( 'ai_allowed_roles', array( 'administrator' ) );
		$user  = get_userdata( $user_id );
		if ( ! $user ) {
			return false;
		}
		return (bool) array_intersect( (array) $user->roles, $roles );
	}

	/**
	 * Check the user's monthly token budget.
	 *
	 * @param int $user_id  User ID.
	 * @param int $estimate Tokens the next request may use (prompt estimate
	 *                      plus max_tokens). The request is refused when it
	 *                      would take the user over the cap.
	 * @return true|WP_Error True when within budget (or unlimited), WP_Error when the cap is reached.
	 */
	public static function check_cap( $user_id, $estimate = 0 ) {
		$cap = absint( kanbanwp_get_setting( 'ai_monthly_token_cap', 0 ) );
		if ( $cap <= 0 ) {
			return true; // Unlimited.
		}
		$used = 0;
		if ( class_exists( 'KanbanWP_AI_Usage' ) ) {
			// month_total() returns array( 'in' => int, 'out' => int, 'total' => int ).
			$totals = KanbanWP_AI_Usage::month_total( $user_id );
			$used   = isset( $totals['total'] ) ? absint( $totals['total'] ) : 0;
		}
		if ( $used >= $cap ) {
			return new WP_Error(
				'kanbanwp_ai_cap_reached',
				__( 'Your monthly AI token budget has been reached.', 'kanbanwp' ),
				array( 'status' => 429 )
			);
		}
		if ( $used + absint( $estimate ) > $cap ) {
			return new WP_Error(
				'kanbanwp_ai_cap_reached',
				__( 'This request is larger than what is left of your monthly AI token budget. Try a shorter text.', 'kanbanwp' ),
				array( 'status' => 429 )
			);
		}
		return true;
	}

	/**
	 * Rough upper estimate of the tokens a request may use: about one token
	 * per 3 bytes of prompt, plus the reply limit.
	 *
	 * @param string $system     System prompt.
	 * @param array  $messages   Messages.
	 * @param int    $max_tokens Reply limit.
	 * @return int
	 */
	public static function estimate_tokens( $system, $messages, $max_tokens ) {
		$bytes = strlen( (string) $system );
		foreach ( (array) $messages as $m ) {
			$bytes += strlen( (string) ( isset( $m['content'] ) ? $m['content'] : '' ) );
		}
		return (int) ceil( $bytes / 3 ) + absint( $max_tokens );
	}

	/**
	 * Remaining monthly tokens for a user (PHP_INT_MAX when unlimited).
	 *
	 * @param int $user_id User ID.
	 * @return int
	 */
	public static function remaining( $user_id ) {
		$cap = absint( kanbanwp_get_setting( 'ai_monthly_token_cap', 0 ) );
		if ( $cap <= 0 ) {
			return PHP_INT_MAX;
		}
		$used = 0;
		if ( class_exists( 'KanbanWP_AI_Usage' ) ) {
			$totals = KanbanWP_AI_Usage::month_total( $user_id );
			$used   = isset( $totals['total'] ) ? absint( $totals['total'] ) : 0;
		}
		return max( 0, $cap - $used );
	}

	/**
	 * Encrypt an API key for storage (AES-256-CBC, key derived from the site's auth salt).
	 *
	 * Falls back to the plain value when OpenSSL is unavailable.
	 *
	 * @param string $plain Plain API key.
	 * @return string
	 */
	public static function encrypt_key( $plain ) {
		$plain = (string) $plain;
		if ( '' === $plain || ! function_exists( 'openssl_encrypt' ) ) {
			return $plain;
		}
		$iv     = random_bytes( 16 );
		$cipher = openssl_encrypt( $plain, 'aes-256-cbc', hash( 'sha256', wp_salt( 'auth' ), true ), OPENSSL_RAW_DATA, $iv );
		return false === $cipher ? $plain : 'enc:' . base64_encode( $iv . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Decrypt a stored API key. Values saved before encryption pass through.
	 *
	 * Returns '' when the salts changed since the key was saved.
	 *
	 * @param string $stored Stored value.
	 * @return string
	 */
	public static function decrypt_key( $stored ) {
		$stored = (string) $stored;
		if ( 0 !== strpos( $stored, 'enc:' ) ) {
			return $stored;
		}
		$raw = base64_decode( substr( $stored, 4 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw || strlen( $raw ) <= 16 || ! function_exists( 'openssl_decrypt' ) ) {
			return '';
		}
		$plain = openssl_decrypt( substr( $raw, 16 ), 'aes-256-cbc', hash( 'sha256', wp_salt( 'auth' ), true ), OPENSSL_RAW_DATA, substr( $raw, 0, 16 ) );
		return false === $plain ? '' : $plain;
	}

	/**
	 * The saved API key, decrypted.
	 *
	 * @return string
	 */
	public static function api_key() {
		return self::decrypt_key( kanbanwp_get_setting( 'ai_api_key', '' ) );
	}

	/**
	 * Default model per provider.
	 *
	 * @param string $provider Provider key.
	 * @return string
	 */
	public static function default_model_for( $provider ) {
		$map = array(
			'openai'    => 'gpt-6-luna',
			'anthropic' => 'claude-haiku-5-5',
			'gemini'    => 'gemini-3.6-flash',
			'custom'    => '',
		);
		return isset( $map[ $provider ] ) ? $map[ $provider ] : $map['openai'];
	}

	/**
	 * Currently effective model (setting override or provider default).
	 *
	 * @return string
	 */
	public static function current_model() {
		$model = trim( (string) kanbanwp_get_setting( 'ai_model', '' ) );
		if ( '' !== $model ) {
			return $model;
		}
		return self::default_model_for( self::current_provider() );
	}

	/**
	 * Send a chat request through the configured provider.
	 *
	 * Enforces configuration, per-user permission and token cap, delegates to
	 * the provider client, then logs usage.
	 *
	 * @param array $messages List of array( 'role' => 'system|user|assistant', 'content' => string ).
	 * @param array $args {
	 *     @type int    $user_id    Acting user. Default current user.
	 *     @type int    $board_id   Board context for usage logging. Default 0.
	 *     @type string $feature    Feature slug for usage logging. Default 'chat'.
	 *     @type int    $max_tokens Max completion tokens. Default 2000.
	 *     @type bool   $json       Request a JSON response. Default false.
	 *     @type string $system     Extra system prompt (filtered via `kanbanwp_ai_system_prompt`).
	 * }
	 * @return array|WP_Error array( 'content' => string, 'tokens_in' => int, 'tokens_out' => int, 'model' => string ).
	 */
	public static function chat( $messages, $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'user_id'    => get_current_user_id(),
				'board_id'   => 0,
				'feature'    => 'chat',
				'max_tokens' => 2000,
				'json'       => false,
				'system'     => '',
			)
		);

		$config_error = self::config_error();
		if ( $config_error ) {
			return $config_error;
		}

		if ( ! self::user_allowed( $args['user_id'] ) ) {
			return new WP_Error(
				'kanbanwp_ai_forbidden',
				__( 'You are not allowed to use AI features.', 'kanbanwp' ),
				array( 'status' => 403 )
			);
		}

		// Quick check before building the prompt; the size check follows.
		$cap_check = self::check_cap( $args['user_id'] );
		if ( is_wp_error( $cap_check ) ) {
			return $cap_check;
		}

		$provider  = self::current_provider();
		$providers = self::providers();
		$class     = $providers[ $provider ];
		if ( ! class_exists( $class ) ) {
			// Providers live one level deeper than the plugin loader scans;
			// load the needed one on demand.
			if ( defined( 'KANBANWP_PATH' ) ) {
				$provider_file = KANBANWP_PATH . 'includes/ai/providers/class-kanbanwp-ai-' . $provider . '.php';
				if ( file_exists( $provider_file ) ) {
					require_once $provider_file;
				}
			}
		}
		if ( ! class_exists( $class ) ) {
			return new WP_Error(
				'kanbanwp_ai_provider_missing',
				sprintf(
					/* translators: %s: provider name */
					__( 'The AI provider client (%s) is not loaded.', 'kanbanwp' ),
					$provider
				),
				array( 'status' => 500 )
			);
		}

		$api_key = self::api_key();
		$model   = self::current_model();

		// Split any system messages out; providers handle them natively.
		$system = (string) apply_filters( 'kanbanwp_ai_system_prompt', (string) $args['system'], $args );
		$clean  = array();
		foreach ( (array) $messages as $m ) {
			if ( ! is_array( $m ) || ! isset( $m['content'] ) ) {
				continue;
			}
			if ( isset( $m['role'] ) && 'system' === $m['role'] ) {
				$system .= ( '' !== $system ? "\n\n" : '' ) . (string) $m['content'];
				continue;
			}
			$clean[] = $m;
		}

		// Count the size of this request against the cap, and reserve it in
		// the usage log before the call, so parallel requests see it and a
		// call that times out after the provider billed it still counts.
		$estimate  = self::estimate_tokens( $system, $clean, absint( $args['max_tokens'] ) );
		$cap_check = self::check_cap( $args['user_id'], $estimate );
		if ( is_wp_error( $cap_check ) ) {
			return $cap_check;
		}
		$reservation = 0;
		if ( class_exists( 'KanbanWP_AI_Usage' ) ) {
			$reservation = KanbanWP_AI_Usage::log(
				absint( $args['user_id'] ),
				absint( $args['board_id'] ),
				sanitize_key( $args['feature'] ),
				$provider,
				$model,
				$estimate,
				0
			);
			$reservation = is_wp_error( $reservation ) ? 0 : (int) $reservation;
		}

		$result = $class::chat( $api_key, $model, $system, $clean, absint( $args['max_tokens'] ), (bool) $args['json'] );
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			// The provider answered with an error, so it didn't bill the
			// request: drop the reservation. A transport failure keeps it.
			if ( $reservation && is_array( $data ) && ! empty( $data['status'] ) ) {
				KanbanWP_AI_Usage::delete( $reservation );
			}
			if ( ! is_array( $data ) || empty( $data['status'] ) ) {
				// Transport failure (timeout, DNS, TLS): report it as a provider error, not a server crash.
				return new WP_Error(
					'kanbanwp_ai_request_failed',
					sprintf(
						/* translators: %s: transport error message */
						__( 'Could not reach the AI provider: %s', 'kanbanwp' ),
						$result->get_error_message()
					),
					array( 'status' => 502 )
				);
			}
			return $result;
		}

		if ( $reservation ) {
			KanbanWP_AI_Usage::set_tokens(
				$reservation,
				isset( $result['tokens_in'] ) ? absint( $result['tokens_in'] ) : 0,
				isset( $result['tokens_out'] ) ? absint( $result['tokens_out'] ) : 0,
				isset( $result['model'] ) ? (string) $result['model'] : ''
			);
		}

		return $result;
	}

	/**
	 * Check provider credentials with a tiny request.
	 *
	 * Uses the given values (so unsaved form input can be tested). Bypasses
	 * the token cap and usage log; it costs a few tokens at most.
	 *
	 * @param string $provider Provider key.
	 * @param string $api_key  API key.
	 * @param string $model    Model (empty = provider default).
	 * @param string $base_url Base URL (custom provider only).
	 * @return array|WP_Error array( 'model' => string, 'reply' => string ).
	 */
	public static function test_connection( $provider, $api_key, $model, $base_url ) {
		$providers = self::providers();
		if ( ! isset( $providers[ $provider ] ) ) {
			$provider = 'openai';
		}
		if ( '' === trim( $api_key ) ) {
			return new WP_Error( 'kanbanwp_ai_no_key', __( 'Enter an API key first.', 'kanbanwp' ) );
		}
		$model = trim( $model );
		if ( '' === $model ) {
			$model = self::default_model_for( $provider );
		}
		if ( 'custom' === $provider ) {
			$base_url = KanbanWP_AI_Custom::clean_base_url( $base_url );
			if ( '' === $base_url ) {
				return new WP_Error( 'kanbanwp_ai_no_base_url', __( 'Enter a valid base URL (http or https).', 'kanbanwp' ) );
			}
			if ( '' === $model ) {
				return new WP_Error( 'kanbanwp_ai_no_model', __( 'A custom provider needs a model name.', 'kanbanwp' ) );
			}
		}

		$class = $providers[ $provider ];
		if ( ! class_exists( $class ) && defined( 'KANBANWP_PATH' ) ) {
			$file = KANBANWP_PATH . 'includes/ai/providers/class-kanbanwp-ai-' . $provider . '.php';
			if ( file_exists( $file ) ) {
				require_once $file;
			}
		}
		if ( ! class_exists( $class ) ) {
			return new WP_Error( 'kanbanwp_ai_provider_missing', __( 'The AI provider client is not loaded.', 'kanbanwp' ) );
		}

		if ( 'custom' === $provider ) {
			KanbanWP_AI_Custom::$base_url_override = $base_url;
		}
		$result                                = $class::chat(
			$api_key,
			$model,
			'',
			array(
				array(
					'role'    => 'user',
					'content' => 'Reply with the single word: ok',
				),
			),
			16,
			false
		);
		KanbanWP_AI_Custom::$base_url_override = null;

		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return array(
			'model' => isset( $result['model'] ) && '' !== $result['model'] ? $result['model'] : $model,
			'reply' => isset( $result['content'] ) ? trim( (string) $result['content'] ) : '',
		);
	}

	/**
	 * Convenience wrapper: one system prompt + one user prompt.
	 *
	 * @param string $system     System prompt.
	 * @param string $user_text  User prompt.
	 * @param array  $args       Same args as chat().
	 * @return string|WP_Error Response content.
	 */
	public static function complete( $system, $user_text, $args = array() ) {
		$result = self::chat(
			array(
				array(
					'role'    => 'user',
					'content' => (string) $user_text,
				),
			),
			wp_parse_args( $args, array( 'system' => $system ) )
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return isset( $result['content'] ) ? $result['content'] : '';
	}

	/**
	 * Extract a JSON value from model output (tolerates ```json fences and prose).
	 *
	 * @param string $text Raw model output.
	 * @return array|null Decoded array or null on failure.
	 */
	public static function extract_json( $text ) {
		$text = trim( (string) $text );
		if ( preg_match( '/```(?:json)?\s*([\s\S]*?)```/i', $text, $m ) ) {
			$text = trim( $m[1] );
		}
		$decoded = json_decode( $text, true );
		if ( is_array( $decoded ) ) {
			return $decoded;
		}
		// Fall back to the largest {...} / [...] span in the text.
		$start_brace   = strpos( $text, '{' );
		$start_bracket = strpos( $text, '[' );
		if ( false === $start_brace && false === $start_bracket ) {
			return null;
		}
		if ( false === $start_brace ) {
			$start = $start_bracket;
			$end   = strrpos( $text, ']' );
		} elseif ( false === $start_bracket ) {
			$start = $start_brace;
			$end   = strrpos( $text, '}' );
		} elseif ( $start_brace < $start_bracket ) {
			$start = $start_brace;
			$end   = strrpos( $text, '}' );
		} else {
			$start = $start_bracket;
			$end   = strrpos( $text, ']' );
		}
		if ( false === $end || $end <= $start ) {
			return null;
		}
		$decoded = json_decode( substr( $text, $start, $end - $start + 1 ), true );
		return is_array( $decoded ) ? $decoded : null;
	}

	/**
	 * Resolve the ai_usage database table name.
	 *
	 * Uses the shared KanbanWP_DB::table() helper (the table is
	 * `{prefix}kwp_ai_usage`).
	 *
	 * @return string
	 */
	public static function usage_table() {
		if ( class_exists( 'KanbanWP_DB' ) && method_exists( 'KanbanWP_DB', 'table' ) ) {
			return KanbanWP_DB::table( 'ai_usage' );
		}
		global $wpdb;
		return $wpdb->prefix . 'kwp_ai_usage';
	}
}
