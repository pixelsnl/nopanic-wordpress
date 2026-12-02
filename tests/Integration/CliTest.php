<?php
/**
 * The WP-CLI commands.
 *
 * @package NoPanic
 */

namespace NoPanic\WordPress\Tests\Integration;

use NoPanic\WordPress\Cli\Command;
use NoPanic\WordPress\Plugin;
use NoPanic\WordPress\Settings;
use ReflectionProperty;
use NoPanic\WordPress\Tests\Support\IngestServer;
use WP_CLI;
use WP_UnitTestCase;

/**
 * The commands, called directly against a local ingest server and a stand-in for WP-CLI.
 */
final class CliTest extends WP_UnitTestCase {

	/**
	 * The local ingest server.
	 *
	 * @var IngestServer
	 */
	private $ingest;

	/**
	 * Directories made by a test.
	 *
	 * @var list<string>
	 */
	private $directories = array();

	/**
	 * Loads the stand-in for WP-CLI once.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();

		if ( ! class_exists( 'WP_CLI', false ) ) {
			require_once dirname( __DIR__ ) . '/Support/RecordingWpCli.php';
		}
	}

	/**
	 * Starts the server and points the client at it.
	 */
	public function set_up(): void {
		parent::set_up();

		WP_CLI::reset();
		$this->ingest = new IngestServer();
		putenv( 'NOPANIC_ENDPOINT=' . $this->ingest->url() );
		update_option( Settings::OPTION, array( 'key' => 'np_cli' ) );
	}

