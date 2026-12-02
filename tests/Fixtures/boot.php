<?php
/**
 * Loads WordPress with the plugin active, loads nopanic.php a second time, as the must-use
 * loader and the plugin would, boots again, causes one warning and reports one exception with
 * nopanic_report(). Prints what is registered and how many requests went through the HTTP API.
 * NOPANIC_TEST_WP_TEMP_DIR sets WP_TEMP_DIR.
 *
 * @package NoPanic
 */

use NoPanic\WordPress\Plugin;
use Pixels\NoPanic\Client\Handlers\ErrorHandlers;

if ( getenv( 'NOPANIC_TEST_WP_TEMP_DIR' ) ) {
	define( 'WP_TEMP_DIR', (string) getenv( 'NOPANIC_TEST_WP_TEMP_DIR' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- a WordPress constant.
}

require __DIR__ . '/wordpress.php';
require ABSPATH . 'wp-settings.php';

$nopanic_http_requests = 0;

add_action(
	'http_api_debug',
	static function () use ( &$nopanic_http_requests ): void {
		++$nopanic_http_requests;
	}
);

$nopanic_first_client = Plugin::client();

require NOPANIC_PLUGIN_FILE;
Plugin::boot();

$nopanic_handler = set_error_handler( 'var_dump' );
restore_error_handler();

$nopanic_previous = new ReflectionProperty( ErrorHandlers::class, 'previousErrorHandler' );
if ( PHP_VERSION_ID < 80100 ) {
	$nopanic_previous->setAccessible( true );
}

$nopanic_fatal_callbacks = 0;

if ( isset( $GLOBALS['wp_filter']['wp_should_handle_php_error'] ) ) {
	foreach ( $GLOBALS['wp_filter']['wp_should_handle_php_error']->callbacks as $nopanic_callbacks ) {
		$nopanic_fatal_callbacks += count( $nopanic_callbacks );
	}
}

$nopanic_state = array(
	'client'                 => null !== $nopanic_first_client,
	'same_client'            => Plugin::client() === $nopanic_first_client,
	'error_handler'          => array( ErrorHandlers::class, 'handleError' ) === $nopanic_handler,
	'error_handler_chained'  => array( ErrorHandlers::class, 'handleError' ) === $nopanic_previous->getValue(),
	'fatal_filter_callbacks' => $nopanic_fatal_callbacks,
	'settings_on_admin_init' => false !== has_action( 'admin_init', array( Plugin::class, 'register_settings' ) ),
);

trigger_error( 'One warning after booting twice', E_USER_WARNING );

nopanic_report( new RuntimeException( 'Reported with nopanic_report' ) );

// The CLI sends right away, so both reports went out by now.
$nopanic_state['http_requests'] = $nopanic_http_requests;

echo wp_json_encode( $nopanic_state );
