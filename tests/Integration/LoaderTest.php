<?php
/**
 * The early loader in mu-plugins and the uninstall routine.
 *
 * @package NoPanic
 */

namespace NoPanic\WordPress\Tests\Integration;

use NoPanic\WordPress\Admin\Loader;
use NoPanic\WordPress\Admin\Notices;
use NoPanic\WordPress\Admin\SettingsPage;
use NoPanic\WordPress\Settings;
use WP_UnitTestCase;

// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- The tests choose the request.

/**
 * Loader behaviour.
 */
final class LoaderTest extends WP_UnitTestCase {

	/**
	 * Temporary directories made by a test.
	 *
	 * @var list<string>
	 */
	private $directories = array();

	/**
	 * Removes what a test leaves behind.
	 */
	public function tear_down(): void {
		( new Loader() )->remove();
		unset( $_REQUEST['_wpnonce'], $_POST['operation'] );

		foreach ( $this->directories as $directory ) {
			$this->delete_tree( $directory );
		}

		parent::tear_down();
	}

	/**
	 * Removes a directory and what is in it.
	 *
	 * @param string $directory Directory.
	 */
	private function delete_tree( string $directory ): void {
		foreach ( (array) glob( $directory . '/{,.}*[!.]*', GLOB_BRACE ) as $entry ) {
			is_dir( $entry ) ? $this->delete_tree( $entry ) : unlink( $entry );
		}

		is_dir( $directory ) && rmdir( $directory );
	}

	/**
	 * Runs the loader in its own PHP process against a temporary plugins directory.
	 *
	 * @param bool                 $plugin_exists Whether nopanic/nopanic.php exists there.
	 * @param array<string, mixed> $options       Options that get_option() returns.
	 * @return array{output: string, loaded: bool}
	 */
	private function run_loader( bool $plugin_exists, array $options ): array {
		$plugins = sys_get_temp_dir() . '/nopanic-loader-' . wp_generate_password( 8, false );
		mkdir( $plugins . '/nopanic', 0777, true );
		$this->directories[] = $plugins;

		if ( $plugin_exists ) {
			file_put_contents( $plugins . '/nopanic/nopanic.php', '<?php $GLOBALS["nopanic_loaded"] = true;' );
		}

		$loader = $plugins . '/loader.php';
		file_put_contents( $loader, ( new Loader() )->contents() );

		$runner = $plugins . '/runner.php';
		file_put_contents(
			$runner,
			'<?php error_reporting( E_ALL ); ini_set( "display_errors", "1" );'
			. ' define( "ABSPATH", "/" ); define( "WP_PLUGIN_DIR", ' . var_export( $plugins, true ) . ' );'
			. ' $options = ' . var_export( $options, true ) . ';'
			. ' function get_option( $name, $default = false ) { global $options; return array_key_exists( $name, $options ) ? $options[ $name ] : $default; }'
			. ' function is_multisite() { return false; }'
			. ' require ' . var_export( $loader, true ) . ';'
			. ' echo ! empty( $GLOBALS["nopanic_loaded"] ) ? "LOADED" : "";'
		);

		$output = (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $runner ) . ' 2>&1' );

