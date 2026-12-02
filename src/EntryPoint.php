<?php
/**
 * Detects how WordPress was entered: WP-CLI, cron, AJAX, REST or the admin.
 *
 * @package NoPanic
 */

namespace NoPanic\WordPress;

use Pixels\NoPanic\Client\Contracts\ContextProvider;
use Throwable;
use WP_REST_Request;
use WP_REST_Server;

/**
 * The entry point of the request. It is detected when a report is made, because the type of
 * request is not known yet when the plugin loads. A front end request is left to the client,
 * which reports the normalised path.
 */
final class EntryPoint implements ContextProvider {

	/**
	 * Hooks of the fatal error handler, which run around the error rather than lead to it.
	 */
	private const FATAL_HOOKS = array( 'wp_should_handle_php_error', 'wp_php_error_message' );

	/**
	 * The REST server that dispatches the request.
	 *
	 * @var WP_REST_Server|null
	 */
	private $rest_server = null;

	/**
	 * The REST request that is dispatched.
	 *
	 * @var WP_REST_Request|null
	 */
	private $rest_request = null;

	/**
	 * The identifier of the REST request, once it is known.
	 *
	 * @var string|null
	 */
	private $rest_identifier = null;

	/**
	 * Remembers the REST request once it is dispatched.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'rest_pre_dispatch', array( $this, 'remember_rest_request' ), 10, 3 );
	}

	/**
	 * Filter rest_pre_dispatch: remembers the first request of a REST request. Requests that
	 * PHP code dispatches itself during another type of request, such as preloading, do not count.
	 *
	 * @param mixed $result  Response so far; returned unchanged.
	 * @param mixed $server  REST server.
	 * @param mixed $request REST request.
	 * @return mixed
	 */
	public function remember_rest_request( $result, $server = null, $request = null ) {
		try {
			if (
				null === $this->rest_request
				&& defined( 'REST_REQUEST' ) && REST_REQUEST
				&& $server instanceof WP_REST_Server
				&& $request instanceof WP_REST_Request
			) {
				$this->rest_server  = $server;
				$this->rest_request = $request;
			}
		} catch ( Throwable $e ) {
			// Never break the request.
		}

		return $result;
	}

	/**
	 * The entry point for the client.
	 *
	 * @return array{entry_point?: array{type: string, identifier: string}}
	 */
	public function provide(): array {
		$entry_point = $this->detect();

		return null === $entry_point ? array() : array( 'entry_point' => $entry_point );
	}

	/**
	 * Detects the entry point, or null for a front end request.
	 *
	 * @return array{type: string, identifier: string}|null
	 */
	public function detect(): ?array {
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI', false ) ) {
			return self::entry( 'cli', $this->cli_command() );
		}

		if ( wp_doing_cron() ) {
			return self::entry( 'cron', $this->running_hook() );
		}

		if ( wp_doing_ajax() ) {
			$action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

			return self::entry( 'ajax', $action );
		}

		if ( null !== $this->rest_request ) {
			if ( null === $this->rest_identifier ) {
				$this->rest_identifier = $this->rest_route();
			}

			return self::entry( 'rest', $this->rest_identifier );
		}

		if ( is_admin() ) {
			return self::entry( 'admin', $this->admin_page() );
		}

		return null;
	}

	/**
	 * Builds an entry point.
	 *
	 * @param string $type       Type.
	 * @param string $identifier Identifier.
	 * @return array{type: string, identifier: string}
	 */
	private static function entry( string $type, string $identifier ): array {
		return array(
			'type'       => $type,
			'identifier' => $identifier,
		);
	}

	/**
	 * The WP-CLI command, such as "wp plugin list", without its arguments.
	 *
	 * @return string
	 */
	private function cli_command(): string {
		$runner = \WP_CLI::get_runner();
		$args   = is_object( $runner ) ? $runner->arguments : array();
		$args   = is_array( $args ) ? array_values( array_filter( $args, 'is_string' ) ) : array();
		$path   = $args;

		if ( is_object( $runner ) && method_exists( $runner, 'find_command_to_run' ) ) {
			$found = $runner->find_command_to_run( $args );

			if ( is_array( $found ) && isset( $found[2] ) && is_array( $found[2] ) ) {
				$path = $found[2];
			}
		}

		return trim( 'wp ' . implode( ' ', $path ) );
	}

	/**
	 * The outermost hook that runs: during a cron request that is the cron event.
	 *
	 * @return string
	 */
	private function running_hook(): string {
		global $wp_current_filter;

		foreach ( is_array( $wp_current_filter ) ? $wp_current_filter : array() as $hook ) {
			if ( is_string( $hook ) && ! in_array( $hook, self::FATAL_HOOKS, true ) ) {
				return $hook;
			}
		}

		return 'wp-cron.php';
	}

	/**
	 * Method and route pattern of the REST route that matches, such as "GET /wp/v2/posts/(?P<id>[\d]+)".
	 *
	 * @return string
	 */
	private function rest_route(): string {
		$request = $this->rest_request;
		$path    = $request->get_route();
		$route   = $path;

		foreach ( array_keys( $this->rest_server->get_routes() ) as $pattern ) {
			if ( is_string( $pattern ) && 1 === preg_match( '@^' . $pattern . '$@i', $path ) ) {
				$route = $pattern;
				break;
			}
		}

		return $request->get_method() . ' ' . $route;
	}

	/**
	 * The admin screen, plus its page parameter, such as "options-general.php?page=nopanic".
	 *
	 * @return string
	 */
	private function admin_page(): string {
		global $pagenow;

		$screen = is_string( $pagenow ) ? $pagenow : '';
		$page   = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		return '' === $page ? $screen : $screen . '?page=' . $page;
	}
}
