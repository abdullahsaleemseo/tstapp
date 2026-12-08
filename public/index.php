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

\TstLicense\Api::handle();
