<?php
/**
 * Small helpers shared by the admin controllers and views.
 */
declare(strict_types=1);

namespace TstLicense\Admin;

use function TstLicense\config;

/** Admin settings merged over defaults (the 'admin' block of config.php is optional). */
function admin_config(): array {
	static $c = null;
	if ( null === $c ) {
		$c = array_merge(
			array(
				'session_name'      => 'tst_app_admin',
				'session_path'      => TST_LS_ROOT . '/sessions',
				'idle_timeout'      => 1800,
				'absolute_timeout'  => 43200,
				'max_attempts_ip'   => 5,
				'max_attempts_user' => 20,
				'lockout_minutes'   => 15,
				'upload_dir'        => TST_LS_ROOT . '/uploads',
				'max_upload_mb'     => 5,
				'expiring_days'     => 14,
			),
			(array) ( config()['admin'] ?? array() )
		);
	}
	return $c;
}

/** HTML-escapes any scalar. */
function e( mixed $value ): string {
	return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
}

/** Link to an admin page: url('license', ['id' => 5]) => index.php?p=license&id=5 */
function url( string $page, array $params = array() ): string {
	return 'index.php?' . http_build_query( array( 'p' => $page ) + $params );
}

function redirect( string $page, array $params = array() ): never {
	header( 'Location: ' . url( $page, $params ), true, 303 );
	exit;
}

function flash( string $type, string $message ): void {
	$_SESSION['flash'][] = array( 'type' => $type, 'message' => $message );
}

function take_flashes(): array {
	$f = $_SESSION['flash'] ?? array();
	unset( $_SESSION['flash'] );
	return $f;
}

function csrf_field(): string {
	return '<input type="hidden" name="csrf" value="' . e( Csrf::token() ) . '">';
}

function is_https(): bool {
	return ( ! empty( $_SERVER['HTTPS'] ) && 'off' !== strtolower( (string) $_SERVER['HTTPS'] ) )
		|| 443 === (int) ( $_SERVER['SERVER_PORT'] ?? 0 )
		|| 'https' === strtolower( (string) ( $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '' ) );
}

/** Same client-IP rule as the API (trusted_ip_header, else REMOTE_ADDR). */
function client_ip(): string {
	$header = config()['trusted_ip_header'] ?? null;
	if ( is_string( $header ) && ! empty( $_SERVER[ $header ] ) ) {
		$ip = trim( explode( ',', (string) $_SERVER[ $header ] )[0] );
		if ( false !== filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return $ip;
		}
	}
	return (string) ( $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0' );
}

/** $date (Y-m-d) plus $months calendar months, clamped to the month's last day (Jan 31 + 1 = Feb 28/29). */
function add_months( string $date, int $months ): string {
	$d     = new \DateTimeImmutable( $date );
	$total = (int) $d->format( 'Y' ) * 12 + (int) $d->format( 'n' ) - 1 + $months;
	$year  = intdiv( $total, 12 );
	$month = $total % 12 + 1;
	$last  = (int) ( new \DateTimeImmutable( sprintf( '%04d-%02d-01', $year, $month ) ) )->format( 't' );
	return sprintf( '%04d-%02d-%02d', $year, $month, min( (int) $d->format( 'j' ), $last ) );
}

function today(): string {
	return gmdate( 'Y-m-d' );
}

/** CSS class for a status badge. */
function status_class( string $status ): string {
	return 'badge badge-' . preg_replace( '/[^a-z]/', '', $status );
}
