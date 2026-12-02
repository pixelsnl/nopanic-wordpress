<?php
/**
 * Prepares a WordPress request outside PHPUnit: the database of the test install and the
 * built plugin as an active plugin. The caller adds its hooks with nopanic_fixture_add_filter()
 * and then requires ABSPATH . 'wp-settings.php' itself, in the global scope.
 *
 * Reads WP_TESTS_DIR (the WordPress test library) and NOPANIC_TEST_PLUGIN_DIR (the folder that holds nopanic/).
 *
 * @package NoPanic
 */

/**
 * Adds a hook before WordPress is loaded, the way the test library does it.
 *
 * @param string   $hook_name     Hook name.
 * @param callable $callback      Callback.
 * @param int      $priority      Priority.
 * @param int      $accepted_args Number of arguments.
 */
function nopanic_fixture_add_filter( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
	$GLOBALS['wp_filter'][ $hook_name ][ $priority ][] = array( // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		'function'      => $callback,
		'accepted_args' => $accepted_args,
	);
}

if ( 'cli' === PHP_SAPI ) {
	$_SERVER['HTTP_HOST']       = 'example.org';
	$_SERVER['SERVER_NAME']     = 'example.org';
	$_SERVER['REQUEST_METHOD']  = 'GET';
	$_SERVER['REMOTE_ADDR']     = '127.0.0.1';
	$_SERVER['PHP_SELF']        = '/index.php';
	$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
}

// The test config turns WP_DEBUG on; errors on the page would send the headers before the error page.
define( 'WP_DEBUG_DISPLAY', false );
define( 'DISABLE_WP_CRON', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- a WordPress constant.
define( 'WP_PLUGIN_DIR', (string) getenv( 'NOPANIC_TEST_PLUGIN_DIR' ) );

require rtrim( (string) getenv( 'WP_TESTS_DIR' ), '/\\' ) . '/wp-tests-config.php';

nopanic_fixture_add_filter(
	'pre_option_active_plugins',
	static function (): array {
		return array( 'nopanic/nopanic.php' );
	}
);
