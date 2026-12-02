<?php
/**
 * The early loader in mu-plugins.
 *
 * @package NoPanic
 */

namespace NoPanic\WordPress\Admin;

use Throwable;

/**
 * Places and removes wp-content/mu-plugins/nopanic-loader.php, which loads NoPanic before the other plugins.
 */
final class Loader {

	public const ACTION = 'nopanic_loader';

	private const FILE_NAME = 'nopanic-loader.php';

	/**
	 * Registers the section on the settings screen and the admin-post action. The deactivation hook is in nopanic.php.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'nopanic_settings_loader_section', array( self::class, 'render' ) );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle_request' ) );
	}

	/**
	 * Absolute path of the loader.
	 *
	 * @return string
	 */
	public static function path(): string {
		return rtrim( defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins', '/\\' ) . '/' . self::FILE_NAME;
	}

	/**
	 * Whether the loader file exists.
	 *
	 * @return bool
	 */
	public function isInstalled(): bool { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		return is_file( self::path() );
	}

	/**
	 * Writes the loader, and creates mu-plugins when it is missing.
	 *
	 * @return bool Whether the file is in place.
	 */
	public function install(): bool {
		try {
			if ( ! self::canChangeFiles() ) {
				return false;
			}

			$filesystem = self::filesystem();

			if ( null === $filesystem ) {
				return false;
			}

			$directory = dirname( self::path() );

			if ( ! $filesystem->is_dir( $directory ) && ! $filesystem->mkdir( $directory, FS_CHMOD_DIR ) ) {
				return false;
			}

			return (bool) $filesystem->put_contents( self::path(), $this->contents(), FS_CHMOD_FILE );
		} catch ( Throwable $e ) {
			return false;
		}
	}

	/**
	 * Whether the site lets plugins change files: not when DISALLOW_FILE_MODS is set or the filter
	 * file_mod_allowed says no for the context nopanic_loader.
	 *
	 * @return bool
	 */
	public static function canChangeFiles(): bool { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		return ! function_exists( 'wp_is_file_mod_allowed' ) || wp_is_file_mod_allowed( self::ACTION );
	}

	/**
	 * Whether the plugin is in the folder nopanic, which the early loader loads from.
	 *
	 * @return bool
	 */
	public static function isInExpectedFolder(): bool { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		return ! defined( 'NOPANIC_PLUGIN_FILE' ) || 'nopanic/nopanic.php' === plugin_basename( NOPANIC_PLUGIN_FILE );
	}

	/**
	 * Deletes the loader.
	 *
	 * @return bool Whether the file is gone.
	 */
	public function remove(): bool {
		try {
			if ( ! $this->isInstalled() ) {
				return true;
			}

			$filesystem = self::filesystem();

			return null !== $filesystem && $filesystem->delete( self::path() ) && ! $this->isInstalled();
		} catch ( Throwable $e ) {
			return false;
		}
	}

	/**
	 * The code of the loader. It may be the first PHP a broken site runs, so it parses on PHP 5.6 and later,
	 * produces no output, and loads nothing unless the plugin still exists and is active.
	 *
	 * @return string
	 */
	public function contents(): string {
		return <<<'PHP'
<?php
/**
 * Plugin Name: NoPanic early loader
 * Description: Loads NoPanic before the other plugins. Does nothing when NoPanic is deleted or inactive.
 */

if ( defined( 'ABSPATH' ) && defined( 'WP_PLUGIN_DIR' ) && function_exists( 'get_option' ) ) {
	$nopanic_loader_file = WP_PLUGIN_DIR . '/nopanic/nopanic.php';

	if ( is_readable( $nopanic_loader_file ) ) {
		$nopanic_loader_active = get_option( 'active_plugins' );
		$nopanic_loader_found  = is_array( $nopanic_loader_active ) && in_array( 'nopanic/nopanic.php', $nopanic_loader_active, true );

		if ( ! $nopanic_loader_found && function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'get_site_option' ) ) {
			$nopanic_loader_network = get_site_option( 'active_sitewide_plugins' );
			$nopanic_loader_found   = is_array( $nopanic_loader_network ) && isset( $nopanic_loader_network['nopanic/nopanic.php'] );
		}

		if ( $nopanic_loader_found ) {
			require_once $nopanic_loader_file;
		}

		unset( $nopanic_loader_active, $nopanic_loader_network, $nopanic_loader_found );
	}

	unset( $nopanic_loader_file );
}
PHP;
	}

