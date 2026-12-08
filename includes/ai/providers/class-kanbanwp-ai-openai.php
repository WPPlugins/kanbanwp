<?php
/**
 * OpenAI chat provider client.
 *
 * POST https://api.openai.com/v1/chat/completions
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class KanbanWP_AI_OpenAI extends KanbanWP_AI_Provider {

	/**
	 * Chat completions endpoint. Overridden by OpenAI-compatible providers.
	 *
	 * @return string
	 */
	protected static function endpoint() {
		return 'https://api.openai.com/v1/chat/completions';
	}

	/**
	 * Extra request headers. Overridden by OpenAI-compatible providers.
	 *
	 * @return array
	 */
	protected static function extra_headers() {
		return array();
	}

	/**
	 * Request field that caps the reply length.
	 *
	 * @return string
	 */
	protected static function token_limit_param() {
		return 'max_completion_tokens';
	}

	/**
	 * Provider name used in error messages.
	 *
	 * @return string
	 */
	protected static function label() {
		return 'OpenAI';
	}

	/**
	 * @inheritDoc
	 */
	public static function chat( $api_key, $model, $system, $messages, $max_tokens, $json_mode ) {
		$payload_messages = array();
		if ( '' !== trim( $system ) ) {
			$payload_messages[] = array(
				'role'    => 'system',
				'content' => $system,
			);
		}
		foreach ( self::normalise_messages( $messages ) as $m ) {
			$payload_messages[] = $m;
		}

		$body = array(
			'model'    => $model,
			'messages' => $payload_messages,
		);
		// OpenAI's newer models reject max_tokens; OpenAI-compatible APIs often only know max_tokens.
		$body[ static::token_limit_param() ] = absint( $max_tokens );
		if ( $json_mode ) {
			$body['response_format'] = array( 'type' => 'json_object' );
		}

		$response = self::remote_post(
			static::endpoint(),
			array(
				'headers' => array_merge(
					static::extra_headers(),
					array(
						'Authorization' => 'Bearer ' . $api_key,
						'Content-Type'  => 'application/json',
					)
				),
				'body'    => wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			return self::api_error_message( $response, static::label() );
		}

		$data    = json_decode( wp_remote_retrieve_body( $response ), true );
		$content = isset( $data['choices'][0]['message']['content'] ) ? (string) $data['choices'][0]['message']['content'] : '';
		$usage   = isset( $data['usage'] ) && is_array( $data['usage'] ) ? $data['usage'] : array();

		return array(
			'content'    => $content,
			'tokens_in'  => isset( $usage['prompt_tokens'] ) ? absint( $usage['prompt_tokens'] ) : 0,
			'tokens_out' => isset( $usage['completion_tokens'] ) ? absint( $usage['completion_tokens'] ) : 0,
			'model'      => isset( $data['model'] ) ? sanitize_text_field( $data['model'] ) : $model,
		);
	}
}
