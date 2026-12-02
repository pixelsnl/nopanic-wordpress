<?php
/**
 * Sending through the HTTP API of WordPress.
 *
 * @package NoPanic
 */

namespace NoPanic\WordPress\Tests\Integration;

use NoPanic\WordPress\Diagnostics;
use NoPanic\WordPress\Settings;
use NoPanic\WordPress\Tests\Support\IngestServer;
use NoPanic\WordPress\WordPressSender;
use Pixels\NoPanic\Client\Transport\Response;
use RuntimeException;
use WP_Error;
use WP_UnitTestCase;

/**
 * The sender posts with wp_remote_post(), so proxies, the CA bundle and blocked hosts apply.
 */
final class WordPressSenderTest extends WP_UnitTestCase {

	/**
	 * Removes the variable a test sets.
	 */
	public function tear_down(): void {
		putenv( 'NOPANIC_ENDPOINT' );

		parent::tear_down();
	}

	/**
	 * A report reaches the endpoint through wp_remote_post().
	 */
	public function test_a_report_goes_through_wp_remote_post(): void {
		$ingest = new IngestServer();
		$urls   = $this->record_http_requests();

		$response = ( new WordPressSender() )->send( $ingest->url(), array( 'X-NoPanic-Key' => 'np_wp' ), '{"a":1}', 2.0 );

		$this->assertInstanceOf( Response::class, $response );
		$this->assertSame( 202, $response->status );
		$this->assertSame( array( $ingest->url() ), $urls->getArrayCopy() );

		$requests = $ingest->requests();

		$this->assertCount( 1, $requests );
		$this->assertSame( 'POST', $requests[0]['method'] );
		$this->assertSame( 'np_wp', $requests[0]['headers']['x-nopanic-key'] );
		$this->assertSame( '{"a":1}', $requests[0]['body'] );
	}

	/**
	 * The request blocks, allows the timeout plus a second for connecting, follows no redirect,
	 * and the response comes back with lowercase header names.
	 */
	public function test_the_request_arguments_and_the_response(): void {
		$captured = new \ArrayObject();

		add_filter(
			'pre_http_request',
			static function ( $pre, array $args, string $url ) use ( $captured ): array {
				$captured['args'] = $args;
				$captured['url']  = $url;

				return array(
					'headers'  => array(
						'Retry-After' => '30',
						'X-Multi'     => array( 'a', 'b' ),
					),
					'body'     => 'slow down',
					'response' => array(
						'code'    => 429,
						'message' => 'Too Many Requests',
					),
				);
			},
			10,
			3
		);

		$response = ( new WordPressSender() )->send( 'https://ingest.example.org/api/v1/reports', array( 'X-NoPanic-Key' => 'np_wp' ), '{}', 2.0 );

		$this->assertSame( 'https://ingest.example.org/api/v1/reports', $captured['url'] );
		$this->assertSame( 'POST', $captured['args']['method'] );
		$this->assertTrue( $captured['args']['blocking'] );
		$this->assertEquals( 3.0, $captured['args']['timeout'] );
		$this->assertSame( 0, $captured['args']['redirection'] );
		$this->assertSame( array( 'X-NoPanic-Key' => 'np_wp' ), $captured['args']['headers'] );
		$this->assertSame( '{}', $captured['args']['body'] );

		$this->assertInstanceOf( Response::class, $response );
		$this->assertSame( 429, $response->status );
		$this->assertSame(
			array(
				'retry-after' => '30',
				'x-multi'     => 'a, b',
			),
			$response->headers
		);
		$this->assertSame( 'slow down', $response->body );
	}

	/**
	 * A WP_Error, such as a timeout, is a network failure.
	 */
	public function test_a_wp_error_is_a_network_failure(): void {
		add_filter(
			'pre_http_request',
			static function (): WP_Error {
				return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
			}
		);

		$this->assertNull( ( new WordPressSender() )->send( 'https://ingest.example.org/api/v1/reports', array(), '{}', 2.0 ) );
	}

