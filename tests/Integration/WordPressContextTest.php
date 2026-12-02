<?php
/**
 * The WordPress context, the entry point and the application frames.
 *
 * @package NoPanic
 */

namespace NoPanic\WordPress\Tests\Integration;

use NoPanic\WordPress\EntryPoint;
use NoPanic\WordPress\Plugin;
use NoPanic\WordPress\WordPressContext;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Context behaviour.
 */
final class WordPressContextTest extends WP_UnitTestCase {

	private const GROUP = 'WordPress';

	/**
	 * Restores the request globals a test changes.
	 */
	public function tear_down(): void {
		unset( $_REQUEST['action'], $_GET['page'] );
		$GLOBALS['pagenow'] = 'index.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		set_current_screen( 'front' );

		parent::tear_down();
	}

	/**
	 * The group holds the WordPress version, the active theme and the active plugins.
	 */
	public function test_the_group_holds_the_version_the_theme_and_the_plugins(): void {
		switch_theme( 'twentytwentythree' );
		update_option( 'active_plugins', array( 'akismet/akismet.php', 'hello.php' ) );

		$akismet = get_file_data( WP_PLUGIN_DIR . '/akismet/akismet.php', array( 'Version' => 'Version' ) );
		$group   = ( new WordPressContext() )->provide()['attributes']['wordpress'];

		$this->assertSame( get_bloginfo( 'version' ), $group['version'] );
		$this->assertFalse( $group['multisite'] );
		$this->assertSame( get_locale(), $group['locale'] );
		$this->assertSame( wp_get_environment_type(), $group['environment_type'] );
		$this->assertSame( WP_DEBUG, $group['wp_debug'] );
		$this->assertSame( 'Twenty Twenty-Three', $group['theme']['name'] );
		$this->assertSame( wp_get_theme()->get( 'Version' ), $group['theme']['version'] );
		$this->assertNull( $group['parent_theme'] );
		$this->assertContains( 'akismet@' . $akismet['Version'], $group['plugins'] );
	}

	/**
	 * A child theme reports its parent.
	 */
	public function test_a_child_theme_reports_its_parent(): void {
		switch_theme( 'block-theme-child' );

		$child  = wp_get_theme( 'block-theme-child' );
		$parent = wp_get_theme( 'block-theme' );
		$group  = ( new WordPressContext() )->provide()['attributes']['wordpress'];

		$this->assertSame(
			array(
				'name'    => $child->get( 'Name' ),
				'version' => $child->get( 'Version' ),
			),
			$group['theme']
		);
		$this->assertSame(
			array(
				'name'    => $parent->get( 'Name' ),
				'version' => $parent->get( 'Version' ),
			),
			$group['parent_theme']
		);
	}

	/**
	 * The filter nopanic_context can add a group.
	 */
	public function test_the_context_filter_can_add_a_group(): void {
		add_filter(
			'nopanic_context',
			static function ( array $groups ): array {
				$groups['shop'] = array( 'orders' => 3 );

				return $groups;
			}
		);

		$attributes = ( new WordPressContext() )->provide()['attributes'];

		$this->assertSame( array( 'orders' => 3 ), $attributes['shop'] );
		$this->assertArrayHasKey( strtolower( self::GROUP ), $attributes );
	}

	/**
	 * A filter that returns no array keeps the unfiltered groups.
	 */
	public function test_a_context_filter_that_returns_no_array_is_ignored(): void {
		add_filter( 'nopanic_context', '__return_null' );

		$this->assertArrayHasKey( strtolower( self::GROUP ), ( new WordPressContext() )->provide()['attributes'] );
	}

	/**
	 * A context filter that throws keeps the unfiltered groups.
	 */
	public function test_a_context_filter_that_throws_is_ignored(): void {
		add_filter(
			'nopanic_context',
			static function (): array {
				throw new \RuntimeException( 'Broken filter' );
			}
		);

		$group = ( new WordPressContext() )->provide()['attributes'][ strtolower( self::GROUP ) ];

		$this->assertSame( get_bloginfo( 'version' ), $group['version'] );
	}

	/**
	 * Broken theme data leaves the other fields in place.
	 */
	public function test_broken_theme_data_keeps_the_other_fields(): void {
		update_option( 'active_plugins', array( 'hello.php' ) );
		add_filter(
			'stylesheet',
			static function (): string {
				throw new \RuntimeException( 'Broken theme' );
			}
		);

		$group = ( new WordPressContext() )->provide()['attributes'][ strtolower( self::GROUP ) ];

		$this->assertNull( $group['theme'] );
		$this->assertNull( $group['parent_theme'] );
		$this->assertSame( get_bloginfo( 'version' ), $group['version'] );
		$this->assertSame( get_locale(), $group['locale'] );
		$this->assertCount( 1, $group['plugins'] );
	}

	/**
	 * At most 100 plugins are listed.
	 */
	public function test_at_most_100_plugins_are_listed(): void {
		add_filter(
			'option_active_plugins',
			static function (): array {
				return array_fill( 0, 150, 'hello.php' );
			}
		);

		$this->assertCount( 100, ( new WordPressContext() )->provide()['attributes']['wordpress']['plugins'] );
	}

