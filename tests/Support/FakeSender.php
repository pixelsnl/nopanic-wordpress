<?php
/**
 * A sender that keeps the reports instead of posting them.
 *
 * @package NoPanic
 */

namespace NoPanic\WordPress\Tests\Support;

use Pixels\NoPanic\Client\Contracts\Sender;
use Pixels\NoPanic\Client\Transport\Response;

/**
 * Records every report body that the client would send.
 */
final class FakeSender implements Sender {

	/**
	 * The decoded reports, in the order they were sent.
	 *
	 * @var list<array<string, mixed>>
	 */
	public $payloads = array();

	/**
	 * Records the body.
	 *
	 * @param string                $url             Endpoint.
	 * @param array<string, string> $headers         Request headers.
	 * @param string                $body            JSON body.
	 * @param float                 $timeout_seconds Timeout.
	 * @return Response|null
	 */
	public function send( string $url, array $headers, string $body, float $timeout_seconds ): ?Response {
		$this->payloads[] = json_decode( $body, true );

		return new Response( 202 );
	}
}
