<?php
/**
 * Smoke test of the built zip: installs it in a fresh WordPress and breaks a request.
 *
 * @package NoPanic
 */

namespace NoPanic\WordPress\Tests\Smoke;

use mysqli;
use NoPanic\WordPress\Tests\Support\IngestServer;
use PHPUnit\Framework\TestCase;

/**
 * Downloads WordPress with WP-CLI, installs build/nopanic-{version}.zip the way a site owner does,
 * serves the site with the built-in PHP server and checks that a request that throws is reported
 * exactly once. Skipped when WP-CLI, MySQL or the network is not available.
 *
 * Settings through the environment: NOPANIC_SMOKE_DB_HOST, NOPANIC_SMOKE_DB_USER, NOPANIC_SMOKE_DB_PASSWORD.
 */
final class ZipTest extends TestCase {

	/**
	 * Directory of the WordPress install.
	 *
	 * @var string
	 */
	private static $directory = '';

	/**
	 * Name of the database.
	 *
	 * @var string
	 */
	private static $database = '';

	/**
	 * Database connection settings: host, user and password.
	 *
	 * @var array<int, string>
	 */
	private static $db = array();

	/**
	 * The local ingest endpoint.
	 *
	 * @var IngestServer|null
	 */
	private static $ingest = null;

	/**
	 * The PHP server of the site.
	 *
	 * @var resource|null
	 */
	private static $server = null;

	/**
	 * Version of the plugin, from its header.
	 *
	 * @var string
	 */
	private static $version = '';

	/**
	 * Port of the site.
	 *
	 * @var int
	 */
	private static $port = 0;

	/**
	 * Installs WordPress and the zip, or skips the class.
	 */
	public static function setUpBeforeClass(): void {
		$root    = dirname( __DIR__, 2 );
		$version = preg_match( '/^\s*\*\s*Version:\s*(\S+)/m', (string) file_get_contents( $root . '/nopanic.php' ), $found ) ? $found[1] : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$zip     = $root . '/build/nopanic-' . $version . '.zip';

		self::$version = $version;

		if ( '' === $version || ! is_file( $zip ) ) {
			self::markTestSkipped( "The zip is not built yet. Run 'composer build' first." );
		}

		if ( '' === trim( (string) shell_exec( 'command -v wp' ) ) ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec
			self::markTestSkipped( 'WP-CLI is not installed.' );
		}

		self::$db = array(
			(string) ( getenv( 'NOPANIC_SMOKE_DB_HOST' ) ? getenv( 'NOPANIC_SMOKE_DB_HOST' ) : '127.0.0.1' ),
			(string) ( getenv( 'NOPANIC_SMOKE_DB_USER' ) ? getenv( 'NOPANIC_SMOKE_DB_USER' ) : 'root' ),
			(string) getenv( 'NOPANIC_SMOKE_DB_PASSWORD' ),
		);

		self::$database = 'nopanic_smoke_' . substr( md5( uniqid( '', true ) ), 0, 8 );
		$connection     = self::connect();

		if ( null === $connection || ! $connection->query( 'CREATE DATABASE `' . self::$database . '`' ) ) {
			self::markTestSkipped( 'No MySQL server is available for the smoke test.' );
		}

		$connection->close();

		self::$directory = sys_get_temp_dir() . '/nopanic-smoke-' . uniqid( '', true );
		self::$port      = IngestServer::free_port();
		self::$ingest    = new IngestServer();
		$url             = 'http://127.0.0.1:' . self::$port;

		$steps = array(
			array( 'core', 'download', '--force' ),
			array( 'config', 'create', '--dbname=' . self::$database, '--dbuser=' . self::$db[1], '--dbpass=' . self::$db[2], '--dbhost=' . self::$db[0], '--skip-check' ),
			array( 'core', 'install', '--url=' . $url, '--title=Smoke', '--admin_user=admin', '--admin_password=' . bin2hex( random_bytes( 8 ) ), '--admin_email=admin@example.org', '--skip-email' ),
			array( 'plugin', 'install', $zip, '--activate' ),
		);

		mkdir( self::$directory, 0777, true );

		foreach ( $steps as $step ) {
			$result = self::wp( $step );

			if ( 0 !== $result['status'] ) {
				if ( 'download' === $step[1] ) {
					self::tearDownAfterClass();
					self::markTestSkipped( 'WordPress could not be downloaded: ' . $result['output'] );
				}

				self::tearDownAfterClass();
				self::fail( 'wp ' . implode( ' ', $step ) . ' failed: ' . $result['output'] );
			}
		}

		// A site owner's setup: the key and the stage in wp-config.php. The endpoint is an environment variable.
		foreach ( array(
			'NOPANIC_KEY'   => 'np_smoke_key',
			'NOPANIC_STAGE' => 'production',
		) as $name => $value ) {
			self::wp( array( 'config', 'set', $name, $value ) );
		}

		self::wp( array( 'config', 'set', 'DISABLE_WP_CRON', 'true', '--raw' ) );

		$mu_plugins = self::$directory . '/wp-content/mu-plugins';
		mkdir( $mu_plugins, 0777, true );
		file_put_contents(
			$mu_plugins . '/nopanic-smoke-throw.php',
			"<?php\nadd_action( 'init', function () {\n\tif ( isset( \$_GET['nopanic_smoke'] ) ) {\n\t\tthrow new RuntimeException( 'Smoke test exception' );\n\t}\n} );\n"
		);

		self::$server = proc_open(
			array( PHP_BINARY, '-S', '127.0.0.1:' . self::$port, '-t', self::$directory ),
			array(
				0 => array( 'file', '/dev/null', 'r' ),
				1 => array( 'file', '/dev/null', 'w' ),
				2 => array( 'file', '/dev/null', 'w' ),
			),
			$pipes,
			self::$directory,
			array_merge( getenv(), array( 'NOPANIC_ENDPOINT' => self::$ingest->url() ) )
		);

		if ( ! is_resource( self::$server ) || ! IngestServer::wait_until_listening( self::$port ) ) {
			self::tearDownAfterClass();
			self::fail( 'The site server did not start.' );
		}
	}

