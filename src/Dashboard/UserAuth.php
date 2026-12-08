<?php
declare(strict_types=1);

namespace TstLicense\Dashboard;

use PDO;
use TstLicense\Admin\Auth;
use TstLicense\Admin\Csrf;

use function TstLicense\Admin\{admin_config, client_ip, flash, is_https};

/**
 * Dashboard sign-in for agency users (users table, email + password).
 * Same protections as the admin panel: lockout per IP and per email, equal
 * timing for unknown emails, strict session cookie limited to /dashboard/,
 * new session id at sign-in, idle and absolute timeouts.
 */
final class UserAuth {
	public static function start_session(): void {
		if ( PHP_SESSION_ACTIVE === session_status() ) {
			return;
		}
		$c = admin_config();
		ini_set( 'session.use_strict_mode', '1' );
		ini_set( 'session.use_only_cookies', '1' );
		ini_set( 'session.use_trans_sid', '0' );
		ini_set( 'session.cookie_httponly', '1' );
		ini_set( 'session.gc_maxlifetime', (string) max( (int) $c['idle_timeout'], 600 ) );
		$path = (string) $c['session_path'];
		if ( '' !== $path && ( is_dir( $path ) || @mkdir( $path, 0700, true ) ) && is_writable( $path ) ) {
			session_save_path( $path );
		}
		session_name( 'tst_app_dash' );
		session_set_cookie_params(
			array(
				'lifetime' => 0,
				'path'     => rtrim( str_replace( '\\', '/', dirname( (string) ( $_SERVER['SCRIPT_NAME'] ?? '/' ) ) ), '/' ) . '/',
				'secure'   => is_https(),
				'httponly' => true,
				'samesite' => 'Strict',
			)
		);
		session_start();
	}

	/** The signed-in user id, or 0. Ends expired sessions. */
	public static function user_id(): int {
		$id = (int) ( $_SESSION['user_id'] ?? 0 );
		if ( $id <= 0 ) {
			return 0;
		}
		$c   = admin_config();
		$now = time();
		if ( $now - (int) ( $_SESSION['last_seen'] ?? 0 ) > (int) $c['idle_timeout']
			|| $now - (int) ( $_SESSION['login_at'] ?? 0 ) > (int) $c['absolute_timeout']
			|| ! hash_equals( (string) ( $_SESSION['ua'] ?? '' ), hash( 'sha256', (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ) ) ) ) {
			self::logout();
			self::start_session();
			flash( 'info', 'Your session ended. Please sign in again.' );
			return 0;
		}
		$_SESSION['last_seen'] = $now;
		return $id;
	}

	/** Null on success (session started), else the message to show. */
	public static function attempt( PDO $pdo, string $email, string $password ): ?string {
		$c       = admin_config();
		$email   = strtolower( trim( $email ) );
		$ip_hash = hash( 'sha256', 'tst-dash|' . client_ip() );
		$window  = max( 1, (int) $c['lockout_minutes'] );
		if ( '' === $email || '' === $password || strlen( $email ) > 190 || strlen( $password ) > 200 ) {
			return 'Enter your email and password.';
		}
		$stmt = $pdo->prepare( 'SELECT (SELECT COUNT(*) FROM user_login_attempts WHERE ip_hash = ? AND attempted_at > UTC_TIMESTAMP() - INTERVAL ? MINUTE), (SELECT COUNT(*) FROM user_login_attempts WHERE email = ? AND attempted_at > UTC_TIMESTAMP() - INTERVAL ? MINUTE)' );
		$stmt->execute( array( $ip_hash, $window, $email, $window ) );
		[ $by_ip, $by_email ] = array_map( 'intval', $stmt->fetch( PDO::FETCH_NUM ) );
		if ( $by_ip >= (int) $c['max_attempts_ip'] || $by_email >= (int) $c['max_attempts_user'] ) {
			return "Too many failed sign-ins. Try again in $window minutes.";
		}
		$stmt = $pdo->prepare( 'SELECT id, password_hash FROM users WHERE email = ?' );
		$stmt->execute( array( $email ) );
		$user = $stmt->fetch();
		$hash = $user && is_string( $user['password_hash'] ) && '' !== $user['password_hash'] ? $user['password_hash'] : Auth::hash_password( bin2hex( random_bytes( 16 ) ) );
		if ( ! $user || ! password_verify( $password, $hash ) ) {
			$pdo->prepare( 'INSERT INTO user_login_attempts (ip_hash, email, attempted_at) VALUES (?, ?, UTC_TIMESTAMP())' )->execute( array( $ip_hash, $email ) );
			\TstLicense\log_error( 'dashboard: failed sign-in for "' . substr( $email, 0, 190 ) . '" from ' . client_ip() );
			return 'Wrong email or password.';
		}
		if ( password_needs_rehash( $hash, Auth::password_algo(), Auth::password_options() ) ) {
			$pdo->prepare( 'UPDATE users SET password_hash = ? WHERE id = ?' )->execute( array( Auth::hash_password( $password ), $user['id'] ) );
		}
		$pdo->prepare( 'UPDATE users SET last_login_at = UTC_TIMESTAMP() WHERE id = ?' )->execute( array( $user['id'] ) );
		$pdo->prepare( 'DELETE FROM user_login_attempts WHERE ip_hash = ? OR email = ?' )->execute( array( $ip_hash, $email ) );
		session_regenerate_id( true );
		$_SESSION = array(
			'user_id'   => (int) $user['id'],
			'login_at'  => time(),
			'last_seen' => time(),
			'ua'        => hash( 'sha256', (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ) ),
		);
		Csrf::rotate();
		return null;
	}

	public static function logout(): void {
		$_SESSION = array();
		if ( PHP_SESSION_ACTIVE === session_status() ) {
			$p = session_get_cookie_params();
			setcookie( session_name(), '', array( 'expires' => time() - 3600, 'path' => $p['path'], 'secure' => $p['secure'], 'httponly' => true, 'samesite' => 'Strict' ) );
			session_destroy();
		}
	}
}
