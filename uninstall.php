<?php
/**
 * Removes everything NoPanic stored: the settings, the user meta, the result transients and the early loader.
 *
 * @package NoPanic
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	return;
}

/**
 * Deletes the options and transients of one site.
 *
 * @return void
 */
$nopanic_uninstall_site = static function () {
	global $wpdb;

	delete_option( 'nopanic_settings' );

	// The result transients are kept per user, so they are found by their prefix.
	$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transients are found by prefix.
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_nopanic_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_nopanic_' ) . '%'
		)
	);
};

try {
	if ( is_multisite() ) {
		foreach ( get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		) as $nopanic_site_id ) {
			switch_to_blog( (int) $nopanic_site_id );

			try {
				$nopanic_uninstall_site();
			} finally {
				restore_current_blog();
			}
		}
	} else {
		$nopanic_uninstall_site();
	}

	delete_metadata( 'user', 0, 'nopanic_dismissed_key_notice', '', true );

	$nopanic_loader = ( defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins' ) . '/nopanic-loader.php';

	if ( is_file( $nopanic_loader ) && false !== strpos( (string) file_get_contents( $nopanic_loader ), 'NoPanic early loader' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		wp_delete_file( $nopanic_loader );
	}
} catch ( Throwable $e ) {
	// Never break the uninstall.
}