	/**
	 * Removes the variables and directories a test makes.
	 */
	public function tear_down(): void {
		putenv( 'NOPANIC_ENDPOINT' );
		putenv( 'NOPANIC_STAGE' );
		putenv( 'NOPANIC_APP_VERSION' );

		foreach ( $this->directories as $directory ) {
			exec( 'rm -rf ' . escapeshellarg( $directory ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec
		}

		parent::tear_down();
	}

	/**
	 * Runs a command method and returns the message of the error it ended with, if any.
	 *
	 * @param Command              $command Command.
	 * @param string               $method  test or deploy.
	 * @param array<string,string> $options Options.
	 * @return string|null
	 */
	private function run_command( Command $command, string $method, array $options = array() ): ?string {
		try {
			'test' === $method ? $command->test() : $command->deploy( array(), $options );
		} catch ( \NoPanic_Recorded_WP_CLI_Error $e ) {
			return $e->getMessage();
		}

		return null;
	}

	/**
	 * Makes a directory, optionally a git repository with one commit.
	 *
	 * @param bool $repository Whether to make it a repository.
	 * @return string
	 */
	private function directory( bool $repository ): string {
		$directory = sys_get_temp_dir() . '/nopanic-cli-' . uniqid( '', true );
		mkdir( $directory ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir

		$this->directories[] = $directory;

		if ( $repository ) {
			exec( 'cd ' . escapeshellarg( $directory ) . ' && git init -q && git -c user.name=t -c user.email=t@example.com commit -q --allow-empty -m init' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec
		}

		return $directory;
	}

	/**
	 * Under WP-CLI boot() registers the command, also without a key.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_boot_registers_the_command_under_wp_cli(): void {
		delete_option( Settings::OPTION );
		define( 'WP_CLI', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
		WP_CLI::reset();

		$booted = new ReflectionProperty( Plugin::class, 'booted' );
		$booted->setAccessible( true );
		$booted->setValue( null, false );

		Plugin::boot();

		$this->assertSame( array( 'nopanic' => Command::class ), WP_CLI::$commands );
	}

	/**
	 * Outside WP-CLI boot() registers nothing.
	 */
	public function test_boot_registers_no_command_outside_wp_cli(): void {
		$booted = new ReflectionProperty( Plugin::class, 'booted' );
		$booted->setAccessible( true );
		$booted->setValue( null, false );

		Plugin::boot();

		$this->assertSame( array(), WP_CLI::$commands );
	}

	/**
	 * Test sends one report and says so.
	 */
	public function test_test_sends_one_report(): void {
		$error = $this->run_command( new Command(), 'test' );

		$this->assertNull( $error );
		$this->assertSame( array( array( 'success', 'Test report sent. Check your project on nopanic.app.' ) ), WP_CLI::$calls );
		$this->assertCount( 1, $this->ingest->requests() );
	}

	/**
	 * Test without a key is an error and sends nothing.
	 */
	public function test_test_without_a_key_is_an_error(): void {
		delete_option( Settings::OPTION );

		$error = $this->run_command( new Command(), 'test' );

		$this->assertSame( 'No NoPanic key. Define NOPANIC_KEY or set it under Settings → NoPanic.', $error );
		$this->assertSame( array(), $this->ingest->requests() );
	}

	/**
	 * A rejected key is an error.
	 */
	public function test_test_with_a_rejected_key_is_an_error(): void {
		$this->ingest->respond_with( 401 );

		$this->assertSame( 'NoPanic rejected the key.', $this->run_command( new Command(), 'test' ) );
	}

	/**
	 * Deploy sends the version and commit it is given.
	 */
	public function test_deploy_sends_the_given_version_and_commit(): void {
		$error = $this->run_command(
			new Command( $this->directory( false ) ),
			'deploy',
			array(
				'version' => '2.4.0',
				'commit'  => 'abc',
			)
		);

		$this->assertNull( $error );
		$this->assertSame( array( array( 'success', 'Deploy 2.4.0 recorded.' ) ), WP_CLI::$calls );

		$requests = $this->ingest->requests();

		$this->assertCount( 1, $requests );
		$this->assertStringEndsWith( '/deploys', $requests[0]['uri'] );
		$this->assertSame(
			array(
				'version' => '2.4.0',
				'commit'  => 'abc',
				'stage'   => wp_get_environment_type(),
			),
			json_decode( $requests[0]['body'], true )
		);
	}

	/**
	 * Without options the version comes from NOPANIC_APP_VERSION, the commit from git.
	 */
	public function test_deploy_takes_the_version_from_the_environment_and_the_commit_from_git(): void {
		putenv( 'NOPANIC_APP_VERSION=3.1.0' );
		$directory = $this->directory( true );
		$head      = trim( (string) shell_exec( 'cd ' . escapeshellarg( $directory ) . ' && git rev-parse HEAD' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec

		$this->assertNull( $this->run_command( new Command( $directory ), 'deploy' ) );

		$body = json_decode( $this->ingest->requests()[0]['body'], true );

		$this->assertSame( '3.1.0', $body['version'] );
		$this->assertSame( $head, $body['commit'] );
	}

	/**
	 * Without a version anywhere the short git commit is used.
	 */
	public function test_deploy_falls_back_to_the_short_git_commit(): void {
		$directory = $this->directory( true );
		$short     = trim( (string) shell_exec( 'cd ' . escapeshellarg( $directory ) . ' && git rev-parse --short HEAD' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec

		$this->assertNull( $this->run_command( new Command( $directory ), 'deploy' ) );

		$this->assertSame( $short, json_decode( $this->ingest->requests()[0]['body'], true )['version'] );
		$this->assertSame( array( array( 'success', 'Deploy ' . $short . ' recorded.' ) ), WP_CLI::$calls );
	}

	/**
	 * A branch that git packed (git gc) is found in packed-refs.
	 */
	public function test_deploy_finds_the_commit_of_a_packed_branch(): void {
		$directory = $this->directory( true );
		$head      = trim( (string) shell_exec( 'cd ' . escapeshellarg( $directory ) . ' && git pack-refs --all && git rev-parse HEAD' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec

		$this->assertFileExists( $directory . '/.git/packed-refs' );
		$this->assertSame( array(), glob( $directory . '/.git/refs/heads/*' ) );

		$this->run_command( new Command( $directory ), 'deploy', array( 'version' => '1.0.0' ) );

		$this->assertSame( $head, json_decode( $this->ingest->requests()[0]['body'], true )['commit'] );
	}

	/**
	 * A detached HEAD holds the hash itself, and a site in a subfolder of its repository finds the repository above it.
	 */
	public function test_deploy_finds_a_detached_head_from_a_subfolder(): void {
		$directory = $this->directory( true );
		$head      = trim( (string) shell_exec( 'cd ' . escapeshellarg( $directory ) . ' && git rev-parse HEAD && git checkout -q --detach' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec
		$subfolder = $directory . '/web/wp';
		mkdir( $subfolder, 0777, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir

		$this->run_command( new Command( $subfolder ), 'deploy', array( 'version' => '1.0.0' ) );

		$this->assertSame( $head, json_decode( $this->ingest->requests()[0]['body'], true )['commit'] );
	}

	/**
	 * In a linked worktree on a branch, HEAD is in the worktree and the branch in the main repository.
	 */
	public function test_deploy_finds_the_commit_in_a_linked_worktree(): void {
		if ( '' === trim( (string) shell_exec( 'command -v git' ) ) ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec
			$this->markTestSkipped( 'git is not installed.' );
		}

		$directory = $this->directory( true );
		$worktree  = $this->directory( false ) . '/linked';
		$head      = trim( (string) shell_exec( 'cd ' . escapeshellarg( $directory ) . ' && git rev-parse HEAD && git worktree add -q -b feature ' . escapeshellarg( $worktree ) . ' 2>&1' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec
		$head      = (string) strtok( $head, "\n" );

		$this->assertFileExists( $worktree . '/.git' );
		$this->assertFileDoesNotExist( $worktree . '/.git/HEAD' );

		$this->run_command( new Command( $worktree ), 'deploy', array( 'version' => '1.0.0' ) );

		$this->assertSame( $head, json_decode( $this->ingest->requests()[0]['body'], true )['commit'] );
	}

	/**
	 * A repository more than two levels above the site is not picked up.
	 */
	public function test_deploy_does_not_look_further_than_two_levels_up(): void {
		$directory = $this->directory( true );
		$deep      = $directory . '/a/b/c';
		mkdir( $deep, 0777, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir

		$this->run_command( new Command( $deep ), 'deploy', array( 'version' => '1.0.0' ) );

		$this->assertNull( json_decode( $this->ingest->requests()[0]['body'], true )['commit'] );
	}

	/**
	 * Outside a git repository there is no version to fall back on.
	 */
	public function test_deploy_without_a_version_is_an_error(): void {
		$error = $this->run_command( new Command( $this->directory( false ) ), 'deploy' );

		$this->assertSame( 'Could not determine a version. Pass --version.', $error );
		$this->assertSame( array(), $this->ingest->requests() );
	}

	/**
	 * Outside git the commit is null.
	 */
	public function test_deploy_outside_git_sends_a_null_commit(): void {
		$this->run_command( new Command( $this->directory( false ) ), 'deploy', array( 'version' => '1.0.0' ) );

		$this->assertNull( json_decode( $this->ingest->requests()[0]['body'], true )['commit'] );
	}

	/**
	 * An inactive stage warns, sends nothing and does not fail.
	 */
	public function test_deploy_in_an_inactive_stage_warns_and_sends_nothing(): void {
		putenv( 'NOPANIC_STAGE=local' );

		$error = $this->run_command( new Command(), 'deploy', array( 'version' => '1.0.0' ) );

		$this->assertNull( $error );
		$this->assertSame( array( array( 'warning', 'NoPanic is not active for stage local. Nothing was sent.' ) ), WP_CLI::$calls );
		$this->assertSame( array(), $this->ingest->requests() );
	}

	/**
	 * Without a key deploy is an error.
	 */
	public function test_deploy_without_a_key_is_an_error(): void {
		delete_option( Settings::OPTION );

		$error = $this->run_command( new Command(), 'deploy', array( 'version' => '1.0.0' ) );

		$this->assertSame( 'No NoPanic key. Define NOPANIC_KEY or set it under Settings → NoPanic.', $error );
		$this->assertSame( array(), $this->ingest->requests() );
	}

	/**
	 * A failing response is an error.
	 */
	public function test_deploy_failure_is_an_error(): void {
		$this->ingest->respond_with( 500 );

		$error = $this->run_command( new Command(), 'deploy', array( 'version' => '1.0.0' ) );

		$this->assertSame( 'NoPanic responded with HTTP status 500.', $error );
	}
}
