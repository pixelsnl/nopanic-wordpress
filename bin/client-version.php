<?php
/**
 * Sets the version of the bundled client in src/ClientVersion.php. Used by bin/build.php.
 *
 * @package NoPanic
 */

/**
 * Replaces the 'dev' placeholder of NOPANIC_CLIENT_VERSION with the version.
 *
 * @param string $source  Contents of src/ClientVersion.php.
 * @param string $version The locked version of nopanic/php.
 * @return string|null Null when the placeholder is not there, so the build cannot ship 'dev' unnoticed.
 */
function nopanic_set_client_version( string $source, string $version ): ?string {
	$placeholder = "define( 'NOPANIC_CLIENT_VERSION', 'dev' );";

	if ( 1 !== substr_count( $source, $placeholder ) ) {
		return null;
	}

	return str_replace( $placeholder, "define( 'NOPANIC_CLIENT_VERSION', " . var_export( $version, true ) . ' );', $source );
}
