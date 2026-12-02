<?php
/**
 * Rector config: downgrades the prefixed client to PHP 7.4.
 *
 * @package NoPanic
 */

use Rector\Config\RectorConfig;

$nopanic_base = getenv( 'NOPANIC_BUILD_DIR' ) ? getenv( 'NOPANIC_BUILD_DIR' ) : __DIR__;

return RectorConfig::configure()
	->withPaths( array( $nopanic_base . '/vendor-prefixed' ) )
	->withDowngradeSets( php74: true );
