<?php
/**
 * Settings read from the option, constants and environment variables.
 *
 * @package NoPanic
 */

namespace NoPanic\WordPress\Tests\Integration;

use NoPanic\WordPress\Settings;
use Pixels\NoPanic\Client\Config;
use WP_UnitTestCase;

/**
 * Settings behaviour.
 */
final class SettingsTest extends WP_UnitTestCase {

	private const FRAMEWORK = 'WordPress';

	private const VARIABLES = array(
		'NOPANIC_KEY',
		'NOPANIC_STAGE',
		'NOPANIC_ENABLED_ENVIRONMENTS',
		'NOPANIC_SEND_USER_EMAIL',
		'NOPANIC_SEND_REQUEST_BODY',
		'NOPANIC_REPORT_WARNINGS',
		'NOPANIC_APP_VERSION',
	);

	/**
	 * Removes environment variables set by a test.
	 */
	public function tear_down(): void {
		foreach ( self::VARIABLES as $name ) {
			putenv( $name );
		}

		parent::tear_down();
	}

	/**
	 * The defaults.
	 */
	public function test_the_defaults(): void {
		$settings = Settings::current();

		$this->assertNull( $settings->key() );
		$this->assertSame( wp_get_environment_type(), $settings->stage() );
		$this->assertSame( array( 'production', 'staging' ), $settings->enabledEnvironments() );
		$this->assertFalse( $settings->sendUserEmail() );
		$this->assertFalse( $settings->sendRequestBody() );
		$this->assertTrue( $settings->reportWarnings() );
		$this->assertFalse( $settings->isLocked( 'key' ) );
		$this->assertFalse( $settings->isActive() );
	}

	/**
	 * The option is used.
	 */
	public function test_the_option_is_used(): void {
		update_option(
			Settings::OPTION,
			array(
				'key'                  => ' np_option ',
				'stage'                => 'staging',
				'enabled_environments' => array( 'staging', 'qa' ),
				'send_user_email'      => true,
				'send_request_body'    => true,
				'report_warnings'      => false,
			)
		);

		$settings = Settings::current();

		$this->assertSame( 'np_option', $settings->key() );
		$this->assertSame( 'staging', $settings->stage() );
		$this->assertSame( array( 'staging', 'qa' ), $settings->enabledEnvironments() );
		$this->assertTrue( $settings->sendUserEmail() );
		$this->assertTrue( $settings->sendRequestBody() );
		$this->assertFalse( $settings->reportWarnings() );
		$this->assertTrue( $settings->isActive() );
	}

	/**
	 * An environment variable wins over the option.
	 */
	public function test_an_environment_variable_wins_over_the_option(): void {
		update_option(
			Settings::OPTION,
			array(
				'key'   => 'np_option',
				'stage' => 'staging',
			)
		);
		putenv( 'NOPANIC_STAGE=prod' );
		putenv( 'NOPANIC_SEND_USER_EMAIL=Yes' );
		putenv( 'NOPANIC_REPORT_WARNINGS=off' );
		putenv( 'NOPANIC_ENABLED_ENVIRONMENTS=prod, qa,,' );

		$settings = Settings::current();

		$this->assertSame( 'prod', $settings->stage() );
		$this->assertTrue( $settings->isLocked( 'stage' ) );
		$this->assertFalse( $settings->isLocked( 'key' ) );
		$this->assertSame( 'np_option', $settings->key() );
		$this->assertTrue( $settings->sendUserEmail() );
		$this->assertFalse( $settings->reportWarnings() );
		$this->assertSame( array( 'prod', 'qa' ), $settings->enabledEnvironments() );
		$this->assertTrue( $settings->isActive() );
	}

	/**
	 * A variable that is not a boolean does not lock the field.
	 */
	public function test_a_variable_that_is_not_a_boolean_does_not_lock_the_field(): void {
		update_option( Settings::OPTION, array( 'send_request_body' => true ) );
		putenv( 'NOPANIC_SEND_REQUEST_BODY=maybe' );

		$settings = Settings::current();

		$this->assertFalse( $settings->isLocked( 'send_request_body' ) );
		$this->assertTrue( $settings->sendRequestBody() );
	}

	/**
	 * Sanitize cleans the input.
	 */
	public function test_sanitize_cleans_the_input(): void {
		$clean = Settings::sanitize(
			array(
				'key'                  => "  np_key\n",
				'stage'                => ' local ',
				'enabled_environments' => 'production, ,staging,production',
				'send_request_body'    => '1',
			)
		);

		$this->assertSame(
			array(
				'key'                  => 'np_key',
				'stage'                => 'local',
				'enabled_environments' => array( 'production', 'staging' ),
				'send_user_email'      => false,
				'send_request_body'    => true,
				'report_warnings'      => false,
			),
			$clean
		);
	}

	/**
	 * Sanitize keeps the saved value of a locked field.
	 */
	public function test_sanitize_keeps_the_saved_value_of_a_locked_field(): void {
		update_option( Settings::OPTION, array( 'key' => 'np_saved' ) );
		putenv( 'NOPANIC_KEY=np_env' );

		$clean = Settings::sanitize(
			array(
				'key'   => '',
				'stage' => 'prod',
			)
		);

		$this->assertSame( 'np_saved', $clean['key'] );
		$this->assertSame( 'prod', $clean['stage'] );
	}

	/**
	 * Sanitize does not invent a value for a locked field.
	 */
	public function test_sanitize_does_not_invent_a_value_for_a_locked_field(): void {
		putenv( 'NOPANIC_KEY=np_env' );

		$this->assertArrayNotHasKey( 'key', Settings::sanitize( array( 'key' => '' ) ) );
	}

