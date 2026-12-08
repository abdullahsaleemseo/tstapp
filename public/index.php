<?php
/**
 * TST MCP license server: public entry point.
 *
 * Only this folder goes into public_html (for example public_html/license/).
 * Everything else (src, config, keys, bin, logs) stays outside the web root.
 * When this file is moved away from the rest of the app, create app-root.php
 * next to it (see app-root.sample.php) to say where the app lives.
 */
declare(strict_types=1);

$tst_ls_root = is_file( __DIR__ . '/app-root.php' ) ? require __DIR__ . '/app-root.php' : dirname( __DIR__ );
require rtrim( (string) $tst_ls_root, '/' ) . '/src/bootstrap.php';

// Cloud platform routes; everything else is the (unchanged) license API.
$tst_path = (string) parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '/' ), PHP_URL_PATH );
$tst_base = rtrim( str_replace( '\\', '/', dirname( (string) ( $_SERVER['SCRIPT_NAME'] ?? '' ) ) ), '/' );
if ( '' !== $tst_base && str_starts_with( $tst_path, $tst_base ) ) {
	$tst_path = substr( $tst_path, strlen( $tst_base ) );
}
$tst_path = '/' . ltrim( (string) preg_replace( '#^/index\.php#', '', $tst_path ), '/' );

if ( '/api/v1' === $tst_path || str_starts_with( $tst_path, '/api/v1/' ) ) {
	\TstLicense\Cloud\Api::handle( rtrim( $tst_path, '/' ) );
} elseif ( '/mcp' === rtrim( $tst_path, '/' ) ) {
	\TstLicense\Cloud\Mcp::handle();
} else {
	\TstLicense\Api::handle();
}
