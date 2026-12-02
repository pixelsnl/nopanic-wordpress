<?php
/**
 * A stand-in for WP-CLI while it runs `wp plugin list --status=active`.
 *
 * @package NoPanic
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals, Generic.Files.OneObjectStructurePerFile, Generic.Classes.DuplicateClassName

define( 'WP_CLI', true );

/**
 * The parts of WP_CLI\Runner that the plugin reads.
 */
final class NoPanic_Fake_WP_CLI_Runner {

	/**
	 * Positional arguments of the command.
	 *
	 * @var list<string>
	 */
	public $arguments = array( 'plugin', 'list' );

	/**
	 * Finds the command for the arguments.
	 *
	 * @param list<string> $args Positional arguments.
	 * @return array{0: object, 1: list<string>, 2: list<string>}
	 */
	public function find_command_to_run( $args ) {
		return array( new stdClass(), array(), array_slice( $args, 0, 2 ) );
	}
}

/**
 * The WP_CLI facade.
 */
final class WP_CLI {

	/**
	 * The runner.
	 *
	 * @return NoPanic_Fake_WP_CLI_Runner
	 */
	public static function get_runner() {
		return new NoPanic_Fake_WP_CLI_Runner();
	}
}
