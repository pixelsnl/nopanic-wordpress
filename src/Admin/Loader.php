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
				'message' => __( 'WordPress cannot write the early loader. Place the file yourself.', 'nopanic' ),
				'manual'  => true,
			);
		}

		set_transient( self::result_key(), $result, MINUTE_IN_SECONDS );
	}

	/**
	 * Action nopanic_settings_loader_section: the buttons, the result of the last action and the manual instructions.
	 *
	 * @return void
	 */
	public static function render(): void {
		try {
			$loader = new self();

			echo '<h2>' . esc_html__( 'Early loader', 'nopanic' ) . '</h2>';
			echo '<p>' . esc_html__( 'NoPanic normally loads together with the other plugins, so it misses errors that happen while those load. The early loader is a small file in mu-plugins that loads NoPanic first. It does nothing when NoPanic is deleted or inactive.', 'nopanic' ) . '</p>';

			self::render_result();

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
	 * Shows the result of the last action as a notice, once, with the code to place by hand when writing failed.
	 *
	 * @return void
	 */
	private static function render_result(): void {
		$result = get_transient( self::result_key() );

		if ( false === $result ) {
			return;
		}

		delete_transient( self::result_key() );

		if ( ! is_array( $result ) || ! isset( $result['message'] ) ) {
			return;
		}

		printf(
			'<div class="notice %1$s inline"><p>%2$s</p></div>',
			esc_attr( ! empty( $result['ok'] ) ? 'notice-success' : 'notice-error' ),
			esc_html( (string) $result['message'] )
		);

		if ( empty( $result['manual'] ) ) {
			return;
		}

		echo '<p>' . esc_html(
			sprintf(
				/* translators: %s: path of the file, such as /var/www/wp-content/mu-plugins/nopanic-loader.php. */
				__( 'Create the file %s with this content. On Bedrock, this is web/app/mu-plugins/nopanic-loader.php.', 'nopanic' ),
				self::path()
			)
		) . '</p>';
		echo '<pre>' . esc_html( ( new self() )->contents() ) . '</pre>';
	}

	/**
	 * The transient that holds the result for the current user.
	 *
	 * @return string
	 */
	public static function result_key(): string {
		return 'nopanic_loader_result_' . get_current_user_id();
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
		$ready = WP_Filesystem( false, is_dir( $directory ) ? $directory : dirname( $directory ) );
		ob_end_clean();

		return $ready && $wp_filesystem instanceof \WP_Filesystem_Base ? $wp_filesystem : null;
	}
}