		return array(
			'output' => $output,
			'loaded' => 'LOADED' === $output,
		);
	}

	/**
	 * Installing puts the file in mu-plugins with the header and the loading code.
	 */
	public function test_install_writes_the_loader_with_its_header(): void {
		$loader = new Loader();

		$this->assertFalse( $loader->isInstalled() );
		$this->assertTrue( $loader->install() );
		$this->assertTrue( $loader->isInstalled() );
		$this->assertSame( WPMU_PLUGIN_DIR . '/nopanic-loader.php', Loader::path() );

		$written = (string) file_get_contents( Loader::path() );
		$this->assertSame( $loader->contents(), $written );
		$this->assertStringContainsString( 'Plugin Name: NoPanic early loader', $written );
		$this->assertStringContainsString( 'nopanic/nopanic.php', $written );
	}

	/**
	 * Removing takes the file away, and removing nothing is not an error.
	 */
	public function test_remove_deletes_the_loader(): void {
		$loader = new Loader();
		$loader->install();

		$this->assertTrue( $loader->remove() );
		$this->assertFalse( $loader->isInstalled() );
		$this->assertTrue( $loader->remove() );
	}

	/**
	 * Deactivating the plugin removes the loader.
	 */
	public function test_deactivation_removes_the_loader(): void {
		( new Loader() )->install();

		do_action( 'deactivate_' . plugin_basename( NOPANIC_PLUGIN_FILE ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.

		$this->assertFalse( ( new Loader() )->isInstalled() );
	}

	/**
	 * An active plugin is loaded, without output.
	 */
	public function test_an_active_plugin_is_loaded(): void {
		$result = $this->run_loader( true, array( 'active_plugins' => array( 'nopanic/nopanic.php' ) ) );

		$this->assertSame( '', str_replace( 'LOADED', '', $result['output'] ) );
		$this->assertTrue( $result['loaded'] );
	}

	/**
	 * A deleted plugin with the loader still in place: no warning, no fatal, nothing loaded.
	 */
	public function test_a_deleted_plugin_does_not_break_the_site(): void {
		$result = $this->run_loader( false, array( 'active_plugins' => array( 'nopanic/nopanic.php' ) ) );

		$this->assertSame( '', $result['output'] );
	}

	/**
	 * An inactive plugin is not loaded.
	 */
	public function test_an_inactive_plugin_is_not_loaded(): void {
		$result = $this->run_loader( true, array( 'active_plugins' => array( 'other/other.php' ) ) );

		$this->assertSame( '', $result['output'] );
	}

	/**
	 * Broken options (not arrays) cause no warning either.
	 */
	public function test_broken_options_cause_no_warning(): void {
		$result = $this->run_loader( true, array( 'active_plugins' => 'garbage' ) );

		$this->assertSame( '', $result['output'] );
	}

	/**
	 * The code has to parse on old PHP: it may be the first PHP a broken site runs.
	 */
	public function test_the_contents_use_no_syntax_newer_than_php_5_6(): void {
		$contents = ( new Loader() )->contents();

		$this->assertDoesNotMatchRegularExpression( '/\?\?|\[\s*\]\s*=|::class|\bfn\s*\(|:\s*(void|bool|string|array)\b|declare\s*\(\s*strict_types|\bcatch\s*\(\s*Throwable/', $contents );
		$this->assertStringStartsWith( '<?php', $contents );
	}

	/**
	 * The loader and the normal plugin load both load nopanic.php: no redeclaration, no warning, one boot.
	 */
	public function test_loading_the_plugin_twice_boots_once(): void {
		$plugin_file = dirname( NOPANIC_PLUGIN_FILE ) . '/nopanic.php';
		$plugins     = dirname( dirname( $plugin_file ) );

		$this->assertSame( 'nopanic', basename( dirname( $plugin_file ) ) );

		$directory = sys_get_temp_dir() . '/nopanic-double-' . wp_generate_password( 8, false );
		mkdir( $directory );
		$this->directories[] = $directory;

		$loader = $directory . '/loader.php';
		file_put_contents( $loader, ( new Loader() )->contents() );

		$runner = $directory . '/runner.php';
		file_put_contents(
			$runner,
			'<?php error_reporting( E_ALL ); ini_set( "display_errors", "1" );'
			. ' define( "ABSPATH", "/" ); define( "WP_PLUGIN_DIR", ' . var_export( $plugins, true ) . ' );'
			. ' $hooks = 0;'
			. ' function get_option( $name, $default = false ) { return "active_plugins" === $name ? array( "nopanic/nopanic.php" ) : $default; }'
			. ' function is_multisite() { return false; }'
			. ' function add_action() { global $hooks; $hooks++; return true; }'
			. ' function is_admin() { return false; }'
			. ' function wp_get_environment_type() { return "production"; }'
			. ' require ' . var_export( $loader, true ) . ';'
			. ' include_once ' . var_export( $plugin_file, true ) . ';'
			. ' echo "hooks:" . $hooks . "|boot:" . ( class_exists( "NoPanic\\WordPress\\Plugin", false ) ? "yes" : "no" );'
		);

		$output = (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $runner ) . ' 2>&1' );

		$this->assertSame( 'hooks:2|boot:yes', $output );
	}

	/**
	 * Other operations than install and remove do nothing.
	 */
	public function test_an_unknown_operation_does_nothing(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( Loader::ACTION );
		$_POST['operation']   = 'something';

		Loader::process_request();

		$this->assertFalse( ( new Loader() )->isInstalled() );
	}

	/**
	 * Submitting the button installs and removes, and tells the result once.
	 */
	public function test_the_button_installs_and_removes(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( Loader::ACTION );

		$_POST['operation'] = 'install';
		Loader::process_request();
		$this->assertTrue( ( new Loader() )->isInstalled() );

		$_POST['operation'] = 'remove';
		Loader::process_request();
		$this->assertFalse( ( new Loader() )->isInstalled() );
	}

	/**
	 * Without a valid nonce the action dies.
	 */
	public function test_the_action_without_a_valid_nonce_dies(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = 'invalid';
		$_POST['operation']   = 'install';

		$this->expectException( \WPDieException::class );

		try {
			Loader::process_request();
		} finally {
			$this->assertFalse( ( new Loader() )->isInstalled() );
		}
	}

	/**
	 * Without manage_options the action dies, even with a nonce.
	 */
	public function test_the_action_without_the_capability_dies(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( Loader::ACTION );
		$_POST['operation']   = 'install';

		$this->expectException( \WPDieException::class );

		try {
			Loader::process_request();
		} finally {
			$this->assertFalse( ( new Loader() )->isInstalled() );
		}
	}

	/**
	 * The settings screen offers the right button for the state.
	 */
	public function test_the_screen_shows_the_button_for_the_state(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Loader::register();

		$html = $this->render_screen();
		$this->assertStringContainsString( 'Load NoPanic before other plugins', $html );
		$this->assertStringNotContainsString( 'Remove early loader', $html );

		( new Loader() )->install();

		$html = $this->render_screen();
		$this->assertStringContainsString( 'Remove early loader', $html );
		$this->assertStringNotContainsString( 'Load NoPanic before other plugins', $html );
	}

	/**
	 * When writing fails, the screen shows the code to place by hand, escaped.
	 */
	public function test_a_failed_write_shows_the_manual_instructions(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Loader::register();
		SettingsPage::store_result(
			array(
				'ok'      => false,
				'message' => 'Could not write.',
				'manual'  => array(
					'path'     => Loader::path(),
					'contents' => ( new Loader() )->contents(),
				),
			)
		);

		$html = $this->render_screen();

		$this->assertStringContainsString( 'Could not write.', $html );
		$this->assertStringContainsString( '<pre', $html );
		$this->assertStringContainsString( 'Plugin Name: NoPanic early loader', $html );
		$this->assertStringContainsString( 'WP_PLUGIN_DIR . &#039;/nopanic/nopanic.php&#039;', $html );
		$this->assertStringNotContainsString( 'Could not write.', $this->render_screen() );
	}

	/**
	 * When the site disallows file changes, nothing is written and the screen shows the code to place by hand.
	 */
	public function test_disallowed_file_changes_show_the_manual_instructions(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Loader::register();
		$contexts = array();
		add_filter(
			'file_mod_allowed',
			static function ( $allowed, $context ) use ( &$contexts ): bool {
				$contexts[] = $context;

				return false;
			},
			10,
			2
		);

		$this->assertFalse( ( new Loader() )->install() );
		$this->assertFalse( ( new Loader() )->isInstalled() );
		$this->assertContains( Loader::ACTION, $contexts );

		$_REQUEST['_wpnonce'] = wp_create_nonce( Loader::ACTION );
		$_POST['operation']   = 'install';
		Loader::process_request();

		$html = $this->render_screen();

		$this->assertFalse( ( new Loader() )->isInstalled() );
		$this->assertStringContainsString( 'This site does not allow plugins to change files', $html );
		$this->assertStringContainsString( 'Plugin Name: NoPanic early loader', $html );
	}

	/**
	 * The screen explains that the early loader needs the folder nopanic when the plugin is in another folder.
	 */
	public function test_the_screen_warns_when_the_plugin_folder_is_not_nopanic(): void {
		global $wp_plugin_paths;

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Loader::register();
		$saved_paths = $wp_plugin_paths;
		$warning     = 'The early loader only works when the plugin folder is named nopanic';

		try {
			$wp_plugin_paths = array( wp_normalize_path( WP_PLUGIN_DIR . '/nopanic-main' ) => wp_normalize_path( dirname( NOPANIC_PLUGIN_FILE ) ) );
			$this->assertStringContainsString( $warning, $this->render_screen() );

			$wp_plugin_paths = array( wp_normalize_path( WP_PLUGIN_DIR . '/nopanic' ) => wp_normalize_path( dirname( NOPANIC_PLUGIN_FILE ) ) );
			$this->assertStringNotContainsString( $warning, $this->render_screen() );
		} finally {
			$wp_plugin_paths = $saved_paths;
		}
	}

	/**
	 * Renders the settings screen.
	 *
	 * @return string
	 */
	private function render_screen(): string {
		ob_start();
		SettingsPage::render();

		return (string) ob_get_clean();
	}

	/**
	 * Uninstalling removes the option, the user meta, the result transients and the loader.
	 */
	public function test_uninstall_removes_everything_the_plugin_stored(): void {
		$user_id = self::factory()->user->create();
		update_option( Settings::OPTION, array( 'key' => 'np_x' ) );
		update_user_meta( $user_id, Notices::DISMISSED_META, '1' );
		set_transient( 'nopanic_test_result_' . $user_id, array( 'ok' => true ), HOUR_IN_SECONDS );
		SettingsPage::store_result( array( 'ok' => true ) );
		set_transient( 'other_transient', 'keep', HOUR_IN_SECONDS );
		( new Loader() )->install();

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'nopanic/nopanic.php' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Core constant.
		}

		require dirname( NOPANIC_PLUGIN_FILE ) . '/uninstall.php';

		wp_cache_flush();

		$this->assertFalse( get_option( Settings::OPTION ) );
		$this->assertSame( '', get_user_meta( $user_id, Notices::DISMISSED_META, true ) );
		$this->assertFalse( get_transient( 'nopanic_test_result_' . $user_id ) );
		$this->assertFalse( get_transient( 'nopanic_test_result_' . get_current_user_id() ) );
		$this->assertSame( 'keep', get_transient( 'other_transient' ) );
		$this->assertFalse( ( new Loader() )->isInstalled() );
	}
}
