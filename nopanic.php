<?php
/**
 * Plugin Name:       NoPanic
 * Plugin URI:        https://nopanic.app
 * Description:       Reports errors from your WordPress site to NoPanic.
 * Version:           0.1.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            Pixels
 * Author URI:        https://pixels.nl
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       nopanic
 *
 * @package NoPanic
 */

if ( ! defined( 'ABSPATH' ) ) {
	return;
}

if ( ! defined( 'NOPANIC_PLUGIN_VERSION' ) ) {
	define( 'NOPANIC_PLUGIN_VERSION', '0.1.0' );
}

if ( ! defined( 'NOPANIC_PLUGIN_FILE' ) ) {
	define( 'NOPANIC_PLUGIN_FILE', __FILE__ );
}

require_once __DIR__ . '/src/ClientVersion.php';
require_once __DIR__ . '/src/Autoloader.php';
require_once __DIR__ . '/src/functions.php';

\NoPanic\WordPress\Autoloader::register( __DIR__ );
if ( function_exists( 'register_deactivation_hook' ) ) {
	register_deactivation_hook( NOPANIC_PLUGIN_FILE, array( '\NoPanic\WordPress\Admin\Loader', 'remove_on_deactivation' ) );
}

\NoPanic\WordPress\Plugin::boot();
