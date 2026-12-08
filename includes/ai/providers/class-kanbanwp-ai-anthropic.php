<?php
/**
 * Anthropic chat provider client.
 *
 * POST https://api.anthropic.com/v1/messages
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class KanbanWP_AI_Anthropic extends KanbanWP_AI_Provider {

	/**
	 * @inheritDoc
	 */
	public static function chat( $api_key, $model, $system, $messages, $max_tokens, $json_mode ) {
		$payload_messages = array();
		foreach ( self::normalise_messages( $messages ) as $m ) {
			$payload_messages[] = array(
				'role'    => $m['role'],
				'content' => array(
					array(
						'type' => 'text',
						'text' => $m['content'],
					),
				),
			);
		}

		if ( $json_mode ) {
			// Anthropic has no native JSON mode on this endpoint; instruct the model instead.
			$system = trim( $system . "\n\nRespond with valid JSON only. No prose, no markdown fences." );
		}

		$body = array(
			'model'      => $model,
			'max_tokens' => absint( $max_tokens ),
			'messages'   => $payload_messages,
		);
		if ( '' !== trim( $system ) ) {
			$body['system'] = $system;
		}

		$response = self::remote_post(
			'https://api.anthropic.com/v1/messages',
			array(
				'headers' => array(
					'x-api-key'         => $api_key,
					'anthropic-version' => '2023-06-01',
					'Content-Type'      => 'application/json',
				),
				'body'    => wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			return self::api_error_message( $response, 'Anthropic' );
		}

		$data    = json_decode( wp_remote_retrieve_body( $response ), true );
		$content = '';
		if ( isset( $data['content'] ) && is_array( $data['content'] ) ) {
			foreach ( $data['content'] as $block ) {
				if ( isset( $block['type'] ) && 'text' === $block['type'] && isset( $block['text'] ) ) {
					$content .= (string) $block['text'];
				}
			}
		}
		$usage = isset( $data['usage'] ) && is_array( $data['usage'] ) ? $data['usage'] : array();

		return array(
			'content'    => $content,
			'tokens_in'  => isset( $usage['input_tokens'] ) ? absint( $usage['input_tokens'] ) : 0,
			'tokens_out' => isset( $usage['output_tokens'] ) ? absint( $usage['output_tokens'] ) : 0,
			'model'      => isset( $data['model'] ) ? sanitize_text_field( $data['model'] ) : $model,
		);
	}
}
