<?php
/**
 * A site that already has the unprefixed client keeps working next to the plugin.
 *
 * @package NoPanic
 */

namespace NoPanic\WordPress\Tests\Integration;

use WP_UnitTestCase;

/**
 * Coexistence with an unprefixed nopanic/php, as on a Bedrock site.
 */
final class CoexistenceTest extends WP_UnitTestCase {

	/**
	 * Loads the plugin in a fresh process that already declares NoPanic\Client\Client.
	 */
	public function test_the_plugin_uses_its_own_copy_next_to_an_unprefixed_client(): void {
		$plugin = dirname( __DIR__, 2 ) . '/build/nopanic/nopanic.php';

		$script = <<<'PHP'
namespace NoPanic\Client {
	class Client {
		public const STUB = true;
	}
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	require $argv[1];

	$class = new ReflectionClass( 'Pixels\NoPanic\Client\Client' );
	$client = $class->newInstance( Pixels\NoPanic\Client\Config::fromArray( array( 'key' => 'test-key' ) ) );

	echo json_encode(
		array(
			'stub_kept'    => defined( 'NoPanic\Client\Client::STUB' ),
			'own_copy'     => false !== strpos( $class->getFileName(), 'vendor-prefixed' ),
			'own_instance' => $client instanceof Pixels\NoPanic\Client\Client,
		)
	);
}
PHP;

		$command = escapeshellarg( PHP_BINARY ) . ' -d display_errors=stderr -r ' . escapeshellarg( $script ) . ' ' . escapeshellarg( $plugin ) . ' 2>&1';
		$output  = (string) shell_exec( $command );

		$this->assertSame(
			array(
				'stub_kept'    => true,
				'own_copy'     => true,
				'own_instance' => true,
			),
			json_decode( $output, true ),
			$output
		);
	}
}
