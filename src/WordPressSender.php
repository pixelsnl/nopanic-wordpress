<?php
/**
 * Sends reports through the HTTP API of WordPress.
 *
 * @package NoPanic
 */

namespace NoPanic\WordPress;

use Pixels\NoPanic\Client\Contracts\Sender;
use Pixels\NoPanic\Client\Transport\Response;
use Pixels\NoPanic\Client\Transport\Transport;
use Throwable;

/**
 * Posts with wp_remote_post(), so the proxy settings, the CA bundle and WP_HTTP_BLOCK_EXTERNAL of
 * the site apply. Not wp_safe_remote_post(): the endpoint is set by the site owner, and may be a
 * local address. Falls back to the sender of the client only when the HTTP API does not exist yet.
 * When the HTTP API throws, the report counts as not sent: the request may already have gone out,
 * and sending it again would report the error twice.
 */
final class WordPressSender implements Sender {

	/**
	 * Posts the body and returns the response, or null on a network failure. Never throws.
	 *
	 * @param string                $url             Endpoint.
	 * @param array<string, string> $headers         Request headers.
	 * @param string                $body            JSON body.
	 * @param float                 $timeout_seconds Timeout for the response; a second is added for connecting.
	 * @return Response|null
	 */
	public function send( string $url, array $headers, string $body, float $timeout_seconds ): ?Response {
		if ( ! function_exists( 'wp_remote_post' ) ) {
			return $this->send_without_wordpress( $url, $headers, $body, $timeout_seconds );
		}

		try {
			$response = wp_remote_post(
				$url,
				array(
					'blocking'    => true,
					'timeout'     => $timeout_seconds + 1,
					'redirection' => 0,
					'headers'     => $headers,
					'body'        => $body,
				)
			);
		} catch ( Throwable $e ) {
			return null;
		}

		try {
			if ( is_wp_error( $response ) || ! is_array( $response ) ) {
				return null;
			}

			$status = wp_remote_retrieve_response_code( $response );

			if ( ! is_int( $status ) || $status < 100 ) {
				return null;
			}

			return new Response( $status, $this->headers( wp_remote_retrieve_headers( $response ) ), (string) wp_remote_retrieve_body( $response ) );
		} catch ( Throwable $e ) {
			return null;
		}
	}

	/**
	 * The response headers with lowercase names, several values joined by a comma.
	 *
	 * @param mixed $headers An array or the case-insensitive dictionary of Requests.
	 * @return array<string, string>
	 */
	private function headers( $headers ): array {
		if ( ! is_iterable( $headers ) ) {
			return array();
		}

		$lowercase = array();

		foreach ( $headers as $name => $value ) {
			$lowercase[ strtolower( (string) $name ) ] = is_array( $value ) ? implode( ', ', array_map( 'strval', $value ) ) : (string) $value;
		}

		return $lowercase;
	}

	/**
	 * Posts with the sender of the client: cURL, or streams without it.
	 *
	 * @param string                $url             Endpoint.
	 * @param array<string, string> $headers         Request headers.
	 * @param string                $body            JSON body.
	 * @param float                 $timeout_seconds Timeout.
	 * @return Response|null
	 */
	private function send_without_wordpress( string $url, array $headers, string $body, float $timeout_seconds ): ?Response {
		try {
			return Transport::defaultSender()->send( $url, $headers, $body, $timeout_seconds );
		} catch ( Throwable $e ) {
			return null;
		}
	}
}
