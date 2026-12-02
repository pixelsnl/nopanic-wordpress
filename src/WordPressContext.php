<?php
/**
 * The WordPress context of a report.
 *
 * @package NoPanic
 */

namespace NoPanic\WordPress;

use Pixels\NoPanic\Client\Contracts\ContextProvider;
use Throwable;
use WP_Theme;

/**
 * Gives the context group of WordPress: the version, the setup, the theme and the active plugins.
 * Developers can change the groups with the filter nopanic_context.
 */
final class WordPressContext implements ContextProvider {

	private const MAX_PLUGINS = 100;

	/**
	 * The active plugins as slug@version, read once per request.
	 *
	 * @var list<string>|null
	 */
	private $plugins = null;

	/**
	 * The context groups for the client.
	 *
	 * @return array{attributes: array<string, array<string, mixed>>}
	 */
	public function provide(): array {
		$site    = self::attempt(
			static function (): array {
				return array(
					'version'          => get_bloginfo( 'version' ),
					'multisite'        => is_multisite(),
					'locale'           => get_locale(),
					'environment_type' => wp_get_environment_type(),
					'wp_debug'         => defined( 'WP_DEBUG' ) && WP_DEBUG,
				);
			},
			array()
		);
		$themes  = self::attempt(
			static function (): array {
				$theme = wp_get_theme();

				return array(
					'theme'        => self::theme( $theme ),
					'parent_theme' => self::theme( $theme->parent() ),
				);
			},
			array(
				'theme'        => null,
				'parent_theme' => null,
			)
		);
		$plugins = self::attempt( array( $this, 'plugins' ), array() );
		$groups  = array( 'wordpress' => array_merge( $site, $themes, array( 'plugins' => $plugins ) ) );

		try {
			/**
			 * Filters the context groups that are sent with every report.
			 *
			 * @param array<string, array<string, mixed>> $groups Groups of context, keyed by name.
			 */
			$filtered = apply_filters( 'nopanic_context', $groups );
		} catch ( Throwable $e ) {
			$filtered = $groups;
		}

		return array( 'attributes' => is_array( $filtered ) ? $filtered : $groups );
	}

	/**
	 * Runs one section of the context, so that a failing section does not take the others along.
	 *
	 * @param callable $section  Builds the section.
	 * @param array    $fallback Value when it fails.
	 * @return array
	 */
	private static function attempt( callable $section, array $fallback ): array {
		try {
			$value = $section();

			return is_array( $value ) ? $value : $fallback;
		} catch ( Throwable $e ) {
			return $fallback;
		}
	}

	/**
	 * Name and version of a theme, or null when there is none.
	 *
	 * @param WP_Theme|false $theme Theme.
	 * @return array{name: string, version: string}|null
	 */
	private static function theme( $theme ): ?array {
		if ( ! $theme instanceof WP_Theme || ! $theme->exists() ) {
			return null;
		}

		return array(
			'name'    => (string) $theme->get( 'Name' ),
			'version' => (string) $theme->get( 'Version' ),
		);
	}

	/**
	 * The active plugins, network-activated ones included, as slug@version.
	 *
	 * @return list<string>
	 */
	private function plugins(): array {
		if ( null !== $this->plugins ) {
			return $this->plugins;
		}

		$files = wp_get_active_and_valid_plugins();

		if ( is_multisite() ) {
			$files = array_merge( wp_get_active_network_plugins(), $files );
		}

		$plugins = array();

		foreach ( array_slice( $files, 0, self::MAX_PLUGINS ) as $file ) {
			$plugins[] = self::plugin( $file );
		}

		$this->plugins = $plugins;

		return $plugins;
	}

	/**
	 * A plugin file as slug@version, or only the slug when it has no version.
	 *
	 * @param string $file Absolute path of the main plugin file.
	 * @return string
	 */
	private static function plugin( string $file ): string {
		$basename = plugin_basename( $file );
		$slug     = false === strpos( $basename, '/' ) ? basename( $basename, '.php' ) : dirname( $basename );
		$data     = get_file_data( $file, array( 'Version' => 'Version' ) );
		$version  = isset( $data['Version'] ) ? trim( $data['Version'] ) : '';

		return '' === $version ? $slug : $slug . '@' . $version;
	}
}
