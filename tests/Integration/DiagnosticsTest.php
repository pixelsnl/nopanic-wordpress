<?php
/**
 * The test report and the deploy notification.
 *
 * @package NoPanic
 */

namespace NoPanic\WordPress\Tests\Integration;

use NoPanic\WordPress\Diagnostics;
use NoPanic\WordPress\Settings;
use NoPanic\WordPress\Tests\Support\IngestServer;
use WP_UnitTestCase;

/**
 * Diagnostics against a local ingest server.
 */
final class DiagnosticsTest extends WP_UnitTestCase {

	/**
	 * The local ingest server.
	 *
	 * @var IngestServer
	 */
	private $ingest;

	/**
	 * Starts the server and points the client at it.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->ingest = new IngestServer();
		putenv( 'NOPANIC_ENDPOINT=' . $this->ingest->url() );
	}

	/**
	 * Removes the variables a test sets.
	 */
	public function tear_down(): void {
		putenv( 'NOPANIC_ENDPOINT' );
		putenv( 'NOPANIC_STAGE' );

		parent::tear_down();
	}

	/**
	 * A 202 is a success, with exactly one request that carries the key.
	 */
	public function test_a_test_report_is_sent_with_the_key(): void {
		update_option( Settings::OPTION, array( 'key' => 'np_diag' ) );

		$result = Diagnostics::sendTestReport( Settings::current() );

		$this->assertSame(
			array(
				'ok'      => true,
				'status'  => 202,
				'message' => 'Test report sent. Check your project on nopanic.app.',
			),
			$result
		);

		$requests = $this->ingest->requests();

		$this->assertCount( 1, $requests );
		$this->assertSame( 'np_diag', $requests[0]['headers']['x-nopanic-key'] );
		$this->assertSame( 'wordpress', $this->ingest->reports()[0]['framework'] ); // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText
	}

	/**
	 * The test report is sent although the stage is not enabled.
	 */
	public function test_a_test_report_is_sent_when_the_stage_is_not_enabled(): void {
		update_option(
			Settings::OPTION,
			array(
				'key'   => 'np_diag',
				'stage' => 'local',
			)
		);

		$this->assertTrue( Diagnostics::sendTestReport( Settings::current() )['ok'] );
		$this->assertCount( 1, $this->ingest->requests() );
	}

	/**
	 * A 401 says that the key was rejected.
	 */
	public function test_a_rejected_key_is_reported(): void {
		update_option( Settings::OPTION, array( 'key' => 'np_wrong' ) );
		$this->ingest->respond_with( 401 );

		$this->assertSame(
			array(
				'ok'      => false,
				'status'  => 401,
				'message' => 'NoPanic rejected the key.',
			),
			Diagnostics::sendTestReport( Settings::current() )
		);
	}

	/**
	 * Any other status is named.
	 */
	public function test_another_status_is_named(): void {
		update_option( Settings::OPTION, array( 'key' => 'np_diag' ) );
		$this->ingest->respond_with( 500 );

		$result = Diagnostics::sendTestReport( Settings::current() );

		$this->assertFalse( $result['ok'] );
		$this->assertSame( 500, $result['status'] );
		$this->assertSame( 'NoPanic responded with HTTP status 500.', $result['message'] );
	}

	/**
	 * Without a key nothing is sent.
	 */
	public function test_without_a_key_nothing_is_sent(): void {
		$this->assertSame(
			array(
				'ok'      => false,
				'status'  => null,
				'message' => 'No NoPanic key. Add it below or define NOPANIC_KEY.',
			),
			Diagnostics::sendTestReport( Settings::current() )
		);
		$this->assertSame( array(), $this->ingest->requests() );
	}

	/**
	 * An endpoint that does not answer is reported.
	 */
	public function test_an_unreachable_endpoint_is_reported(): void {
		update_option( Settings::OPTION, array( 'key' => 'np_diag' ) );
		putenv( 'NOPANIC_ENDPOINT=http://127.0.0.1:' . IngestServer::free_port() . '/api/v1/reports' );

		$this->assertSame(
			array(
				'ok'      => false,
				'status'  => null,
				'message' => 'Could not reach NoPanic.',
			),
			Diagnostics::sendTestReport( Settings::current() )
		);
	}

	/**
	 * A deploy is posted to the deploys endpoint.
	 */
	public function test_a_deploy_is_posted(): void {
		update_option( Settings::OPTION, array( 'key' => 'np_diag' ) );
		putenv( 'NOPANIC_STAGE=production' );

		$result = Diagnostics::sendDeploy( Settings::current(), '1.2.3', 'abc123' );

		$this->assertTrue( $result['ok'] );
		$this->assertSame( 202, $result['status'] );
		$this->assertSame( 'Deploy 1.2.3 recorded.', $result['message'] );

		$requests = $this->ingest->requests();

		$this->assertCount( 1, $requests );
		$this->assertSame( 'POST', $requests[0]['method'] );
		$this->assertSame( '/api/v1/deploys', $requests[0]['uri'] );
		$this->assertSame( 'np_diag', $requests[0]['headers']['x-nopanic-key'] );
		$this->assertSame(
			array(
				'version' => '1.2.3',
				'commit'  => 'abc123',
				'stage'   => 'production',
			),
			$this->ingest->reports()[0]
		);
	}

	/**
	 * A deploy needs a key, and a rejected key is named.
	 */
	public function test_a_deploy_without_a_key_or_with_a_wrong_key(): void {
		$this->assertFalse( Diagnostics::sendDeploy( Settings::current(), '1', null )['ok'] );
		$this->assertSame( array(), $this->ingest->requests() );

		update_option( Settings::OPTION, array( 'key' => 'np_wrong' ) );
		putenv( 'NOPANIC_STAGE=production' );
		$this->ingest->respond_with( 401 );

		$this->assertSame( 'NoPanic rejected the key.', Diagnostics::sendDeploy( Settings::current(), '1', null )['message'] );
	}
}
