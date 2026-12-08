<?php
/**
 * Google Gemini chat provider client.
 *
 * POST https://generativelanguage.googleapis.com/v1beta/models/{model}:generateContent
 *
 * @package KanbanWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class KanbanWP_AI_Gemini extends KanbanWP_AI_Provider {

	/**
	 * @inheritDoc
	 */
	public static function chat( $api_key, $model, $system, $messages, $max_tokens, $json_mode ) {
		$contents = array();
		foreach ( self::normalise_messages( $messages ) as $m ) {
			$contents[] = array(
				// Gemini uses "model" for the assistant role.
				'role'  => ( 'assistant' === $m['role'] ) ? 'model' : 'user',
				'parts' => array(
					array( 'text' => $m['content'] ),
				),
			);
		}

		$body = array(
			'contents'         => $contents,
			'generationConfig' => array(
				'maxOutputTokens' => absint( $max_tokens ),
			),
		);
		if ( '' !== trim( $system ) ) {
			$body['systemInstruction'] = array(
				'parts' => array(
					array( 'text' => $system ),
				),
			);
		}
		if ( $json_mode ) {
			$body['generationConfig']['responseMimeType'] = 'application/json';
		}

		$url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode( $model ) . ':generateContent';

		$response = self::remote_post(
			$url,
			array(
				// The key goes in a header, so it stays out of URLs in proxy and HTTP logs.
				'headers' => array(
					'x-goog-api-key' => $api_key,
					'Content-Type'   => 'application/json',
				),
				'body'    => wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			return self::api_error_message( $response, 'Gemini' );
		}

		$data    = json_decode( wp_remote_retrieve_body( $response ), true );
		$content = '';
		if ( isset( $data['candidates'][0]['content']['parts'] ) && is_array( $data['candidates'][0]['content']['parts'] ) ) {
			foreach ( $data['candidates'][0]['content']['parts'] as $part ) {
				if ( isset( $part['text'] ) ) {
					$content .= (string) $part['text'];
				}
			}
		}
		$usage = isset( $data['usageMetadata'] ) && is_array( $data['usageMetadata'] ) ? $data['usageMetadata'] : array();

		return array(
			'content'    => $content,
			'tokens_in'  => isset( $usage['promptTokenCount'] ) ? absint( $usage['promptTokenCount'] ) : 0,
			'tokens_out' => isset( $usage['candidatesTokenCount'] ) ? absint( $usage['candidatesTokenCount'] ) : 0,
			'model'      => $model,
		);
	}
}
