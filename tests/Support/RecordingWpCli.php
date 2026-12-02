<?php
/**
 * A stand-in for WP-CLI that records what the commands print.
 *
 * @package NoPanic
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals, Generic.Files.OneObjectStructurePerFile

/**
 * What WP_CLI::error() throws; the real one exits.
 */
final class NoPanic_Recorded_WP_CLI_Error extends RuntimeException {
}

/**
 * The WP_CLI facade, recording its calls.
 */
final class WP_CLI {

	/**
	 * The calls, each as array( method, argument ).
	 *
	 * @var list<array{0: string, 1: string}>
	 */
	public static $calls = array();

	/**
	 * Commands registered with add_command().
	 *
	 * @var array<string, mixed>
	 */
	public static $commands = array();

	/**
	 * Forgets the recorded calls.
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$calls    = array();
		self::$commands = array();
	}

	/**
	 * Records a command.
	 *
	 * @param string $name Command name.
	 * @param mixed  $handler Class or callable.
	 * @return void
	 */
	public static function add_command( $name, $handler ) {
		self::$commands[ $name ] = $handler;
	}

	/**
	 * Records a success line.
	 *
	 * @param string $message Message.
	 * @return void
	 */
	public static function success( $message ) {
		self::$calls[] = array( 'success', $message );
	}

	/**
	 * Records a warning.
	 *
	 * @param string $message Message.
	 * @return void
	 */
	public static function warning( $message ) {
		self::$calls[] = array( 'warning', $message );
	}

	/**
	 * Records an error and stops, like the real one.
	 *
	 * @param string $message Message.
	 * @return void
	 * @throws NoPanic_Recorded_WP_CLI_Error Always.
	 */
	public static function error( $message ) {
		self::$calls[] = array( 'error', $message );

		throw new NoPanic_Recorded_WP_CLI_Error( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
	}
}
