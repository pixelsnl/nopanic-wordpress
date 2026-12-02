<?php
/**
 * Plugin entry point.
 *
 * @package NoPanic
 */

namespace NoPanic\WordPress;

use Pixels\NoPanic\Client\Client;
use Pixels\NoPanic\Client\Config;
use Pixels\NoPanic\Client\Handlers\ErrorHandlers;
use Pixels\NoPanic\Client\Store\StoreFactory;
use Throwable;
use WP_User;

/**
 * Boots the plugin: without a key only the admin parts, with one the client and its handlers.
 */
final class Plugin {

	/**
	 * Whether boot() ran in this request.
	 *
	 * @var bool
	 */
	private static $booted = false;

	/**
	 * The client, when errors are reported.
	 *
	 * @var Client|null
	 */
	private static $client = null;

	/**
	 * The settings the client was made with.
	 *
	 * @var Settings|null
	 */
	private static $settings = null;

	/**
	 * Directory variants per directory, so realpath() runs once per directory.
	 *
	 * @var array<string, list<string>>
	 */
	private static $directories = array();

	/**
	 * Starts the plugin. Runs once per request, however often nopanic.php is loaded.
	 *
	 * @return void
	 */
	public static function boot(): void {
		if ( self::$booted || ! function_exists( 'add_action' ) ) {
			return;
		}

		self::$booted = true;

		try {
			add_action( 'admin_init', array( self::class, 'register_settings' ) );
			add_action( 'rest_api_init', array( self::class, 'register_settings' ) );

			if ( is_admin() ) {
				Admin\SettingsPage::register();
				Admin\Notices::register();
				Admin\Loader::register();
			}

			if ( defined( 'WP_CLI' ) && WP_CLI ) {
				\WP_CLI::add_command( 'nopanic', Cli\Command::class );
			}

			$settings = Settings::current();

			if ( $settings->isActive() ) {
				self::start( $settings );
			}
		} catch ( Throwable $e ) {
			// Never break the site.
		}
	}

	/**
	 * The client, or null when errors are not reported.
	 *
	 * @return Client|null
	 */
	public static function client(): ?Client {
		return self::$client;
	}

	/**
	 * Action admin_init and rest_api_init: registers the option.
	 *
	 * @return void
	 */
	public static function register_settings(): void {
		try {
			Settings::register();
		} catch ( Throwable $e ) {
			// Never break the site.
		}
	}

	/**
	 * Action init: tells the client who is logged in.
	 *
	 * @return void
	 */
	public static function identify_user(): void {
		try {
			$user = self::current_user();

			if ( null !== self::$client && null !== $user ) {
				self::$client->user( $user );
			}
		} catch ( Throwable $e ) {
			// Never break the site.
		}
	}

	/**
	 * Filter wp_should_handle_php_error: WordPress' fatal error handler asks this before it acts
	 * on an error type that it does not handle itself.
	 *
	 * @param mixed $should_handle Whether WordPress handles the error; returned unchanged.
	 * @param mixed $error         The error from error_get_last().
	 * @return mixed
	 */
	public static function handle_fatal( $should_handle, $error = null ) {
		self::report_fatal( $error );

		return $should_handle;
	}

	/**
	 * Filter wp_php_error_message: WordPress' fatal error handler calls this for every error it
	 * handles, right before it shows the critical error page.
	 *
	 * @param mixed $message HTML message of the error page; returned unchanged.
	 * @param mixed $error   The error from error_get_last().
	 * @return mixed
	 */
	public static function report_fatal_before_error_page( $message, $error = null ) {
		self::report_fatal( $error );

		return $message;
	}

	/**
	 * Runs before a report is sent: adds the user when the report was made before init, then
	 * applies the filter nopanic_before_send.
	 *
	 * @param array<string, mixed> $payload The report.
	 * @return array<string, mixed>|null Null drops the report.
	 */
	public static function before_send( array $payload ): ?array {
		try {
			if ( empty( $payload['user'] ) && did_action( 'init' ) && null !== self::$client && self::$client->config()->sendUser ) {
				$user = self::current_user();

				if ( null !== $user ) {
					$payload['user'] = $user;
				}
			}
		} catch ( Throwable $e ) {
			// Send the report without the user.
		}

		try {
			/**
			 * Filters a report right before it is sent. Return null to drop it.
			 *
			 * @param array<string, mixed> $payload The report.
			 */
			$filtered = apply_filters( 'nopanic_before_send', $payload );
		} catch ( Throwable $e ) {
			return null;
		}

		return is_array( $filtered ) ? $filtered : null;
	}

