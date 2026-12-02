<?php
/**
 * Router for the built-in PHP server in FatalTest: serves a WordPress request with the plugin
 * active and causes a fatal error on init.
 *
 * NOPANIC_TEST_FATAL picks the error: 'compile-error' (a fatal error that is no exception),
 * 'uncaught' (an uncaught exception) or 'user-error' (trigger_error() with E_USER_ERROR). With
 * NOPANIC_TEST_EXIT set, wp_die() ends the process, as a custom wp_die handler can, so no
 * shutdown function after WordPress' own runs.
 *
 * @package NoPanic
 */

$nopanic_fatal = getenv( 'NOPANIC_TEST_FATAL' );

require __DIR__ . '/wordpress.php';

nopanic_fixture_add_filter(
	'init',
	static function () use ( $nopanic_fatal ): void {
		if ( 'uncaught' === $nopanic_fatal ) {
			throw new RuntimeException( 'Uncaught in a WordPress hook' );
		}

		if ( 'user-error' === $nopanic_fatal ) {
			// Deprecated since PHP 8.4, but plugins still raise it and it still ends the request.
			trigger_error( 'User error in a WordPress hook', E_USER_ERROR ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}

		// Declaring the same function twice is a fatal error that no handler can catch.
		require __DIR__ . '/declares-function.php';
		require __DIR__ . '/declares-function.php';
	},
	1
);

if ( getenv( 'NOPANIC_TEST_EXIT' ) ) {
	nopanic_fixture_add_filter(
		'wp_php_error_args',
		static function ( array $args ): array {
			$args['exit'] = true;

			return $args;
		}
	);
}

require ABSPATH . 'wp-settings.php';