	/**
	 * Action register_deactivation_hook: removes the loader. A failure never blocks deactivation.
	 *
	 * @return void
	 */
	public static function remove_on_deactivation(): void {
		try {
			( new self() )->remove();
		} catch ( Throwable $e ) {
			// Never block the deactivation.
		}
	}

	/**
	 * Action admin_post_nopanic_loader: places or removes the loader, then goes back to the screen with the result.
	 *
	 * @return void
	 */
	public static function handle_request(): void {
		self::process_request();

		wp_safe_redirect( admin_url( 'options-general.php?page=' . SettingsPage::SLUG ) );
		exit;
	}

	/**
	 * Checks the nonce and the capability, runs the chosen operation and keeps the result for this user.
	 *
	 * @return void
	 */
	public static function process_request(): void {
		check_admin_referer( self::ACTION );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'nopanic' ), 403 );
		}

		$loader    = new self();
		$operation = isset( $_POST['operation'] ) ? sanitize_key( wp_unslash( $_POST['operation'] ) ) : '';

		if ( 'remove' !== $operation && 'install' !== $operation ) {
			return;
		}

		if ( 'remove' === $operation ) {
			$result = $loader->remove()
				? array(
					'ok'      => true,
					'message' => __( 'The early loader is removed.', 'nopanic' ),
				)
				: array(
					'ok'      => false,
					'message' => __( 'The early loader could not be removed. Delete the file yourself.', 'nopanic' ),
				);
		} elseif ( $loader->install() ) {
			$result = array(
				'ok'      => true,
				'message' => __( 'NoPanic now loads before the other plugins.', 'nopanic' ),
			);
		} else {
			$result = array(
				'ok'      => false,
				'message' => self::canChangeFiles()
					? __( 'WordPress cannot write the early loader. Place the file yourself.', 'nopanic' )
					: __( 'This site does not allow plugins to change files (DISALLOW_FILE_MODS). Place the early loader yourself.', 'nopanic' ),
				'manual'  => array(
					'path'     => self::path(),
					'contents' => $loader->contents(),
				),
			);
		}

		SettingsPage::store_result( $result );
	}

	/**
	 * Action nopanic_settings_loader_section: the explanation and the buttons. The result is shown by the settings screen.
	 *
	 * @return void
	 */
	public static function render(): void {
		try {
			$loader = new self();

			echo '<h2>' . esc_html__( 'Early loader', 'nopanic' ) . '</h2>';
			echo '<p>' . esc_html__( 'NoPanic normally loads together with the other plugins, so it misses errors that happen while those load. The early loader is a small file in mu-plugins that loads NoPanic first. It does nothing when NoPanic is deleted or inactive.', 'nopanic' ) . '</p>';

			if ( ! self::isInExpectedFolder() ) {
				echo '<div class="notice notice-warning inline"><p>' . esc_html(
					sprintf(
						/* translators: %s: folder of the plugin, such as nopanic-main. */
						__( 'The early loader only works when the plugin folder is named nopanic. This copy is in %s. Rename the folder to nopanic and activate the plugin again.', 'nopanic' ),
						dirname( plugin_basename( NOPANIC_PLUGIN_FILE ) )
					)
				) . '</p></div>';
			}

			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
			wp_nonce_field( self::ACTION );

			if ( $loader->isInstalled() ) {
				echo '<input type="hidden" name="operation" value="remove" />';
				submit_button( __( 'Remove early loader', 'nopanic' ), 'secondary', 'submit', false );
			} else {
				echo '<input type="hidden" name="operation" value="install" />';
				submit_button( __( 'Load NoPanic before other plugins', 'nopanic' ), 'secondary', 'submit', false );
			}

			echo '</form>';
		} catch ( Throwable $e ) {
			// Never break the admin.
		}
	}

	/**
	 * The WordPress filesystem, or null when it needs credentials. The credentials form is never printed.
	 *
	 * @return \WP_Filesystem_Base|null
	 */
	private static function filesystem() {
		global $wp_filesystem;

		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$directory = dirname( self::path() );

		ob_start();

		try {
			$ready = WP_Filesystem( false, is_dir( $directory ) ? $directory : dirname( $directory ) );
		} finally {
			ob_end_clean();
		}

		return $ready && $wp_filesystem instanceof \WP_Filesystem_Base ? $wp_filesystem : null;
	}
}