	/**
	 * When the HTTP API throws before sending, for example from another plugin's filter, nothing is sent.
	 */
	public function test_a_throwing_http_api_before_sending_sends_nothing(): void {
		$ingest = new IngestServer();

		add_filter(
			'pre_http_request',
			static function (): void {
				throw new RuntimeException( 'Broken HTTP filter' );
			}
		);

		$this->assertNull( ( new WordPressSender() )->send( $ingest->url(), array( 'X-NoPanic-Key' => 'np_wp' ), '{}', 2.0 ) );
		$this->assertCount( 0, $ingest->requests() );
	}

	/**
	 * When the HTTP API throws after the request went out, the report is not sent a second time.
	 */
	public function test_a_throwing_http_api_after_sending_does_not_send_again(): void {
		$ingest = new IngestServer();

		add_action(
			'http_api_debug',
			static function (): void {
				throw new RuntimeException( 'Broken HTTP logger' );
			}
		);

		$this->assertNull( ( new WordPressSender() )->send( $ingest->url(), array( 'X-NoPanic-Key' => 'np_wp' ), '{}', 2.0 ) );
		$this->assertCount( 1, $ingest->requests() );
	}

	/**
	 * The test report of the settings screen goes through wp_remote_post() too.
	 */
	public function test_the_test_report_goes_through_wp_remote_post(): void {
		$ingest = new IngestServer();
		$urls   = $this->record_http_requests();
		putenv( 'NOPANIC_ENDPOINT=' . $ingest->url() );
		update_option( Settings::OPTION, array( 'key' => 'np_wp' ) );

		$this->assertTrue( Diagnostics::sendTestReport( Settings::current() )['ok'] );
		$this->assertSame( array( $ingest->url() ), $urls->getArrayCopy() );
	}

	/**
	 * With WP_HTTP_BLOCK_EXTERNAL and an endpoint that is not in WP_ACCESSIBLE_HOSTS nothing is sent.
	 * Constants cannot be undefined, so this test runs in its own process.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_blocked_external_requests_are_not_sent(): void {
		define( 'WP_HTTP_BLOCK_EXTERNAL', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Core constant.
		define( 'WP_ACCESSIBLE_HOSTS', 'api.wordpress.org' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Core constant.

		$ingest = new IngestServer();
		putenv( 'NOPANIC_ENDPOINT=' . $ingest->url() );
		update_option( Settings::OPTION, array( 'key' => 'np_wp' ) );

		$this->assertNull( ( new WordPressSender() )->send( $ingest->url(), array(), '{}', 2.0 ) );
		$this->assertSame( 'Could not reach NoPanic.', Diagnostics::sendTestReport( Settings::current() )['message'] );
		$this->assertSame( array(), $ingest->requests() );
	}

	/**
	 * An endpoint in WP_ACCESSIBLE_HOSTS is still reached when external requests are blocked.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_an_accessible_host_is_reached_when_external_requests_are_blocked(): void {
		define( 'WP_HTTP_BLOCK_EXTERNAL', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Core constant.
		define( 'WP_ACCESSIBLE_HOSTS', '127.0.0.1' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Core constant.

		$ingest = new IngestServer();

		$response = ( new WordPressSender() )->send( $ingest->url(), array(), '{}', 2.0 );

		$this->assertInstanceOf( Response::class, $response );
		$this->assertCount( 1, $ingest->requests() );
	}

	/**
	 * Records the URL of every request the HTTP API makes.
	 *
	 * @return \ArrayObject<int, string>
	 */
	private function record_http_requests(): \ArrayObject {
		$urls = new \ArrayObject();

		add_action(
			'http_api_debug',
			static function ( $response, $context, $transport, $args, $url ) use ( $urls ): void {
				$urls[] = $url;
			},
			10,
			5
		);

		return $urls;
	}
}
