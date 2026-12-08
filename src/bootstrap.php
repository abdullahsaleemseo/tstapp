<?php
/**
 * Loads configuration and classes. Shared by public/index.php and bin/*.php.
 */
declare(strict_types=1);

namespace TstLicense;

if ( PHP_VERSION_ID < 80100 ) {
	http_response_code( 500 );
	exit( "TST MCP license server needs PHP 8.1 or newer.\n" );
}

define( 'TST_LS_ROOT', dirname( __DIR__ ) );

date_default_timezone_set( 'UTC' );

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = __NAMESPACE__ . '\\';
		if ( str_starts_with( $class, $prefix ) ) {
			$file = __DIR__ . '/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require $file;
			}
		}
	}
);

/**
 * The configuration array (config/config.php, or the file named by the
 * TST_LICENSE_CONFIG environment variable).
 */
function config(): array {
	static $config = null;
	if ( null === $config ) {
		$path = getenv( 'TST_LICENSE_CONFIG' ) ?: TST_LS_ROOT . '/config/config.php';
		if ( ! is_file( $path ) ) {
			throw new \RuntimeException( 'Missing config file: copy config/config.sample.php to config/config.php.' );
		}
		$config = require $path;
		if ( ! is_array( $config ) ) {
			throw new \RuntimeException( 'config.php must return an array.' );
		}
	}
	return $config;
}

/** Writes a line to the server-side log (never to the client). */
function log_error( string $message ): void {
	$file = null;
	try {
		$file = config()['log_file'] ?? null;
	} catch ( \Throwable $e ) {
		// No config yet: fall back to PHP's own log.
	}
	$line = '[' . gmdate( 'Y-m-d H:i:s' ) . ' UTC] ' . $message . "\n";
	if ( is_string( $file ) && '' !== $file && ( is_dir( dirname( $file ) ) || @mkdir( dirname( $file ), 0700, true ) ) ) {
		@error_log( $line, 3, $file );
		return;
	}
	error_log( rtrim( $line ) );
}
