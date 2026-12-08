<?php
/**
 * TST MCP license admin panel: entry point (index.php?p=...).
 * The code lives in src/Admin, outside public_html.
 */
declare(strict_types=1);

$tst_ls_root = is_file( dirname( __DIR__ ) . '/app-root.php' ) ? require dirname( __DIR__ ) . '/app-root.php' : dirname( __DIR__, 2 );
require rtrim( (string) $tst_ls_root, '/' ) . '/src/bootstrap.php';
require TST_LS_ROOT . '/src/Admin/helpers.php';

\TstLicense\Admin\App::run();
