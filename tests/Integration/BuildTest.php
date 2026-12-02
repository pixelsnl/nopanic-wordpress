<?php
/**
 * Checks the built plugin: the client is prefixed, downgraded and autoloadable.
 *
 * @package NoPanic
 */

namespace NoPanic\WordPress\Tests\Integration;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use WP_UnitTestCase;
use ZipArchive;

/**
 * Build output tests.
 */
final class BuildTest extends WP_UnitTestCase {

	/**
	 * The prefixed client loads through the plugin autoloader.
	 */
	public function test_the_prefixed_client_is_autoloadable(): void {
		$this->assertTrue( class_exists( 'Pixels\NoPanic\Client\Client' ) );
		$this->assertTrue( class_exists( 'Pixels\NoPanic\Client\Config' ) );
		$this->assertStringContainsString( '/build/nopanic/vendor-prefixed/', ( new \ReflectionClass( 'Pixels\NoPanic\Client\Client' ) )->getFileName() );
	}

	/**
	 * The plugin does not load the unprefixed client.
	 */
	public function test_the_unprefixed_client_is_not_loaded_by_the_plugin(): void {
		$this->assertFalse( class_exists( 'NoPanic\Client\Client', false ) );
	}

	/**
	 * No file in the prefixed copy still declares the original namespace.
	 */
	public function test_no_prefixed_file_declares_the_original_namespace(): void {
		$offenders = array();
		$files     = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . '/build/nopanic/vendor-prefixed', FilesystemIterator::SKIP_DOTS )
		);

		foreach ( $files as $file ) {
			if ( 'php' === $file->getExtension() && preg_match( '/\bnamespace\s+NoPanic\\\\Client\b/', (string) file_get_contents( $file->getPathname() ) ) ) {
				$offenders[] = $file->getPathname();
			}
		}

		$this->assertSame( array(), $offenders );
	}

	/**
	 * The downgrade left no PHP 8 only syntax behind that PHP 7.4 cannot parse.
	 */
	public function test_the_prefixed_client_has_no_php_8_syntax(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/build/nopanic/vendor-prefixed/nopanic/php/src/Client.php' );

		$this->assertDoesNotMatchRegularExpression( '/function __construct\(\s*(private|public|protected)\s/', $source );
		$this->assertDoesNotMatchRegularExpression( '/\bmatch\s*\(/', $source );
	}

	/**
	 * The client version constant is defined.
	 */
	public function test_the_client_version_is_defined(): void {
		$this->assertTrue( defined( 'NOPANIC_CLIENT_VERSION' ) );
		$this->assertNotSame( '', NOPANIC_CLIENT_VERSION );
	}

	/**
	 * The zip holds only allowlisted entries, no dotfiles and a GPL license.
	 */
	public function test_the_zip_contains_only_allowlisted_entries(): void {
		$zips = glob( dirname( __DIR__, 2 ) . '/build/nopanic-*.zip' );
		$this->assertNotEmpty( $zips );

		$zip = new ZipArchive();
		$this->assertTrue( $zip->open( $zips[0] ) );

		$allowed = array( 'nopanic.php', 'uninstall.php', 'readme.txt', 'LICENSE', 'src', 'languages', 'assets', 'vendor-prefixed' );
		$entries = array();

		$total = $zip->count();

		for ( $index = 0; $index < $total; $index++ ) {
			$entries[] = (string) $zip->getNameIndex( $index );
		}

		$this->assertContains( 'nopanic/nopanic.php', $entries );
		$this->assertContains( 'nopanic/LICENSE', $entries );

		foreach ( $entries as $entry ) {
			$parts = explode( '/', $entry );

			$this->assertSame( 'nopanic', $parts[0], $entry );
			$this->assertContains( $parts[1], $allowed, $entry );
			$this->assertDoesNotMatchRegularExpression( '#(^|/)\.#', $entry );
		}

		$this->assertStringContainsString( 'GNU GENERAL PUBLIC LICENSE', (string) $zip->getFromName( 'nopanic/LICENSE' ) );
	}
}
