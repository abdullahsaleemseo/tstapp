<?php
declare(strict_types=1);

namespace TstLicense\Admin;

/**
 * Per-session CSRF token, required on every POST, plus an Origin/Referer
 * same-host check as a second line of defence.
 */
final class Csrf {
	public static function token(): string {
		if ( empty( $_SESSION['csrf'] ) || ! is_string( $_SESSION['csrf'] ) ) {
			$_SESSION['csrf'] = bin2hex( random_bytes( 32 ) );
		}
		return $_SESSION['csrf'];
	}

	/** New token (after login). */
	public static function rotate(): void {
		$_SESSION['csrf'] = bin2hex( random_bytes( 32 ) );
	}

	public static function check(): bool {
		$sent = $_POST['csrf'] ?? '';
		if ( ! is_string( $sent ) || empty( $_SESSION['csrf'] ) || ! hash_equals( (string) $_SESSION['csrf'], $sent ) ) {
			return false;
		}
		$host   = strtolower( (string) ( $_SERVER['HTTP_HOST'] ?? '' ) );
		$source = (string) ( $_SERVER['HTTP_ORIGIN'] ?? $_SERVER['HTTP_REFERER'] ?? '' );
		if ( '' !== $source && 'null' !== $source ) {
			$src_host = strtolower( (string) parse_url( $source, PHP_URL_HOST ) );
			$src_port = parse_url( $source, PHP_URL_PORT );
			if ( null !== $src_port ) {
				$src_host .= ':' . $src_port;
			}
			if ( $src_host !== $host ) {
				return false;
			}
		}
		return true;
	}
}
