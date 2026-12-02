<?php
/**
 * Booting the plugin: nothing without a key, everything once with one.
 *
 * @package NoPanic
 */

namespace NoPanic\WordPress\Tests\Integration;

use NoPanic\WordPress\Plugin;
use NoPanic\WordPress\Tests\Support\Fixtures;
use NoPanic\WordPress\Tests\Support\IngestServer;
use Pixels\NoPanic\Client\Handlers\ErrorHandlers;
use WP_UnitTestCase;

/**
 * Boot behaviour.
 */
final class BootTest extends WP_UnitTestCase {

	private const FRAMEWORK = 'WordPress';

	/**
	 * The test suite loads the plugin without a key: no client, no handlers, no fatal filter.
	 */
	public function test_without_a_key_no_handlers_are_registered(): void {
		$handler = set_error_handler( 'var_dump' );
		restore_error_handler();

		$this->assertNull( Plugin::client() );
		$this->assertNotSame( array( ErrorHandlers::class, 'handleError' ), $handler );
		$this->assertFalse( has_filter( 'wp_should_handle_php_error' ) );
		$this->assertFalse( has_action( 'init', array( Plugin::class, 'identify_user' ) ) );
		$this->assertNotFalse( has_action( 'admin_init', array( Plugin::class, 'register_settings' ) ) );
		$this->assertNotFalse( has_action( 'rest_api_init', array( Plugin::class, 'register_settings' ) ) );
	}

	/**
	 * Without a client nopanic_report() does nothing.
	 */
	public function test_nopanic_report_does_nothing_without_a_client(): void {
		nopanic_report( new \RuntimeException( 'Not reported' ) );

		$this->assertNull( Plugin::client() );
	}

	/**
	 * The fatal error filters return their input unchanged, so WordPress' handling stays as it is.
	 */
	public function test_the_fatal_error_filters_return_their_input_unchanged(): void {
		$error = array(
			'type'    => E_WARNING,
			'message' => 'Not fatal',
			'file'    => __FILE__,
			'line'    => __LINE__,
		);

		$this->assertTrue( Plugin::handle_fatal( true, $error ) );
		$this->assertFalse( Plugin::handle_fatal( false, $error ) );
		$this->assertSame( '<p>Error page</p>', Plugin::report_fatal_before_error_page( '<p>Error page</p>', $error ) );
		$this->assertFalse( Plugin::handle_fatal( false, 'no error' ) );
	}

	/**
	 * The settings hook registers the option.
	 */
	public function test_the_settings_hook_registers_the_option(): void {
		Plugin::register_settings();

		$this->assertArrayHasKey( 'nopanic_settings', get_registered_settings() );
	}

	/**
	 * Review focus 5: with a key and stage production the handlers are registered, and loading
	 * nopanic.php again and booting again keeps one client and one set of handlers.
	 */
	public function test_with_a_key_it_registers_once_even_when_loaded_twice(): void {
		$ingest   = new IngestServer();
		$key      = 'np_boot_' . uniqid();
		$temp_dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/nopanic-wp-temp-' . uniqid();
		mkdir( $temp_dir );

		$output = Fixtures::run(
			'boot.php',
			array(
				'NOPANIC_KEY'              => $key,
				'NOPANIC_STAGE'            => 'production',
				'NOPANIC_ENDPOINT'         => $ingest->url(),
				'NOPANIC_TEST_WP_TEMP_DIR' => $temp_dir,
			)
		);

		// Without APCu the throttle keeps its counters in WP_TEMP_DIR.
		$store = $temp_dir . '/nopanic-' . substr( sha1( $key ), 0, 12 );
		$found = is_dir( $store ) && array() !== array_diff( (array) scandir( $store ), array( '.', '..' ) );
		exec( 'rm -rf ' . escapeshellarg( $temp_dir ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec

		$this->assertTrue( $found, 'No throttle files in WP_TEMP_DIR' );

		$this->assertSame(
			array(
				'client'                 => true,
				'same_client'            => true,
				'error_handler'          => true,
				'error_handler_chained'  => false,
				'fatal_filter_callbacks' => 1,
				'settings_on_admin_init' => true,
				'http_requests'          => 2,
			),
			json_decode( $output, true ),
			$output
		);

		$reports = $ingest->reports();

		$this->assertSame(
			array( 'One warning after booting twice', 'Reported with nopanic_report' ),
			array_map(
				static function ( array $report ): string {
					return $report['exception']['message'];
				},
				$reports
			)
		);
		$this->assertSame( strtolower( self::FRAMEWORK ), $reports[0]['framework'] );
	}

	/**
	 * With a key in a stage that is not enabled nothing is registered.
	 */
	public function test_with_a_key_in_a_disabled_stage_nothing_is_registered(): void {
		$output = Fixtures::run(
			'boot.php',
			array(
				'NOPANIC_KEY'   => 'np_boot_' . uniqid(),
				'NOPANIC_STAGE' => 'local',
			)
		);

		$state = json_decode( $output, true );

		$this->assertIsArray( $state, $output );
		$this->assertFalse( $state['client'] );
		$this->assertFalse( $state['error_handler'] );
		$this->assertSame( 0, $state['fatal_filter_callbacks'] );
		$this->assertTrue( $state['settings_on_admin_init'] );
	}
}