	/**
	 * An AJAX request is identified by its action.
	 */
	public function test_an_ajax_request_is_identified_by_its_action(): void {
		add_filter( 'wp_doing_ajax', '__return_true' );
		$_REQUEST['action'] = 'nopanic_save';

		$this->assertSame(
			array(
				'type'       => 'ajax',
				'identifier' => 'nopanic_save',
			),
			( new EntryPoint() )->detect()
		);
	}

	/**
	 * A cron request is identified by the hook that runs.
	 */
	public function test_a_cron_request_is_identified_by_the_running_hook(): void {
		add_filter( 'wp_doing_cron', '__return_true' );
		$entry_point = new EntryPoint();
		$detected    = null;

		add_action(
			'nopanic_cron_event',
			static function () use ( $entry_point, &$detected ): void {
				do_action( 'nopanic_nested' );
				$detected = $entry_point->detect();
			}
		);
		do_action( 'nopanic_cron_event' );

		$this->assertSame(
			array(
				'type'       => 'cron',
				'identifier' => 'nopanic_cron_event',
			),
			$detected
		);
	}

	/**
	 * An admin request is identified by the screen and its page.
	 */
	public function test_an_admin_request_is_identified_by_the_screen_and_page(): void {
		set_current_screen( 'dashboard' );
		$GLOBALS['pagenow'] = 'options-general.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$_GET['page']       = 'nopanic';

		$this->assertSame(
			array(
				'type'       => 'admin',
				'identifier' => 'options-general.php?page=nopanic',
			),
			( new EntryPoint() )->detect()
		);
	}

	/**
	 * A front end request leaves the entry point to the client.
	 */
	public function test_a_front_end_request_leaves_the_entry_point_to_the_client(): void {
		$entry_point = new EntryPoint();

		$this->assertNull( $entry_point->detect() );
		$this->assertSame( array(), $entry_point->provide() );
	}

	/**
	 * The detected entry point is what the provider gives the client.
	 */
	public function test_the_provider_gives_the_detected_entry_point(): void {
		add_filter( 'wp_doing_ajax', '__return_true' );
		$_REQUEST['action'] = 'nopanic_save';

		$this->assertSame(
			array(
				'entry_point' => array(
					'type'       => 'ajax',
					'identifier' => 'nopanic_save',
				),
			),
			( new EntryPoint() )->provide()
		);
	}

	/**
	 * A REST request is identified by its method and the route that matched.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_rest_request_is_identified_by_method_and_matched_route(): void {
		define( 'REST_REQUEST', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- a WordPress constant.
		$post_id     = self::factory()->post->create();
		$entry_point = new EntryPoint();
		$entry_point->register();

		rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/wp/v2/posts/' . $post_id ) );

		$this->assertSame(
			array(
				'type'       => 'rest',
				'identifier' => 'GET /wp/v2/posts/(?P<id>[\d]+)',
			),
			$entry_point->detect()
		);
	}

	/**
	 * A WP-CLI command is identified by its command.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_wp_cli_command_is_identified_by_its_command(): void {
		require dirname( __DIR__ ) . '/Fixtures/fake-wp-cli.php';

		$this->assertSame(
			array(
				'type'       => 'cli',
				'identifier' => 'wp plugin list',
			),
			( new EntryPoint() )->detect()
		);
	}

	/**
	 * Files of plugins, themes and must-use plugins are application frames; core,
	 * vendor folders and NoPanic itself are not.
	 */
	public function test_application_frames(): void {
		$this->assertTrue( Plugin::is_application_frame( WP_CONTENT_DIR . '/plugins/foo/foo.php' ) );
		$this->assertTrue( Plugin::is_application_frame( WP_CONTENT_DIR . '/themes/bar/functions.php' ) );
		$this->assertTrue( Plugin::is_application_frame( WP_CONTENT_DIR . '/mu-plugins/baz.php' ) );
		$this->assertFalse( Plugin::is_application_frame( ABSPATH . 'wp-includes/plugin.php' ) );
		$this->assertFalse( Plugin::is_application_frame( ABSPATH . 'wp-admin/admin.php' ) );
		$this->assertFalse( Plugin::is_application_frame( WP_CONTENT_DIR . '/plugins/foo/vendor/acme/lib.php' ) );
		$this->assertFalse( Plugin::is_application_frame( dirname( NOPANIC_PLUGIN_FILE ) . '/src/Plugin.php' ) );
		$this->assertFalse( Plugin::is_application_frame( WP_CONTENT_DIR . '/plugins/nopanic/src/Plugin.php' ) );
		$this->assertTrue( Plugin::is_application_frame( WP_CONTENT_DIR . '/plugins/nopanic-extra/extra.php' ) );
	}

	/**
	 * A site that lives in a folder named vendor still has application frames.
	 */
	public function test_a_site_inside_a_vendor_folder_has_application_frames(): void {
		$content_dir = '/srv/vendor/site/wp-content';

		$this->assertTrue( Plugin::is_application_frame( $content_dir . '/plugins/foo/foo.php', $content_dir ) );
		$this->assertFalse( Plugin::is_application_frame( $content_dir . '/plugins/foo/vendor/acme/lib.php', $content_dir ) );
		$this->assertFalse( Plugin::is_application_frame( '/srv/vendor/site/wp-includes/plugin.php', $content_dir ) );
	}
}
