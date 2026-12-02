<?php
/**
 * A local ingest endpoint for the tests, ported from the tests of nopanic/php.
 *
 * @package NoPanic
 */

namespace NoPanic\WordPress\Tests\Support;

use RuntimeException;

/**
 * Runs ingest-server.php with the built-in PHP server and records every request it receives.
 */
final class IngestServer {

	/**
	 * The server process.
	 *
	 * @var resource|null
	 */
	private $process = null;

	/**
	 * Port the server listens on.
	 *
	 * @var int
	 */
	private $port;

	/**
	 * File the server appends each request to, as a line of JSON.
	 *
	 * @var string
	 */
	private $log_file;

	/**
	 * File that tells the server how to respond.
	 *
	 * @var string
	 */
	private $status_file;

	/**
	 * Starts the server and waits until it listens.
	 *
	 * @throws RuntimeException When the server does not start.
	 */
	public function __construct() {
		$this->log_file    = self::temp_file( 'nopanic-log-' );
		$this->status_file = self::temp_file( 'nopanic-status-' );
		unlink( $this->status_file );
		file_put_contents( $this->log_file, '' );
		$this->port = self::free_port();

		$process = proc_open(
			array( PHP_BINARY, '-S', '127.0.0.1:' . $this->port, __DIR__ . '/ingest-server.php' ),
			array(
				0 => array( 'file', '/dev/null', 'r' ),
				1 => array( 'file', '/dev/null', 'w' ),
				2 => array( 'file', '/dev/null', 'w' ),
			),
			$pipes,
			null,
			array_merge(
				getenv(),
				array(
					'NOPANIC_TEST_LOG'    => $this->log_file,
					'NOPANIC_TEST_STATUS' => $this->status_file,
				)
			)
		);

		if ( ! is_resource( $process ) ) {
			throw new RuntimeException( 'Could not start the test server.' );
		}

		$this->process = $process;

		if ( ! self::wait_until_listening( $this->port ) ) {
			$this->stop();

			throw new RuntimeException( 'The test server did not start.' );
		}
	}

	/**
	 * Stops the server.
	 */
	public function __destruct() {
		$this->stop();
	}

	/**
	 * URL of the server.
	 *
	 * @param string $path Path on the server.
	 * @return string
	 */
	public function url( string $path = '/api/v1/reports' ): string {
		return 'http://127.0.0.1:' . $this->port . $path;
	}

	/**
	 * The requests the server received so far.
	 *
	 * @return list<array{method: string, uri: string, headers: array<string, string>, body: string}>
	 */
	public function requests(): array {
		$requests = array();
		$lines    = file( $this->log_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );

		foreach ( false === $lines ? array() : $lines as $line ) {
			$decoded = json_decode( $line, true );

			if ( is_array( $decoded ) ) {
				$requests[] = $decoded;
			}
		}

		return $requests;
	}

	/**
	 * The decoded report bodies the server received so far.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function reports(): array {
		$reports = array();

		foreach ( $this->requests() as $request ) {
			$report = json_decode( $request['body'], true );

			if ( is_array( $report ) ) {
				$reports[] = $report;
			}
		}

		return $reports;
	}

	/**
	 * Makes the server answer with this status, headers and delay.
	 *
	 * @param int                   $status        HTTP status.
	 * @param array<string, string> $headers       Extra response headers.
	 * @param int                   $sleep_seconds Delay before answering.
	 */
	public function respond_with( int $status, array $headers = array(), int $sleep_seconds = 0 ): void {
		file_put_contents(
			$this->status_file,
			(string) json_encode(
				array(
					'status'  => $status,
					'headers' => $headers,
					'sleep'   => $sleep_seconds,
				)
			)
		);
	}

	/**
	 * Stops the server and removes its files.
	 */
	public function stop(): void {
		if ( null !== $this->process ) {
			proc_terminate( $this->process );
			proc_close( $this->process );
			$this->process = null;
		}

		foreach ( array( $this->log_file, $this->status_file ) as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file );
			}
		}
	}

	/**
	 * A port on which nothing listens.
	 *
	 * @return int
	 * @throws RuntimeException When no port is free.
	 */
	public static function free_port(): int {
		$socket = stream_socket_server( 'tcp://127.0.0.1:0', $error_code, $error_message );

		if ( false === $socket ) {
			throw new RuntimeException( 'No free port: ' . esc_html( $error_message ) );
		}

		$name = (string) stream_socket_get_name( $socket, false );
		fclose( $socket );

		return (int) substr( $name, (int) strrpos( $name, ':' ) + 1 );
	}

	/**
	 * Waits up to five seconds until something listens on the port.
	 *
	 * @param int $port Port to check.
	 * @return bool Whether something listens.
	 */
	public static function wait_until_listening( int $port ): bool {
		$deadline = microtime( true ) + 5;

		while ( microtime( true ) < $deadline ) {
			$connection = self::connect( $port );

			if ( false !== $connection ) {
				fclose( $connection );

				return true;
			}

			usleep( 50000 );
		}

		return false;
	}

	/**
	 * Opens a connection to the port without a warning when nothing listens.
	 *
	 * @param int $port Port to connect to.
	 * @return resource|false
	 */
	private static function connect( int $port ) {
		set_error_handler(
			static function (): bool {
				return true;
			}
		);

		try {
			return fsockopen( '127.0.0.1', $port, $error_code, $error_message, 0.2 );
		} finally {
			restore_error_handler();
		}
	}

	/**
	 * Creates an empty temporary file.
	 *
	 * @param string $prefix File name prefix.
	 * @return string
	 * @throws RuntimeException When no file can be created.
	 */
	private static function temp_file( string $prefix ): string {
		$file = tempnam( sys_get_temp_dir(), $prefix );

		if ( false === $file ) {
			throw new RuntimeException( 'No temp file.' );
		}

		return $file;
	}
}
