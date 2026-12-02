<?php
/**
 * The settings screen, the test report action and the notice without a key.
 *
 * @package NoPanic
 */

namespace NoPanic\WordPress\Tests\Integration;

use NoPanic\WordPress\Admin\Notices;
use NoPanic\WordPress\Admin\SettingsPage;
use NoPanic\WordPress\Settings;
use NoPanic\WordPress\Tests\Support\IngestServer;
use WP_UnitTestCase;

// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- The tests choose the admin screen.

/**
 * Settings screen behaviour.
 */
final class SettingsPageTest extends WP_UnitTestCase {

	/**
	 * Removes what a test sets.
	 */
	public function tear_down(): void {
		putenv( 'NOPANIC_ENDPOINT' );
		putenv( 'NOPANIC_STAGE' );
		unset( $_REQUEST['_wpnonce'], $GLOBALS['pagenow'] );
		$GLOBALS['pagenow'] = 'index.php';

		parent::tear_down();
	}

	/**
	 * Renders the screen as the given user.
	 *
	 * @param string $role Role of the user.
	 * @return string
	 */
	private function render_as( string $role ): string {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );

		return $this->render_as_current();
	}

	/**
	 * The menu item is under Settings and needs manage_options.
	 */
	public function test_the_page_is_under_settings(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		SettingsPage::add_menu();

		$this->assertNotEmpty( get_plugin_page_hook( 'nopanic', 'options-general.php' ) );
		$this->assertTrue( current_user_can( 'manage_options' ) );
	}

	/**
	 * A user without manage_options does not get the page.
	 */
	public function test_a_user_without_manage_options_does_not_get_the_page(): void {
		$this->expectException( \WPDieException::class );

		$this->render_as( 'editor' );
	}

	/**
	 * An administrator gets the fields and the test button.
	 */
	public function test_an_administrator_gets_the_form(): void {
		$html = $this->render_as( 'administrator' );

		$this->assertStringContainsString( 'name="nopanic_settings[key]"', $html );
		$this->assertStringContainsString( 'name="nopanic_settings[stage]"', $html );
		$this->assertStringContainsString( 'name="nopanic_settings[enabled_environments][]"', $html );
		$this->assertStringContainsString( 'value="local"', $html );
		$this->assertStringContainsString( 'quota', $html );
		$this->assertStringContainsString( 'value="nopanic_test"', $html );
		$this->assertStringContainsString( 'Send test report', $html );
		$this->assertStringNotContainsString( 'readonly', $html );
	}

	/**
	 * Task 6 hangs the loader section on an action.
	 */
	public function test_the_loader_section_has_a_hook(): void {
		add_action(
			'nopanic_settings_loader_section',
			static function (): void {
				echo '<p>loader here</p>';
			}
		);

		$this->assertStringContainsString( '<p>loader here</p>', $this->render_as( 'administrator' ) );
	}

	/**
	 * The key is shown as a placeholder with its last four characters, never as a value.
	 */
	public function test_the_key_is_masked(): void {
		update_option( Settings::OPTION, array( 'key' => 'np_secretkey_abcd' ) );

		$html = $this->render_as( 'administrator' );

		$this->assertStringContainsString( 'type="password"', $html );
		$this->assertStringContainsString( 'placeholder="••••••••abcd"', $html );
		$this->assertStringNotContainsString( 'np_secretkey', $html );
		$this->assertStringContainsString( 'nopanic_settings[remove_key]', $html );
	}

	/**
	 * Without a key there is nothing to remove.
	 */
	public function test_without_a_key_there_is_no_remove_checkbox(): void {
		$this->assertStringNotContainsString( 'remove_key', $this->render_as( 'administrator' ) );
	}

	/**
	 * An empty key field keeps the stored key, and the checkbox removes it.
	 */
	public function test_an_empty_key_keeps_the_stored_key_and_the_checkbox_removes_it(): void {
		update_option( Settings::OPTION, array( 'key' => 'np_keep' ) );

		$this->assertSame( 'np_keep', Settings::sanitize( array( 'key' => '' ) )['key'] );
		$this->assertSame( 'np_keep', Settings::sanitize( array() )['key'] );
		$this->assertSame( 'np_new', Settings::sanitize( array( 'key' => ' np_new ' ) )['key'] );
		$this->assertSame(
			'',
			Settings::sanitize(
				array(
					'key'        => '',
					'remove_key' => '1',
				)
			)['key']
		);
	}

	/**
	 * Checkboxes follow the saved environments.
	 */
	public function test_the_environments_are_checked_from_the_settings(): void {
		update_option( Settings::OPTION, array( 'enabled_environments' => array( 'local', 'qa' ) ) );

		$html = $this->render_as( 'administrator' );

		$this->assertMatchesRegularExpression( '/value="local"\s+checked=\'checked\'|checked=\'checked\'[^>]*value="local"/', $html );
		$this->assertMatchesRegularExpression( '/value="qa"/', $html );
		$this->assertDoesNotMatchRegularExpression( '/value="production"\s+checked/', $html );
	}

	/**
	 * A saved environment in another case checks the matching checkbox instead of adding one.
	 */
	public function test_the_environments_are_checked_whatever_their_case(): void {
		update_option( Settings::OPTION, array( 'enabled_environments' => array( 'Production' ) ) );

		$html = $this->render_as( 'administrator' );

		$this->assertMatchesRegularExpression( '/value="production"\s+checked=\'checked\'/', $html );
		$this->assertStringNotContainsString( 'value="Production"', $html );
	}

	/**
	 * Constants cannot be undefined, so this test runs in its own process.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_constant_makes_the_field_readonly_and_explains_why(): void {
		define( 'NOPANIC_KEY', 'np_const_wxyz' );
		define( 'NOPANIC_SEND_USER_EMAIL', true );

		$html = $this->render_as( 'administrator' );

		$this->assertMatchesRegularExpression( '/<input[^>]*name="nopanic_settings\[key\]"[^>]*readonly/', $html );
		$this->assertStringContainsString( 'Set by NOPANIC_KEY in wp-config.php or the environment.', $html );
		$this->assertStringContainsString( 'Set by NOPANIC_SEND_USER_EMAIL in wp-config.php or the environment.', $html );
		$this->assertStringContainsString( '••••••••wxyz', $html );
		$this->assertStringNotContainsString( 'np_const', $html );
		$this->assertStringNotContainsString( 'remove_key', $html );
		$this->assertStringNotContainsString( 'Set by NOPANIC_STAGE', $html );
	}

	/**
	 * The test action without a valid nonce dies.
	 */
	public function test_the_test_action_without_a_valid_nonce_dies(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = 'invalid';

		$this->expectException( \WPDieException::class );

		SettingsPage::process_test_request();
	}

	/**
	 * The test action without the capability dies, even with a nonce.
	 */
	public function test_the_test_action_without_the_capability_dies(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'nopanic_test' );

		$this->expectException( \WPDieException::class );

		SettingsPage::process_test_request();
	}

	/**
	 * The result is kept for this user only, shown once as a notice and then deleted.
	 */
	public function test_the_result_is_shown_once_as_a_notice(): void {
		$ingest = new IngestServer();
		putenv( 'NOPANIC_ENDPOINT=' . $ingest->url() );
		update_option( Settings::OPTION, array( 'key' => 'np_page' ) );
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user_id );
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'nopanic_test' );

		SettingsPage::process_test_request();

		$this->assertCount( 1, $ingest->requests() );

		$html = $this->render_as_current();

		$this->assertStringContainsString( 'notice-success', $html );
		$this->assertStringContainsString( 'Test report sent. Check your project on nopanic.app.', $html );
		$this->assertStringNotContainsString( 'notice-error', $this->render_as_current() );
		$this->assertStringNotContainsString( 'Test report sent.', $this->render_as_current() );
	}

	/**
	 * A failed test is shown as an error and is not visible to another user.
	 */
	public function test_a_failed_result_is_an_error_for_that_user_only(): void {
		update_option( Settings::OPTION, array( 'key' => '' ) );
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user_id );
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'nopanic_test' );

		SettingsPage::process_test_request();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertStringNotContainsString( 'No NoPanic key', $this->render_as_current() );

		wp_set_current_user( $user_id );
		$html = $this->render_as_current();

		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringContainsString( 'No NoPanic key. Add it below or define NOPANIC_KEY.', $html );
	}

	/**
	 * Renders the screen for the current user.
	 *
	 * @return string
	 */
	private function render_as_current(): string {
		SettingsPage::register_fields();

		ob_start();

		try {
			SettingsPage::render();

			return (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}

	/**
	 * The notice without a key.
	 */
	public function test_the_notice_shows_without_a_key_and_not_after_dismissing(): void {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user_id );
		$GLOBALS['pagenow'] = 'plugins.php';

		ob_start();
		Notices::render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'https://nopanic.app/register', $html );
		$this->assertStringContainsString( 'page=nopanic', $html );
		$this->assertStringContainsString( 'action=nopanic_dismiss_key_notice', $html );

		$_REQUEST['_wpnonce'] = wp_create_nonce( 'nopanic_dismiss_key_notice' );
		Notices::process_dismissal();

		$this->assertSame( '1', get_user_meta( $user_id, 'nopanic_dismissed_key_notice', true ) );

		ob_start();
		Notices::render();

		$this->assertSame( '', (string) ob_get_clean() );
	}

	/**
	 * The notice stays away when there is a key, on other screens and for users who cannot change the settings.
	 */
	public function test_the_notice_stays_away_when_it_does_not_apply(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$GLOBALS['pagenow'] = 'edit.php';

		ob_start();
		Notices::render();
		$this->assertSame( '', (string) ob_get_clean() );

		$GLOBALS['pagenow'] = 'index.php';
		update_option( Settings::OPTION, array( 'key' => 'np_there' ) );

		ob_start();
		Notices::render();
		$this->assertSame( '', (string) ob_get_clean() );

		delete_option( Settings::OPTION );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		ob_start();
		Notices::render();
		$this->assertSame( '', (string) ob_get_clean() );
	}

	/**
	 * Dismissing needs a valid nonce.
	 */
	public function test_dismissing_without_a_valid_nonce_dies(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = 'invalid';

		$this->expectException( \WPDieException::class );

		Notices::process_dismissal();
	}
}