	/**
	 * Stops the servers and removes the install and the database.
	 */
	public static function tearDownAfterClass(): void {
		if ( is_resource( self::$server ) ) {
			proc_terminate( self::$server );
			proc_close( self::$server );
			self::$server = null;
		}

		self::$ingest = null;

		if ( '' !== self::$database ) {
			$connection = self::connect();

			if ( null !== $connection ) {
				$connection->query( 'DROP DATABASE IF EXISTS `' . self::$database . '`' );
				$connection->close();
			}

			self::$database = '';
		}

		if ( '' !== self::$directory && is_dir( self::$directory ) ) {
			exec( 'rm -rf ' . escapeshellarg( self::$directory ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec
			self::$directory = '';
		}
	}

	/**
	 * The installed zip reports a request that throws exactly once, and the site shows its error page.
	 */
	public function test_a_request_that_throws_is_reported_exactly_once(): void {
		$before = count( self::$ingest->reports() );

		$context  = stream_context_create( array( 'http' => array( 'ignore_errors' => true ) ) );
		$body     = (string) file_get_contents( 'http://127.0.0.1:' . self::$port . '/?nopanic_smoke=1', false, $context ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$deadline = microtime( true ) + 5;

		do {
			usleep( 100000 );
			$received = count( self::$ingest->reports() );
		} while ( $received <= $before && microtime( true ) < $deadline );

		// Time for a second, unwanted report to show up.
		usleep( 500000 );

		$reports = array_slice( self::$ingest->reports(), $before );

		$this->assertStringContainsString( 'critical error', $body );
		$this->assertCount( 1, $reports, (string) wp_json_encode( $reports ) );
		$this->assertSame( 'wordpress', $reports[0]['framework'] ); // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText
		$this->assertSame( 'Smoke test exception', $reports[0]['exception']['message'] );
		$this->assertSame( 'production', $reports[0]['stage'] );
		$this->assertStringStartsWith( 'nopanic/wordpress ' . self::$version . ' (nopanic/php ', $reports[0]['notifier'] );
	}

	/**
	 * A page without an error sends nothing.
	 */
	public function test_a_request_without_an_error_sends_nothing(): void {
		$before = count( self::$ingest->requests() );

		$context = stream_context_create( array( 'http' => array( 'ignore_errors' => true ) ) );
		file_get_contents( 'http://127.0.0.1:' . self::$port . '/', false, $context ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		$this->assertCount( $before, self::$ingest->requests() );
	}

	/**
	 * The Plugin Check plugin finds no errors in the installed zip.
	 */
	public function test_plugin_check_finds_no_errors(): void {
		$install = self::wp( array( 'plugin', 'install', 'plugin-check', '--activate' ) );

		if ( 0 !== $install['status'] ) {
			$this->markTestSkipped( 'The Plugin Check plugin could not be installed: ' . $install['output'] );
		}

		$check = self::wp( array( 'plugin', 'check', 'nopanic', '--format=json' ) );

		$this->assertDoesNotMatchRegularExpression( '/"type":"ERROR"/', $check['output'], $check['output'] );
		$this->assertStringNotContainsString( 'Error:', $check['output'] );
	}

	/**
	 * Runs WP-CLI in the install, with the endpoint pointing at the local ingest server.
	 *
	 * @param string[] $arguments Arguments after `wp`.
	 * @return array{status: int, output: string}
	 */
	private static function wp( array $arguments ): array {
		$process = proc_open(
			array_merge( array( 'wp', '--path=' . self::$directory ), $arguments ),
			array(
				0 => array( 'file', '/dev/null', 'r' ),
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes,
			dirname( self::$directory ),
			array_merge( getenv(), array( 'NOPANIC_ENDPOINT' => null === self::$ingest ? '' : self::$ingest->url() ) )
		);

		if ( ! is_resource( $process ) ) {
			return array(
				'status' => 1,
				'output' => 'Could not start wp.',
			);
		}

		$output = (string) stream_get_contents( $pipes[1] ) . (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );

		return array(
			'status' => proc_close( $process ),
			'output' => $output,
		);
	}

	/**
	 * Connects to MySQL, or null when that is not possible.
	 *
	 * @return mysqli|null
	 */
	private static function connect(): ?mysqli {
		mysqli_report( MYSQLI_REPORT_OFF ); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_report

		$connection = @new mysqli( self::$db[0], self::$db[1], self::$db[2] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.DB.RestrictedClasses.mysql__mysqli

		return 0 === $connection->connect_errno ? $connection : null;
	}
}
