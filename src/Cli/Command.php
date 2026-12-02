<?php
/**
 * The WP-CLI commands `wp nopanic test` and `wp nopanic deploy`.
 *
 * @package NoPanic
 */

namespace NoPanic\WordPress\Cli;

use NoPanic\WordPress\Diagnostics;
use NoPanic\WordPress\Settings;
use Throwable;
use WP_CLI;

/**
 * Sends a test report or a deploy notification to NoPanic.
 */
final class Command {

	/**
	 * The directory where git runs.
	 *
	 * @var string
	 */
	private $working_directory;

	/**
	 * Makes the command.
	 *
	 * @param string|null $working_directory Where git runs; the directory of ABSPATH when null.
	 */
	public function __construct( ?string $working_directory = null ) {
		$this->working_directory = null === $working_directory ? ABSPATH : $working_directory;
	}

	/**
	 * Sends a test exception to NoPanic.
	 *
	 * ## EXAMPLES
	 *
	 *     wp nopanic test
	 *
	 * @return void
	 */
	public function test(): void {
		try {
			$result = Diagnostics::sendTestReport( Settings::current() );
		} catch ( Throwable $e ) {
			$result = array(
				'ok'      => false,
				'message' => __( 'Could not reach NoPanic.', 'nopanic' ),
			);
		}

		$this->finish( $result );
	}

	/**
	 * Tells NoPanic that a version was deployed.
	 *
	 * ## OPTIONS
	 *
	 * [--version=<version>]
	 * : The version that was deployed. Defaults to NOPANIC_APP_VERSION, then to the short git commit.
	 *
	 * [--commit=<commit>]
	 * : The commit hash. Defaults to the git commit of the site.
	 *
	 * ## EXAMPLES
	 *
	 *     wp nopanic deploy --version=2.4.0 --commit=abc123
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 * @return void
	 */
	public function deploy( $args = array(), $assoc_args = array() ): void {
		$result = null;

		try {
			$settings = Settings::current();

			if ( null === $settings->key() ) {
				$result = Diagnostics::sendDeploy( $settings, '', null );
			} elseif ( ! $settings->isActive() ) {
				WP_CLI::warning(
					sprintf(
						/* translators: %s: the stage, such as production. */
						__( 'NoPanic is not active for stage %s. Nothing was sent.', 'nopanic' ),
						$settings->stage()
					)
				);

				return;
			} else {
				$options = $settings->clientOptions();
				$version = $this->option( $assoc_args, 'version' );

				if ( null === $version ) {
					$version = is_string( $options['applicationVersion'] ) && '' !== $options['applicationVersion'] ? $options['applicationVersion'] : $this->git( array( 'rev-parse', '--short', 'HEAD' ) );
				}

				if ( null === $version ) {
					$result = array(
						'ok'      => false,
						'message' => __( 'Could not determine a version. Pass --version.', 'nopanic' ),
					);
				} else {
					$commit = $this->option( $assoc_args, 'commit' );
					$result = Diagnostics::sendDeploy( $settings, $version, null === $commit ? $this->git( array( 'rev-parse', 'HEAD' ) ) : $commit );
				}
			}
		} catch ( Throwable $e ) {
			$result = array(
				'ok'      => false,
				'message' => __( 'Could not reach NoPanic.', 'nopanic' ),
			);
		}

		$this->finish( $result );
	}

	/**
	 * Prints the result: a success line, or an error that ends the command.
	 *
	 * @param array{ok: bool, message: string} $result The result.
	 * @return void
	 */
	private function finish( array $result ): void {
		if ( $result['ok'] ) {
			WP_CLI::success( $result['message'] );

			return;
		}

		WP_CLI::error( $result['message'] );
	}

	/**
	 * A non-empty string option.
	 *
	 * @param array<string, mixed> $options Options of the command.
	 * @param string               $name    Option name.
	 * @return string|null
	 */
	private function option( array $options, string $name ): ?string {
		$value = isset( $options[ $name ] ) ? $options[ $name ] : null;

		return is_string( $value ) && '' !== $value ? $value : null;
	}

	/**
	 * Runs git in the working directory.
	 *
	 * @param string[] $arguments Arguments after `git`.
	 * @return string|null The output, or null when git failed or printed nothing.
	 */
	private function git( array $arguments ): ?string {
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
			static function (): bool {
				return true;
			}
		);

		try {
			$process = proc_open( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open
				array_merge( array( 'git' ), $arguments ),
				array(
					0 => array( 'file', '/dev/null', 'r' ),
					1 => array( 'pipe', 'w' ),
					2 => array( 'file', '/dev/null', 'w' ),
				),
				$pipes,
				$this->working_directory
			);

			if ( ! is_resource( $process ) ) {
				return null;
			}

			$output = trim( (string) stream_get_contents( $pipes[1] ) );
			fclose( $pipes[1] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

			return 0 === proc_close( $process ) && '' !== $output ? $output : null;
		} catch ( Throwable $e ) {
			return null;
		} finally {
			restore_error_handler();
		}
	}
}
