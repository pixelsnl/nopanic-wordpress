<?php
/**
 * Loads WordPress with the plugin active, loads nopanic.php a second time, as the must-use
 * loader and the plugin would, boots again, causes one warning and reports one exception with
 * nopanic_report(). Prints what is registered.
 *
 * @package NoPanic
 */

use NoPanic\WordPress\Plugin;
use Pixels\NoPanic\Client\Handlers\ErrorHandlers;

require __DIR__ . '/wordpress.php';
require ABSPATH . 'wp-settings.php';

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

echo wp_json_encode( $nopanic_state );
