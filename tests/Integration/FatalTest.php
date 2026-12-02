<?php
/**
 * Review focus 3: a fatal error on a real WordPress request.
 *
 * @package NoPanic
 */

namespace NoPanic\WordPress\Tests\Integration;

use NoPanic\WordPress\Tests\Support\Fixtures;
use NoPanic\WordPress\Tests\Support\IngestServer;
use WP_UnitTestCase;

/**
 * Serves a WordPress request with the built-in PHP server, with the plugin active and a key,
 * that ends in a fatal error. WordPress' own fatal error handler runs first and shows its
 * critical error page through wp_die().
 */
final class FatalTest extends WP_UnitTestCase {

	private const FRAMEWORK = 'WordPress';

	/**
	 * The scenarios.
	 *
	 * @return array<string, array{0: array<string, string>, 1: string}>
	 */
	public function scenarios(): array {
		return array(
			'fatal error'                          => array(
				array( 'NOPANIC_TEST_FATAL' => 'compile-error' ),
				'Cannot redeclare',
			),
			'uncaught exception'                   => array(
				array( 'NOPANIC_TEST_FATAL' => 'uncaught' ),
				'Uncaught in a WordPress hook',
			),
			'fatal error when wp_die() exits'      => array(
				array(
					'NOPANIC_TEST_FATAL' => 'compile-error',
					'NOPANIC_TEST_EXIT'  => '1',
				),
				'Cannot redeclare',
			),
			'fatal error with PHP warnings off'    => array(
				array(
					'NOPANIC_TEST_FATAL'      => 'compile-error',
					'NOPANIC_REPORT_WARNINGS' => 'off',
				),
				'Cannot redeclare',
			),
			'uncaught exception with warnings off' => array(
				array(
					'NOPANIC_TEST_FATAL'      => 'uncaught',
					'NOPANIC_REPORT_WARNINGS' => 'off',
				),
				'Uncaught in a WordPress hook',
			),
			'user error'                           => array(
				array( 'NOPANIC_TEST_FATAL' => 'user-error' ),
				'User error in a WordPress hook',
			),
			'user error with warnings off'         => array(
				array(
					'NOPANIC_TEST_FATAL'      => 'user-error',
					'NOPANIC_REPORT_WARNINGS' => 'off',
				),
				'User error in a WordPress hook',
			),
		);
	}

	/**
	 * Exactly one report of the error arrives, and WordPress shows its critical error page.
	 *
	 * @dataProvider scenarios
	 *
	 * @param array<string, string> $env     Scenario environment.
	 * @param string                $message Start of the reported message.
	 */
	public function test_a_fatal_error_is_reported_once_and_the_error_page_stays( array $env, string $message ): void {
		$ingest = new IngestServer();

		$response = Fixtures::serve(
			'fatal-site.php',
			array_merge(
				array(
					'NOPANIC_KEY'      => 'np_fatal_' . uniqid(),
					'NOPANIC_STAGE'    => 'production',
					'NOPANIC_ENDPOINT' => $ingest->url(),
				),
				$env
			)
		);

		$this->assertSame( 500, $response['status'], $response['body'] );
		$this->assertStringContainsString( 'There has been a critical error on this website.', $response['body'] );

		$reports = $ingest->reports();

		$this->assertCount( 1, $reports, (string) wp_json_encode( $reports ) );
		$this->assertSame( strtolower( self::FRAMEWORK ), $reports[0]['framework'] );
		$this->assertStringStartsWith( $message, $reports[0]['exception']['message'] );
	}
}
