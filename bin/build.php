<?php
/**
 * Builds the distributable plugin: build/nopanic/ and build/nopanic-{version}.zip.
 *
 * Copies the allowlisted plugin files, installs the production
 * dependencies there, prefixes the client with Strauss, downgrades the prefixed
 * copy to PHP 7.4 with Rector, records the client version, lints every file
 * and zips the result.
 *
 * @package NoPanic
 */

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

require __DIR__ . '/client-version.php';

$root      = dirname( __DIR__ );
$build_dir = $root . '/build';
$target    = $build_dir . '/nopanic';

/**
 * Prints a step and runs a command, stopping the build when it fails.
 *
 * @param string $command Shell command.
 * @param string $cwd     Working directory.
 * @param array  $env     Extra environment variables.
 * @param bool   $quiet   Skip printing the command.
 */
function nopanic_run( string $command, string $cwd, array $env = array(), bool $quiet = false ): void {
	if ( ! $quiet ) {
		echo "> {$command}\n";
	}

	$process = proc_open( $command, array( 0 => STDIN, 1 => STDOUT, 2 => STDERR ), $pipes, $cwd, array_merge( getenv(), $env ) );

	if ( ! is_resource( $process ) || 0 !== proc_close( $process ) ) {
		fwrite( STDERR, "Build failed: {$command}\n" );
		exit( 1 );
	}
}

/**
 * Removes a file or a directory tree.
 *
 * @param string $path Path to remove.
 */
function nopanic_remove( string $path ): void {
	if ( is_link( $path ) || is_file( $path ) ) {
		unlink( $path );
		return;
	}

	if ( ! is_dir( $path ) ) {
		return;
	}

	foreach ( new FilesystemIterator( $path ) as $item ) {
		nopanic_remove( $item->getPathname() );
	}

	rmdir( $path );
}

/**
 * Copies a directory tree, leaving out dotfiles.
 *
 * @param string $from Source directory.
 * @param string $to   Target directory.
 */
function nopanic_copy( string $from, string $to ): void {
	mkdir( $to, 0777, true );

	foreach ( new FilesystemIterator( $from ) as $item ) {
		if ( 0 === strpos( $item->getFilename(), '.' ) ) {
			continue;
		}

		$destination = $to . '/' . $item->getFilename();

		if ( $item->isDir() ) {
			nopanic_copy( $item->getPathname(), $destination );
		} else {
			copy( $item->getPathname(), $destination );
		}
	}
}

// Only these top level entries ever ship; anything else in the working tree is ignored.
$allowlist = array( 'nopanic.php', 'uninstall.php', 'readme.txt', 'LICENSE', 'src', 'languages', 'assets' );

preg_match( '/^\s*\*\s*Version:\s*(\S+)/m', (string) file_get_contents( $root . '/nopanic.php' ), $matches );
$version = $matches[1] ?? '';

if ( '' === $version ) {
	fwrite( STDERR, "Could not read the plugin version from nopanic.php.\n" );
	exit( 1 );
}

nopanic_remove( $target );
mkdir( $target, 0777, true );

foreach ( $allowlist as $entry ) {
	$source = $root . '/' . $entry;

	if ( is_dir( $source ) ) {
		nopanic_copy( $source, $target . '/' . $entry );
	} elseif ( is_file( $source ) ) {
		copy( $source, $target . '/' . $entry );
	}
}

copy( $root . '/composer.json', $target . '/composer.json' );
copy( $root . '/composer.lock', $target . '/composer.lock' );

$php = escapeshellarg( PHP_BINARY );

nopanic_run( 'composer install --no-dev --no-interaction --no-scripts --prefer-dist', $target );
nopanic_run( $php . ' -d auto_prepend_file=' . escapeshellarg( $root . '/vendor/autoload.php' ) . ' ' . escapeshellarg( $root . '/vendor/brianhenryie/strauss/bin/strauss' ), $target );
nopanic_run(
	$php . ' -d memory_limit=-1 ' . escapeshellarg( $root . '/vendor/rector/rector/bin/rector' ) . ' process --config=' . escapeshellarg( $root . '/rector.php' ) . ' --no-progress-bar --no-diffs',
	$target,
	array( 'NOPANIC_BUILD_DIR' => $target )
);

$lock           = json_decode( (string) file_get_contents( $target . '/composer.lock' ), true );
$client_version = 'dev';

foreach ( $lock['packages'] ?? array() as $package ) {
	if ( 'nopanic/php' === ( $package['name'] ?? '' ) ) {
		$client_version = (string) $package['version'];
	}
}

$client_version_file = nopanic_set_client_version( (string) file_get_contents( $root . '/src/ClientVersion.php' ), $client_version );

if ( null === $client_version_file ) {
	fwrite( STDERR, "Could not set the client version: src/ClientVersion.php does not define NOPANIC_CLIENT_VERSION as 'dev'.\n" );
	exit( 1 );
}

file_put_contents( $target . '/src/ClientVersion.php', $client_version_file );

foreach ( array( 'vendor', 'composer.json', 'composer.lock', 'vendor-prefixed/autoload.php', 'vendor-prefixed/composer' ) as $leftover ) {
	nopanic_remove( $target . '/' . $leftover );
}

foreach ( array( 'composer.json', 'composer.lock', 'README.md', 'CHANGELOG.md' ) as $leftover ) {
	nopanic_remove( $target . '/vendor-prefixed/nopanic/php/' . $leftover );
}

$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $target, FilesystemIterator::SKIP_DOTS ) );

foreach ( $files as $file ) {
	if ( 'php' === $file->getExtension() ) {
		nopanic_run( $php . ' -l ' . escapeshellarg( $file->getPathname() ) . ' > /dev/null', $target, array(), true );
	}
}

$zip_path = $build_dir . '/nopanic-' . $version . '.zip';
nopanic_remove( $zip_path );

$zip = new ZipArchive();

if ( true !== $zip->open( $zip_path, ZipArchive::CREATE ) ) {
	fwrite( STDERR, "Could not create {$zip_path}.\n" );
	exit( 1 );
}

foreach ( $files as $file ) {
	if ( $file->isFile() ) {
		$zip->addFile( $file->getPathname(), 'nopanic/' . substr( $file->getPathname(), strlen( $target ) + 1 ) );
	}
}

$zip->close();

$allowed_top_level = array_merge( $allowlist, array( 'vendor-prefixed' ) );
$zip               = new ZipArchive();
$zip->open( $zip_path );

for ( $index = 0; $index < $zip->numFiles; $index++ ) {
	$entry = (string) $zip->getNameIndex( $index );
	$parts = explode( '/', $entry );

	if ( 'nopanic' !== $parts[0] || ! in_array( $parts[1] ?? '', $allowed_top_level, true ) || preg_match( '#(^|/)\.#', $entry ) ) {
		fwrite( STDERR, "Unexpected entry in the zip: {$entry}\n" );
		exit( 1 );
	}
}

$zip->close();

echo "Built {$zip_path} (nopanic/php {$client_version})\n";
