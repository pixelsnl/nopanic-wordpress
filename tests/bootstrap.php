<?php
/**
 * PHPUnit bootstrap: loads the built plugin from build/nopanic/ into WordPress.
 *
 * @package NoPanic
 */

$nopanic_tests_dir = getenv( 'WP_TESTS_DIR' );

if ( ! $nopanic_tests_dir ) {
	$nopanic_tests_dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/wordpress-tests-lib';
}

$nopanic_plugin_file = dirname( __DIR__ ) . '/build/nopanic/nopanic.php';

if ( ! file_exists( $nopanic_plugin_file ) ) {
	fwrite( STDERR, "The plugin is not built yet. Run 'composer build' first.\n" );
	exit( 1 );
}

if ( ! file_exists( $nopanic_tests_dir . '/includes/functions.php' ) ) {
	fwrite( STDERR, "WordPress test library not found in {$nopanic_tests_dir}. Run bin/install-wp-tests.sh.\n" );
	exit( 1 );
}

define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', __DIR__ . '/vendor/yoast/phpunit-polyfills' );

require_once __DIR__ . '/Support/IngestServer.php';
require_once __DIR__ . '/Support/Fixtures.php';

require_once $nopanic_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function () use ( $nopanic_plugin_file ) {
		require $nopanic_plugin_file;
	}
);

require $nopanic_tests_dir . '/includes/bootstrap.php';

// The Requests library of WordPress 6.4 declares an implicitly nullable parameter in its Cookie
// class, which PHP 8.4 reports as deprecated when the class loads. Load it here, before PHPUnit
// turns that deprecation into an exception inside the first test that sends a request.
set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
	static function (): bool {
		return true;
	},
	E_DEPRECATED
);
class_exists( 'WpOrg\Requests\Cookie' );
restore_error_handler();

// Implements an interface of the bundled client, so it loads after the plugin.
require_once __DIR__ . '/Support/FakeSender.php';
