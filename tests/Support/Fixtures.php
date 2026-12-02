<?php
/**
 * Runs the scripts in tests/Fixtures in their own PHP process.
 *
 * @package NoPanic
 */

namespace NoPanic\WordPress\Tests\Support;

use RuntimeException;

/**
 * Fixture scripts load WordPress from the test install with the built plugin active.
 */
final class Fixtures {

	/**
	 * Runs a fixture script with the CLI and returns its standard output.
	 *
	 * @param string                $fixture File in tests/Fixtures.
	 * @param array<string, string> $env     Extra environment variables.
	 * @return string
	 * @throws RuntimeException When the process cannot start.
	 */
	public static function run( string $fixture, array $env ): string {
		$temp_dir = self::temp_dir();
		$process  = proc_open(
			array( PHP_BINARY, '-d', 'display_errors=stderr', self::path( $fixture ) ),
			array(
				0 => array( 'file', '/dev/null', 'r' ),
				1 => array( 'pipe', 'w' ),
				2 => array( 'file', '/dev/null', 'w' ),
			),
			$pipes,
			null,
			self::env( $env, $temp_dir )
		);

		try {
			if ( ! is_resource( $process ) ) {
				throw new RuntimeException( 'Could not run ' . esc_html( $fixture ) );
			}

			$output = (string) stream_get_contents( $pipes[1] );
			fclose( $pipes[1] );
			proc_close( $process );
		} finally {
			self::remove( $temp_dir );
		}

		return $output;
	}

	/**
	 * Serves one request with a fixture script as router of the built-in PHP server.
	 *
	 * @param string                $fixture File in tests/Fixtures.
	 * @param array<string, string> $env     Extra environment variables.
	 * @return array{status: int, body: string}
	 * @throws RuntimeException When the server does not start.
	 */
	public static function serve( string $fixture, array $env ): array {
		$temp_dir = self::temp_dir();
		$port     = IngestServer::free_port();
		$process  = proc_open(
			array( PHP_BINARY, '-d', 'display_errors=0', '-S', '127.0.0.1:' . $port, self::path( $fixture ) ),
			array(
				0 => array( 'file', '/dev/null', 'r' ),
				1 => array( 'file', '/dev/null', 'w' ),
				2 => array( 'file', '/dev/null', 'w' ),
			),
			$pipes,
			null,
			self::env( $env, $temp_dir )
		);

		if ( ! is_resource( $process ) ) {
			self::remove( $temp_dir );

			throw new RuntimeException( 'Could not serve ' . esc_html( $fixture ) );
		}

		try {
			if ( ! IngestServer::wait_until_listening( $port ) ) {
				throw new RuntimeException( 'The site did not start.' );
			}

			$context = stream_context_create(
				array(
					'http' => array(
						'ignore_errors' => true,
						'timeout'       => 30,
					),
				)
			);
			$body    = (string) file_get_contents( 'http://127.0.0.1:' . $port . '/', false, $context );
			$status  = isset( $http_response_header[0] ) && preg_match( '#^HTTP/\S+\s+(\d{3})#', $http_response_header[0], $matches ) ? (int) $matches[1] : 0;
		} finally {
			proc_terminate( $process );
			proc_close( $process );
			self::remove( $temp_dir );
		}

		return array(
			'status' => $status,
			'body'   => $body,
		);
	}

	/**
	 * The environment of a fixture: where it finds WordPress and the built plugin, its own temp
	 * folder (so the throttle of the client starts empty and leaves nothing behind), plus extras.
	 *
	 * @param array<string, string> $env      Extra environment variables.
	 * @param string                $temp_dir Temp folder of the process.
	 * @return array<string, string>
	 */
	private static function env( array $env, string $temp_dir ): array {
		$tests_dir = getenv( 'WP_TESTS_DIR' );

		return array_merge(
			getenv(),
			array(
				'WP_TESTS_DIR'            => $tests_dir ? $tests_dir : rtrim( sys_get_temp_dir(), '/\\' ) . '/wordpress-tests-lib',
				'NOPANIC_TEST_PLUGIN_DIR' => dirname( __DIR__, 2 ) . '/build',
				'TMPDIR'                  => $temp_dir,
			),
			$env
		);
	}

	/**
	 * Creates an empty temp folder.
	 *
	 * @return string
	 * @throws RuntimeException When it cannot be created.
	 */
	private static function temp_dir(): string {
		$dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/nopanic-fixture-' . uniqid( '', true );

		if ( ! mkdir( $dir, 0700 ) ) {
			throw new RuntimeException( 'No temp folder.' );
		}

		return $dir;
	}

	/**
	 * Removes a folder tree.
	 *
	 * @param string $path Folder or file.
	 */
	private static function remove( string $path ): void {
		if ( is_dir( $path ) && ! is_link( $path ) ) {
			foreach ( (array) scandir( $path ) as $entry ) {
				if ( '.' !== $entry && '..' !== $entry ) {
					self::remove( $path . '/' . $entry );
				}
			}

			rmdir( $path );
		} elseif ( file_exists( $path ) || is_link( $path ) ) {
			unlink( $path );
		}
	}

	/**
	 * Absolute path of a fixture script.
	 *
	 * @param string $fixture File in tests/Fixtures.
	 * @return string
	 */
	private static function path( string $fixture ): string {
		return dirname( __DIR__ ) . '/Fixtures/' . $fixture;
	}
}
