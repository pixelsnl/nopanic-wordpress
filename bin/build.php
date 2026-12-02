<?php
/**
 * Builds the distributable plugin: build/nopanic/ and build/nopanic-{version}.zip.
 *
 * Copies the plugin (filtered through .distignore), installs the production
 * dependencies there, prefixes the client with Strauss, downgrades the prefixed
 * copy to PHP 7.4 with Rector, records the client version, lints every file
 * and zips the result.
 *
 * @package NoPanic
 */

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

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
 * Copies a directory tree, skipping top level entries that .distignore lists.
 *
 * @param string   $from    Source directory.
 * @param string   $to      Target directory.
 * @param string[] $ignored Top level names to skip.
 */
function nopanic_copy( string $from, string $to, array $ignored ): void {
	mkdir( $to, 0777, true );

	foreach ( new FilesystemIterator( $from ) as $item ) {
		if ( in_array( $item->getFilename(), $ignored, true ) ) {
			continue;
		}

		$destination = $to . '/' . $item->getFilename();

		if ( $item->isDir() ) {
			nopanic_copy( $item->getPathname(), $destination, array() );
		} else {
			copy( $item->getPathname(), $destination );
		}
	}
}

$ignored = array_values(
	array_filter(
		array_map( 'trim', file( $root . '/.distignore', FILE_IGNORE_NEW_LINES ) ),
		static function ( string $line ): bool {
			return '' !== $line && '#' !== $line[0];
		}
	)
);

preg_match( '/^\s*\*\s*Version:\s*(\S+)/m', (string) file_get_contents( $root . '/nopanic.php' ), $matches );
$version = $matches[1] ?? '';

if ( '' === $version ) {
	fwrite( STDERR, "Could not read the plugin version from nopanic.php.\n" );
	exit( 1 );
}

nopanic_remove( $target );
nopanic_copy( $root, $target, $ignored );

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

$client_version_file = file_get_contents( $root . '/src/ClientVersion.php' );
$client_version_file = str_replace( "define( 'NOPANIC_CLIENT_VERSION', 'dev' );", "define( 'NOPANIC_CLIENT_VERSION', " . var_export( $client_version, true ) . ' );', (string) $client_version_file );
file_put_contents( $target . '/src/ClientVersion.php', $client_version_file );

foreach ( array( 'vendor', 'LICENSE', 'composer.json', 'composer.lock', 'vendor-prefixed/autoload.php', 'vendor-prefixed/composer' ) as $leftover ) {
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

echo "Built {$zip_path} (nopanic/php {$client_version})\n";