	/**
	 * Whether a stack frame belongs to the site: plugins, themes and must-use plugins under
	 * WP_CONTENT_DIR, except NoPanic itself and vendor folders inside the content directory.
	 *
	 * @param string      $path        Absolute path of the file of the frame.
	 * @param string|null $content_dir The content directory; WP_CONTENT_DIR when null.
	 * @return bool
	 */
	public static function is_application_frame( string $path, ?string $content_dir = null ): bool {
		$path          = wp_normalize_path( $path );
		$own_directory = defined( 'NOPANIC_PLUGIN_FILE' ) ? dirname( NOPANIC_PLUGIN_FILE ) : null;

		foreach ( array_merge( self::directory_variants( $own_directory ), self::directory_variants( WP_PLUGIN_DIR . '/nopanic' ) ) as $directory ) {
			if ( 0 === strpos( $path, $directory ) ) {
				return false;
			}
		}

		foreach ( self::directory_variants( null === $content_dir ? WP_CONTENT_DIR : $content_dir ) as $directory ) {
			if ( 0 === strpos( $path, $directory ) ) {
				// A site can itself live in a folder named vendor; only vendor folders inside the content directory count.
				return false === strpos( '/' . substr( $path, strlen( $directory ) ), '/vendor/' );
			}
		}

		return false;
	}

	/**
	 * Makes the client and registers its handlers and hooks.
	 *
	 * @param Settings $settings Active settings.
	 * @return void
	 */
	private static function start( Settings $settings ): void {
		$config      = Config::fromArray( $settings->clientOptions() );
		$client      = new Client( $config, new WordPressSender(), StoreFactory::make( $config, self::store_directory( $config ) ) );
		$entry_point = new EntryPoint();

		self::$client   = $client;
		self::$settings = $settings;

		$client->addContextProvider( new WordPressContext() );
		$client->addContextProvider( $entry_point );
		$client->applicationFrames( array( self::class, 'is_application_frame' ) );
		$client->beforeSend( array( self::class, 'before_send' ) );

		ErrorHandlers::register( $client );

		$entry_point->register();
		add_action( 'init', array( self::class, 'identify_user' ) );
		add_filter( 'wp_should_handle_php_error', array( self::class, 'handle_fatal' ), 10, 2 );
		add_filter( 'wp_php_error_message', array( self::class, 'report_fatal_before_error_page' ), 10, 2 );
	}

	/**
	 * Where the throttle keeps its counters when APCu is not available: a folder per project in
	 * the temp folder of WordPress, which follows WP_TEMP_DIR.
	 *
	 * @param Config $config The configuration of the client.
	 * @return string|null Null leaves the choice to the client.
	 */
	private static function store_directory( Config $config ): ?string {
		if ( ! function_exists( 'get_temp_dir' ) ) {
			return null;
		}

		return trailingslashit( get_temp_dir() ) . 'nopanic-' . substr( sha1( (string) $config->key ), 0, 12 );
	}

	/**
	 * Reports a fatal error and sends the reports that were deferred, before WordPress can end
	 * the process. The shutdown function of the client does not report it again.
	 *
	 * @param mixed $error The error from error_get_last().
	 * @return void
	 */
	private static function report_fatal( $error ): void {
		try {
			ErrorHandlers::handleFatal( is_array( $error ) ? $error : null );
		} catch ( Throwable $e ) {
			// Never break the error page.
		}
	}

	/**
	 * The logged in user: id and roles, and the e-mail address when that setting is on.
	 *
	 * @return array{id: string, roles: list<string>, email?: string}|null
	 */
	private static function current_user(): ?array {
		if ( ! function_exists( 'wp_get_current_user' ) ) {
			return null;
		}

		$user = wp_get_current_user();

		if ( ! $user instanceof WP_User || ! $user->exists() ) {
			return null;
		}

		$data = array(
			'id'    => (string) $user->ID,
			'roles' => array_values( array_filter( (array) $user->roles, 'is_string' ) ),
		);

		if ( null !== self::$settings && self::$settings->sendUserEmail() && '' !== (string) $user->user_email ) {
			$data['email'] = (string) $user->user_email;
		}

		return $data;
	}

	/**
	 * A directory as given and as resolved by realpath(), each with a trailing slash.
	 *
	 * @param string|null $directory Directory.
	 * @return list<string>
	 */
	private static function directory_variants( ?string $directory ): array {
		if ( null === $directory || '' === $directory ) {
			return array();
		}

		if ( isset( self::$directories[ $directory ] ) ) {
			return self::$directories[ $directory ];
		}

		$variants = array( trailingslashit( wp_normalize_path( $directory ) ) );
		$real     = realpath( $directory );

		if ( false !== $real ) {
			$variants[] = trailingslashit( wp_normalize_path( $real ) );
		}

		self::$directories[ $directory ] = array_values( array_unique( $variants ) );

		return self::$directories[ $directory ];
	}
}
