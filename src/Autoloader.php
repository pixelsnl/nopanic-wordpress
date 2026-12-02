<?php
/**
 * PSR-4 autoloader for the plugin and its bundled, prefixed client.
 *
 * @package NoPanic
 */

namespace NoPanic\WordPress;

/**
 * Maps the plugin and the prefixed client namespaces to directories.
 */
final class Autoloader {

	/**
	 * Registers the autoloader.
	 *
	 * @param string $plugin_dir Absolute path of the plugin directory.
	 * @return void
	 */
	public static function register( string $plugin_dir ): void {
		$plugin_dir = rtrim( $plugin_dir, '/\\' );

		$map = array(
			'NoPanic\\WordPress\\'      => $plugin_dir . '/src/',
			'Pixels\\NoPanic\\Client\\' => $plugin_dir . '/vendor-prefixed/nopanic/php/src/',
		);

		spl_autoload_register(
			static function ( string $class_name ) use ( $map ): void {
				foreach ( $map as $prefix => $directory ) {
					if ( 0 !== strpos( $class_name, $prefix ) ) {
						continue;
					}

					$file = $directory . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';

					if ( is_file( $file ) ) {
						require_once $file;
					}

					return;
				}
			}
		);
	}
}