	/**
	 * Client options.
	 */
	public function test_client_options(): void {
		update_option(
			Settings::OPTION,
			array(
				'key'               => 'np_option',
				'stage'             => 'production',
				'send_request_body' => true,
			)
		);
		putenv( 'NOPANIC_APP_VERSION=1.2.3' );

		$options = Settings::current()->clientOptions();

		$this->assertArrayNotHasKey( 'errorLevels', $options );
		$this->assertSame( 'np_option', $options['key'] );
		$this->assertSame( 'production', $options['stage'] );
		$this->assertSame( array( 'production', 'staging' ), $options['enabledEnvironments'] );
		$this->assertTrue( $options['sendRequestBody'] );
		$this->assertSame( '1.2.3', $options['applicationVersion'] );
		$this->assertSame( strtolower( self::FRAMEWORK ), $options['framework'] );
		$this->assertSame( get_bloginfo( 'version' ), $options['frameworkVersion'] );
		$this->assertSame( 'nopanic/wordpress ' . NOPANIC_PLUGIN_VERSION, $options['notifier'] );
		$this->assertSame( NOPANIC_CLIENT_VERSION, $options['clientVersion'] );
		$this->assertSame( ABSPATH, $options['applicationPath'] );

		$config = Config::fromArray( $options );

		$this->assertSame( 'np_option', $config->key );
		$this->assertSame( strtolower( self::FRAMEWORK ), $config->framework );
	}

	/**
	 * Client options with warnings off report no levels.
	 */
	public function test_client_options_with_warnings_off_report_no_levels(): void {
		update_option( Settings::OPTION, array( 'report_warnings' => false ) );

		$options = Settings::current()->clientOptions();

		$this->assertSame( 0, $options['errorLevels'] );
		$this->assertSame( 0, Config::fromArray( $options )->errorLevels );
	}

	/**
	 * It is inactive without a key or in a disabled stage.
	 */
	public function test_it_is_inactive_without_a_key_or_in_a_disabled_stage(): void {
		update_option( Settings::OPTION, array( 'stage' => 'production' ) );
		$this->assertFalse( Settings::current()->isActive() );

		update_option(
			Settings::OPTION,
			array(
				'key'   => 'np_option',
				'stage' => 'local',
			)
		);
		$this->assertFalse( Settings::current()->isActive() );
	}

	/**
	 * The option is registered with the sanitize callback.
	 */
	public function test_the_option_is_registered_with_the_sanitize_callback(): void {
		Settings::register();

		$registered = get_registered_settings();

		$this->assertArrayHasKey( Settings::OPTION, $registered );
		$this->assertSame( array( Settings::class, 'sanitize' ), $registered[ Settings::OPTION ]['sanitize_callback'] );
	}

	/**
	 * Constants cannot be undefined, so these tests run in their own process.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_constant_wins_over_the_option_and_locks_the_field(): void {
		define( 'NOPANIC_KEY', 'np_const' );
		define( 'NOPANIC_REPORT_WARNINGS', false );
		define( 'NOPANIC_ENABLED_ENVIRONMENTS', array( 'production', 'qa' ) );
		update_option( Settings::OPTION, array( 'key' => 'np_option' ) );

		$settings = Settings::current();

		$this->assertSame( 'np_const', $settings->key() );
		$this->assertTrue( $settings->isLocked( 'key' ) );
		$this->assertFalse( $settings->reportWarnings() );
		$this->assertTrue( $settings->isLocked( 'report_warnings' ) );
		$this->assertSame( array( 'production', 'qa' ), $settings->enabledEnvironments() );
	}

	/**
	 * Review focus 4: saving the form must not overwrite the option with a constant's value or an empty one.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_saving_the_form_does_not_overwrite_the_key_that_a_constant_sets(): void {
		define( 'NOPANIC_KEY', 'np_const' );
		update_option( Settings::OPTION, array( 'key' => 'np_option' ) );

		update_option( Settings::OPTION, Settings::sanitize( array( 'key' => '' ) ) );

		$this->assertSame( 'np_option', get_option( Settings::OPTION )['key'] );
	}

	/**
	 * Sanitize survives input that is not an array and keeps locked values.
	 */
	public function test_sanitize_accepts_input_that_is_not_an_array(): void {
		update_option( Settings::OPTION, array( 'key' => 'np_saved' ) );
		putenv( 'NOPANIC_KEY=np_env' );

		foreach ( array( null, 'x' ) as $input ) {
			$clean = Settings::sanitize( $input );

			$this->assertSame( 'np_saved', $clean['key'] );
			$this->assertFalse( $clean['report_warnings'] );
		}
	}

	/**
	 * A whitespace-only variable counts as not set.
	 */
	public function test_a_whitespace_only_variable_does_not_lock_the_field(): void {
		update_option( Settings::OPTION, array( 'key' => 'np_option' ) );
		putenv( 'NOPANIC_KEY=   ' );

		$settings = Settings::current();

		$this->assertFalse( $settings->isLocked( 'key' ) );
		$this->assertSame( 'np_option', $settings->key() );
	}

	/**
	 * A whitespace-only constant counts as not set.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_whitespace_only_constant_does_not_lock_the_field(): void {
		define( 'NOPANIC_KEY', " \t" );
		update_option( Settings::OPTION, array( 'key' => 'np_option' ) );

		$settings = Settings::current();

		$this->assertFalse( $settings->isLocked( 'key' ) );
		$this->assertSame( 'np_option', $settings->key() );
	}
}
