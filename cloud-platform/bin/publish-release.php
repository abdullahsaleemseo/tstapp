<?php
declare(strict_types=1);

/**
 * Publish a plugin release so active sites can auto-update.
 *
 * Usage:
 *   php bin/publish-release.php <path-to-zip> <version> [--requires=6.9] \
 *       [--tested=7.1] [--requires-php=8.1] [--changelog="..."]
 *
 * Copies the zip into releases/ and writes releases/manifest.json. The zip's
 * top-level folder must be the plugin folder (e.g. rankorbit-mcp/), the same
 * as a normal WordPress plugin zip.
 */

require __DIR__ . '/../src/bootstrap.php';

$argv = $_SERVER['argv'] ?? array();
array_shift( $argv );

$positional = array();
$opts       = array();
foreach ( $argv as $arg ) {
	if ( 1 === preg_match( '/^--([a-z-]+)=(.*)$/', $arg, $m ) ) {
		$opts[ $m[1] ] = $m[2];
	} else {
		$positional[] = $arg;
	}
}

if ( count( $positional ) < 2 ) {
	fwrite( STDERR, "Usage: php bin/publish-release.php <zip> <version> [--requires=] [--tested=] [--requires-php=] [--changelog=]\n" );
	exit( 1 );
}

[ $zip, $version ] = $positional;

if ( ! is_file( $zip ) ) {
	fwrite( STDERR, "Zip not found: $zip\n" );
	exit( 1 );
}
if ( 1 !== preg_match( '/^\d+\.\d+(\.\d+)?$/', $version ) ) {
	fwrite( STDERR, "Version must look like 3.30.0 (got: $version)\n" );
	exit( 1 );
}

$config = \TstLicense\config();
$dir    = rtrim( (string) ( $config['releases']['dir'] ?? '' ), '/' );
if ( '' === $dir ) {
	fwrite( STDERR, "config['releases']['dir'] is not set.\n" );
	exit( 1 );
}
if ( ! is_dir( $dir ) && ! mkdir( $dir, 0750, true ) && ! is_dir( $dir ) ) {
	fwrite( STDERR, "Could not create releases dir: $dir\n" );
	exit( 1 );
}

$filename = 'tst-mcp-' . $version . '.zip';
$dest     = $dir . '/' . $filename;
if ( ! copy( $zip, $dest ) ) {
	fwrite( STDERR, "Could not copy zip to $dest\n" );
	exit( 1 );
}

$manifest = array(
	'version'      => $version,
	'file'         => $filename,
	'requires'     => $opts['requires'] ?? '6.9',
	'tested'       => $opts['tested'] ?? '',
	'requires_php' => $opts['requires-php'] ?? '8.1',
	'changelog'    => $opts['changelog'] ?? '',
	'published_at' => gmdate( 'c' ),
	'sha256'       => hash_file( 'sha256', $dest ),
);

$manifest_path = (string) ( $config['releases']['manifest'] ?? ( $dir . '/manifest.json' ) );
file_put_contents( $manifest_path, json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );

echo "Published version $version\n";
echo "  zip:      $dest\n";
echo "  manifest: $manifest_path\n";
echo "  sha256:   {$manifest['sha256']}\n";
