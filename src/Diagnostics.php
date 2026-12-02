<?php
/**
 * Test report and deploy notification, shared by the settings screen and WP-CLI.
 *
 * @package NoPanic
 */

namespace NoPanic\WordPress;

use Pixels\NoPanic\Client\Config;
use Pixels\NoPanic\Client\Exceptions\TestException;
use Pixels\NoPanic\Client\Report\ExceptionSerializer;
use Pixels\NoPanic\Client\Report\FrameCollector;
use Pixels\NoPanic\Client\Report\ReportFactory;
use Pixels\NoPanic\Client\Store\MemoryStore;
use Pixels\NoPanic\Client\Transport\Transport;
use Throwable;

/**
 * Sends a test report or a deploy to NoPanic and says in words what came back.
 */
final class Diagnostics {

	public const CONTEXT_ADMIN = 'admin';

	public const CONTEXT_CLI = 'cli';

	/**
	 * Sends a test exception, also when the stage is not enabled, like `vendor/bin/nopanic test`.
	 *
	 * @param Settings $settings The settings.
	 * @param string   $context  Where the result is shown: 'admin' (the settings screen) or 'cli'.
	 * @return array{ok: bool, status: int|null, message: string}
	 */
	public static function sendTestReport( Settings $settings, string $context = self::CONTEXT_ADMIN ): array { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		if ( null === $settings->key() ) {
			return self::no_key( $context );
		}

		try {
			$config  = Config::fromArray( $settings->clientOptions() );
			$factory = new ReportFactory( $config, new ExceptionSerializer( new FrameCollector( $config ) ) );
			$payload = $factory->make( new TestException( 'This is a test exception from the NoPanic WordPress plugin.' ) );
			// A fresh store, so a pause after a 429 in the store of the site cannot swallow the diagnostic.
			$transport = new Transport( $config, new WordPressSender(), new MemoryStore() );
			$status    = $transport->sendReport( $payload );
		} catch ( Throwable $e ) {
			$status = null;
		}

		if ( 202 === $status ) {
			return self::result( true, $status, __( 'Test report sent. Check your project on nopanic.app.', 'nopanic' ) );
		}

		return self::failure( $status );
	}

	/**
	 * Tells NoPanic that a version was deployed, like `vendor/bin/nopanic deploy`.
	 *
	 * @param Settings    $settings The settings.
	 * @param string      $version  The version that was deployed.
	 * @param string|null $commit   The commit hash, if known.
	 * @param string      $context  Where the result is shown: 'admin' (the settings screen) or 'cli'.
	 * @return array{ok: bool, status: int|null, message: string}
	 */
	public static function sendDeploy( Settings $settings, string $version, ?string $commit, string $context = self::CONTEXT_ADMIN ): array { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		if ( null === $settings->key() ) {
			return self::no_key( $context );
		}

		try {
			$config = Config::fromArray( $settings->clientOptions() );

			if ( ! $config->isActive() ) {
				return self::result(
					true,
					null,
					sprintf(
						/* translators: %s: the stage, such as production. */
						__( 'NoPanic is not active for stage "%s". No deploy recorded.', 'nopanic' ),
						$config->stage
					)
				);
			}

			$transport = new Transport( $config, new WordPressSender(), new MemoryStore() );
			$response  = $transport->post(
				'deploys',
				array(
					'version' => $version,
					'commit'  => $commit,
					'stage'   => $config->stage,
				),
				10
			);
			$status    = null === $response ? null : $response->status;
		} catch ( Throwable $e ) {
			$status = null;
		}

		if ( 202 === $status ) {
			return self::result(
				true,
				$status,
				sprintf(
					/* translators: %s: the version that was deployed. */
					__( 'Deploy %s recorded.', 'nopanic' ),
					$version
				)
			);
		}

		return self::failure( $status );
	}

	/**
	 * The result when there is no key, in the words of the screen or of WP-CLI.
	 *
	 * @param string $context 'admin' or 'cli'.
	 * @return array{ok: bool, status: int|null, message: string}
	 */
	private static function no_key( string $context ): array {
		if ( self::CONTEXT_CLI === $context ) {
			return self::result( false, null, __( 'No NoPanic key. Define NOPANIC_KEY or set it under Settings → NoPanic.', 'nopanic' ) );
		}

		return self::result( false, null, __( 'No NoPanic key. Add it below or define NOPANIC_KEY.', 'nopanic' ) );
	}

	/**
	 * The result for a status that is not 202.
	 *
	 * @param int|null $status HTTP status, or null when there was no answer.
	 * @return array{ok: bool, status: int|null, message: string}
	 */
	private static function failure( ?int $status ): array {
		if ( null === $status ) {
			return self::result( false, null, __( 'Could not reach NoPanic.', 'nopanic' ) );
		}

		if ( 401 === $status ) {
			return self::result( false, $status, __( 'NoPanic rejected the key.', 'nopanic' ) );
		}

		return self::result(
			false,
			$status,
			sprintf(
				/* translators: %d: HTTP status code. */
				__( 'NoPanic responded with HTTP status %d.', 'nopanic' ),
				$status
			)
		);
	}

	/**
	 * Builds a result.
	 *
	 * @param bool     $ok      Whether it worked.
	 * @param int|null $status  HTTP status.
	 * @param string   $message Text for the user.
	 * @return array{ok: bool, status: int|null, message: string}
	 */
	private static function result( bool $ok, ?int $status, string $message ): array {
		return array(
			'ok'      => $ok,
			'status'  => $status,
			'message' => $message,
		);
	}
}
