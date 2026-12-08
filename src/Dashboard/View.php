<?php
declare(strict_types=1);

namespace TstLicense\Dashboard;

use function TstLicense\Admin\{e, take_flashes};

/** Renders src/Dashboard/views/<name>.php inside the dashboard layout. */
final class View {
	public static function render( string $template, array $vars = array(), bool $layout = true ): string {
		$file    = __DIR__ . '/views/' . basename( $template ) . '.php';
		$content = ( static function () use ( $file, $vars ): string {
			extract( $vars, EXTR_SKIP );
			ob_start();
			require $file;
			return (string) ob_get_clean();
		} )();
		if ( ! $layout ) {
			return $content;
		}
		return ( static function () use ( $content, $vars ): string {
			extract( $vars, EXTR_SKIP );
			$flashes = take_flashes();
			ob_start();
			require __DIR__ . '/views/layout.php';
			return (string) ob_get_clean();
		} )();
	}

	public static function render_error( string $message ): string {
		return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>TST MCP</title>'
			. '<link rel="stylesheet" href="assets/admin.css?v=2"></head><body class="auth"><main class="auth-card"><div class="brand brand-lg"><img src="assets/logo.png" alt="TST MCP" class="logo logo-lg"></div>'
			. '<p class="alert alert-error">' . e( $message ) . '</p><p><a href="index.php">Back to the dashboard</a></p></main></body></html>';
	}
}
