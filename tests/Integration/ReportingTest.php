<?php
/**
 * What a report carries about the user, and the filter nopanic_before_send.
 *
 * @package NoPanic
 */

namespace NoPanic\WordPress\Tests\Integration;

use NoPanic\WordPress\Plugin;
use NoPanic\WordPress\Settings;
use NoPanic\WordPress\Tests\Support\FakeSender;
use Pixels\NoPanic\Client\Client;
use Pixels\NoPanic\Client\Config;
use Pixels\NoPanic\Client\Store\MemoryStore;
use ReflectionProperty;
use RuntimeException;
use WP_UnitTestCase;

/**
 * Uses a client like the one Plugin::boot() makes, with a sender that keeps the reports.
 */
final class ReportingTest extends WP_UnitTestCase {

	/**
	 * Keeps the reports.
	 *
	 * @var FakeSender
	 */
	private $sender;

	/**
	 * The client the plugin uses in these tests.
	 *
	 * @var Client
	 */
	private $client;

	/**
	 * Removes the variable a test sets and the client and settings it gave the plugin.
	 */
	public function tear_down(): void {
		putenv( 'NOPANIC_SEND_USER_EMAIL' );
		self::set_plugin_property( 'client', null );
		self::set_plugin_property( 'settings', null );

		parent::tear_down();
	}

	/**
	 * A logged in user is sent with id and roles, and without e-mail address by default.
	 */
	public function test_the_user_is_sent_without_email_by_default(): void {
		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $user_id );
		$this->use_plugin_client();

		Plugin::identify_user();
		$report = $this->report();

		$this->assertSame(
			array(
				'id'    => (string) $user_id,
				'roles' => array( 'editor' ),
			),
			$report['user']
		);
	}

	/**
	 * The e-mail address is sent when a variable switches it on.
	 */
	public function test_the_email_is_sent_when_a_variable_switches_it_on(): void {
		putenv( 'NOPANIC_SEND_USER_EMAIL=on' );
		$user_id = self::factory()->user->create( array( 'user_email' => 'editor@example.org' ) );
		wp_set_current_user( $user_id );
		$this->use_plugin_client();

		Plugin::identify_user();

		$this->assertSame( 'editor@example.org', $this->report()['user']['email'] );
	}

	/**
	 * The e-mail address is sent when the option switches it on.
	 */
	public function test_the_email_is_sent_when_the_option_switches_it_on(): void {
		update_option( Settings::OPTION, array( 'send_user_email' => true ) );
		$user_id = self::factory()->user->create( array( 'user_email' => 'author@example.org' ) );
		wp_set_current_user( $user_id );
		$this->use_plugin_client();

		Plugin::identify_user();

		$this->assertSame( 'author@example.org', $this->report()['user']['email'] );
	}

	/**
	 * An anonymous visitor sets no user.
	 */
	public function test_an_anonymous_visitor_sets_no_user(): void {
		wp_set_current_user( 0 );
		$this->use_plugin_client();

		Plugin::identify_user();

		$this->assertNull( $this->report()['user'] );
	}

	/**
	 * A user that is only known after init, such as with REST cookie authentication, is added before sending.
	 */
	public function test_a_user_known_after_init_is_added_before_sending(): void {
		$this->use_plugin_client();
		$user_id = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $user_id );

		$this->assertSame(
			array(
				'id'    => (string) $user_id,
				'roles' => array( 'author' ),
			),
			$this->report()['user']
		);
	}

	/**
	 * A filter that changes the payload changes what is sent.
	 */
	public function test_a_before_send_filter_changes_what_is_sent(): void {
		$this->use_plugin_client();
		add_filter(
			'nopanic_before_send',
			static function ( array $payload ): array {
				$payload['exception']['message'] = '[scrubbed]';

				return $payload;
			}
		);

		$this->assertSame( '[scrubbed]', $this->report()['exception']['message'] );
	}

	/**
	 * A filter that returns null, returns something else than an array or throws drops the report,
	 * since it may exist to scrub data.
	 *
	 * @dataProvider dropping_filters
	 *
	 * @param callable $filter Filter for nopanic_before_send.
	 */
	public function test_a_before_send_filter_can_drop_the_report( callable $filter ): void {
		$this->use_plugin_client();
		add_filter( 'nopanic_before_send', $filter );

		$this->client->report( new RuntimeException( 'Dropped' ) );

		$this->assertSame( array(), $this->sender->payloads );
	}

	/**
	 * Filters that drop the report.
	 *
	 * @return array<string, array{0: callable}>
	 */
	public function dropping_filters(): array {
		return array(
			'null'      => array( '__return_null' ),
			'non-array' => array( '__return_true' ),
			'throws'    => array(
				static function (): void {
					throw new RuntimeException( 'Broken filter' );
				},
			),
		);
	}

	/**
	 * Gives the plugin a client like boot() makes, with the current settings and the fake sender.
	 */
	private function use_plugin_client(): void {
		$settings     = Settings::current();
		$this->sender = new FakeSender();
		$this->client = new Client(
			Config::fromArray(
				array(
					'key'                 => 'np_test',
					'stage'               => 'production',
					'enabledEnvironments' => array( 'production' ),
				)
			),
			$this->sender,
			new MemoryStore(),
			true
		);
		$this->client->beforeSend( array( Plugin::class, 'before_send' ) );

		self::set_plugin_property( 'client', $this->client );
		self::set_plugin_property( 'settings', $settings );
	}

	/**
	 * Reports an exception and returns the one report that was sent.
	 *
	 * @return array<string, mixed>
	 */
	private function report(): array {
		$this->client->report( new RuntimeException( 'Reported' ) );

		$this->assertCount( 1, $this->sender->payloads );

		return $this->sender->payloads[0];
	}

	/**
	 * Sets a private static property of Plugin.
	 *
	 * @param string $name  Property name.
	 * @param mixed  $value Value.
	 */
	private static function set_plugin_property( string $name, $value ): void {
		$property = new ReflectionProperty( Plugin::class, $name );

		if ( PHP_VERSION_ID < 80100 ) {
			$property->setAccessible( true );
		}

		$property->setValue( null, $value );
	}
}
