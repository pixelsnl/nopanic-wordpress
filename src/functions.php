<?php
/**
 * Public functions for themes and plugins, so they need not know the prefixed client.
 *
 * @package NoPanic
 */

if ( ! defined( 'ABSPATH' ) ) {
	return;
}

if ( ! function_exists( 'nopanic_report' ) ) {
	/**
	 * Reports a caught exception or error to NoPanic. Does nothing when NoPanic is not active.
	 *
	 * @param Throwable $e The exception or error.
	 * @return void
	 */
	function nopanic_report( Throwable $e ): void {
		try {
			$client = \NoPanic\WordPress\Plugin::client();

			if ( null !== $client ) {
				$client->report( $e );
			}
		} catch ( Throwable $ignored ) {
			// Never break the site.
		}
	}
}
