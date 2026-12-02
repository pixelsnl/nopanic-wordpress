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
	 * The directory where the git repository is looked for.
	 *
	 * @var string
	 */
	private $working_directory;

	/**
	 * Makes the command.
	 *
	 * @param string|null $working_directory Where the git repository is looked for; ABSPATH when null.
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
			$result = Diagnostics::sendTestReport( Settings::current(), Diagnostics::CONTEXT_CLI );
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
				$result = Diagnostics::sendDeploy( $settings, '', null, Diagnostics::CONTEXT_CLI );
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
					$version = is_string( $options['applicationVersion'] ) && '' !== $options['applicationVersion'] ? $options['applicationVersion'] : $this->short_commit();
				}

				if ( null === $version ) {
					$result = array(
						'ok'      => false,
						'message' => __( 'Could not determine a version. Pass --version.', 'nopanic' ),
					);
				} else {
					$commit = $this->option( $assoc_args, 'commit' );
					$result = Diagnostics::sendDeploy( $settings, $version, null === $commit ? $this->git_head() : $commit, Diagnostics::CONTEXT_CLI );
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
	 * The first seven characters of the commit. Git's own short hash can be longer in a big
	 * repository; seven is what a version label needs.
	 *
	 * @return string|null
	 */
	private function short_commit(): ?string {
		$commit = $this->git_head();

		return null === $commit ? null : substr( $commit, 0, 7 );
	}

	/**
	 * The commit that HEAD points to, read from the .git directory without running git. Looks in
	 * the working directory and in the two directories above it (a WordPress root, or a Bedrock
	 * web/wp folder inside the repository), never further, so an unrelated repository higher up is
	 * not picked up. Stops at the first directory that open_basedir does not allow.
	 *
	 * @return string|null The 40 character hash, or null outside a git repository.
	 */
	private function git_head(): ?string {
		$directory = rtrim( wp_normalize_path( $this->working_directory ), '/' );

		for ( $level = 0; $level < 3 && '' !== $directory; $level++ ) {
			if ( ! $this->is_allowed( $directory ) ) {
				break;
			}

			$git_directory = $this->git_directory( $directory . '/.git' );

			if ( null !== $git_directory ) {
				return $this->resolve_head( $git_directory );
			}

			$parent = dirname( $directory );

			if ( $parent === $directory ) {
				break;
			}

			$directory = $parent;
		}

		return null;
	}

	/**
	 * Whether open_basedir, when set, allows looking at this path.
	 *
	 * @param string $path Absolute path.
	 * @return bool
	 */
	private function is_allowed( string $path ): bool {
		$basedir = (string) ini_get( 'open_basedir' );

		if ( '' === $basedir ) {
			return true;
		}

		foreach ( explode( PATH_SEPARATOR, $basedir ) as $allowed ) {
			$allowed = rtrim( wp_normalize_path( $allowed ), '/' );

			if ( '' !== $allowed && ( $path === $allowed || 0 === strpos( $path . '/', $allowed . '/' ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The git directory behind a `.git` entry: the folder itself, or the target of a `gitdir:` file
	 * as worktrees and submodules have.
	 *
	 * @param string $entry Path of the `.git` entry.
	 * @return string|null
	 */
	private function git_directory( string $entry ): ?string {
		if ( ! $this->is_allowed( $entry ) ) {
			return null;
		}

		if ( is_dir( $entry ) ) {
			return $entry;
		}

		$contents = $this->read( $entry );

		if ( null === $contents || 0 !== strpos( $contents, 'gitdir:' ) ) {
			return null;
		}

		$target = trim( substr( $contents, 7 ) );

		if ( '' === $target ) {
			return null;
		}

		$target = path_is_absolute( $target ) ? $target : dirname( $entry ) . '/' . $target;

		return $this->is_allowed( $target ) && is_dir( $target ) ? $target : null;
	}

	/**
	 * Follows HEAD to a commit hash. In a linked worktree HEAD lives in the git directory of the
	 * worktree, while the branches and packed-refs live in the common directory that `commondir` names.
	 *
	 * @param string $git_directory The git directory.
	 * @return string|null
	 */
	private function resolve_head( string $git_directory ): ?string {
		$head = $this->read( $git_directory . '/HEAD' );

		if ( null === $head ) {
			return null;
		}

		if ( 1 === preg_match( '/^[0-9a-f]{40}$/', $head ) ) {
			return $head;
		}

		if ( 1 !== preg_match( '#^ref:\s*(refs/[A-Za-z0-9._/-]+)$#', $head, $matches ) || false !== strpos( $matches[1], '..' ) ) {
			return null;
		}

		$directories = array( $git_directory );
		$common      = $this->read( $git_directory . '/commondir' );

		if ( null !== $common && '' !== $common ) {
			$directories[] = path_is_absolute( $common ) ? $common : $git_directory . '/' . $common;
		}

		foreach ( $directories as $directory ) {
			$reference = $this->read( $directory . '/' . $matches[1] );

			if ( null !== $reference && 1 === preg_match( '/^[0-9a-f]{40}$/', $reference ) ) {
				return $reference;
			}

			$packed = $this->read( $directory . '/packed-refs' );

			if ( null !== $packed && 1 === preg_match( '/^([0-9a-f]{40}) ' . preg_quote( $matches[1], '/' ) . '$/m', $packed, $found ) ) {
				return $found[1];
			}
		}

		return null;
	}

	/**
	 * The trimmed contents of a small local file, or null when it cannot be read.
	 *
	 * @param string $file Absolute path.
	 * @return string|null
	 */
	private function read( string $file ): ?string {
		if ( ! $this->is_allowed( wp_normalize_path( $file ) ) || ! is_file( $file ) || ! is_readable( $file ) ) {
			return null;
		}

		$contents = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		return false === $contents ? null : trim( $contents );
	}
}
