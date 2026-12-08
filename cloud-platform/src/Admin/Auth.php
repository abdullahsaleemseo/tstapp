<?php
declare(strict_types=1);

namespace TstLicense\Admin;

use PDO;

/**
 * Admin session and login with brute-force lockout.
 *
 * - Passwords: password_hash() with Argon2id when PHP has it, else bcrypt cost 12;
 *   rehashed on login when the algorithm or cost changes.
 * - Lockout: after max_attempts_ip failures from one IP, or max_attempts_user
 *   failures for one username, within lockout_minutes, logins are refused
 *   (even with the right password) until the window passes.
 * - Unknown usernames cost the same password_verify() time as real ones.
 * - Session: strict mode, HttpOnly + Secure + SameSite=Strict cookie scoped to
 *   the admin folder, new id on login, idle and absolute timeouts.
 */
final class Auth {
	public static function password_algo(): string|int|null {
		return defined( 'PASSWORD_ARGON2ID' ) ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
	}

	public static function password_options(): array {
		return defined( 'PASSWORD_ARGON2ID' ) ? array() : array( 'cost' => 12 );
	}

	public static function hash_password( string $password ): string {
		return password_hash( $password, self::password_algo(), self::password_options() );
	}

	/** Returns a reason when the password is too weak, else null. */
	public static function password_problem( string $password, string $username = '' ): ?string {
		if ( strlen( $password ) < 12 ) {
			return 'Use at least 12 characters.';
		}
		if ( strlen( $password ) > 200 ) {
			return 'Use at most 200 characters.';
		}
		if ( '' !== $username && false !== stripos( $password, $username ) ) {
			return 'The password must not contain the username.';
		}
		$classes = (int) preg_match( '/[a-z]/', $password ) + (int) preg_match( '/[A-Z]/', $password ) + (int) preg_match( '/[0-9]/', $password ) + (int) preg_match( '/[^a-zA-Z0-9]/', $password );
		if ( $classes < 3 && strlen( $password ) < 20 ) {
			return 'Mix at least three of: lower case, upper case, digits, symbols (or use 20+ characters).';
		}
		return null;
	}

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
		ini_set( 'session.gc_probability', '1' );
		ini_set( 'session.gc_divisor', '100' );
		$path = (string) $c['session_path'];
		if ( '' !== $path && ( is_dir( $path ) || @mkdir( $path, 0700, true ) ) && is_writable( $path ) ) {
			session_save_path( $path );
		}
		session_name( (string) $c['session_name'] );
		$cookie_path = rtrim( str_replace( '\\', '/', dirname( (string) ( $_SERVER['SCRIPT_NAME'] ?? '/' ) ) ), '/' ) . '/';
		session_set_cookie_params(
			array(
				'lifetime' => 0,
				'path'     => $cookie_path,
				'secure'   => is_https(),
				'httponly' => true,
				'samesite' => 'Strict',
			)
		);
		session_start();
	}

	/** The logged-in admin row, or null. Ends expired sessions. */
	public static function user( PDO $pdo ): ?array {
		$id = (int) ( $_SESSION['admin_id'] ?? 0 );
		if ( $id <= 0 ) {
			return null;
		}
		$c   = admin_config();
		$now = time();
		if ( $now - (int) ( $_SESSION['last_seen'] ?? 0 ) > (int) $c['idle_timeout']
			|| $now - (int) ( $_SESSION['login_at'] ?? 0 ) > (int) $c['absolute_timeout']
			|| ! hash_equals( (string) ( $_SESSION['ua'] ?? '' ), self::ua_hash() ) ) {
			self::logout();
			self::start_session();
			flash( 'info', 'Your session ended. Please sign in again.' );
			return null;
		}
		$stmt = $pdo->prepare( 'SELECT id, username, last_login_at FROM admin_users WHERE id = ?' );
		$stmt->execute( array( $id ) );
		$user = $stmt->fetch();
		if ( ! $user ) {
			self::logout();
			return null;
		}
		$_SESSION['last_seen'] = $now;
		return $user;
	}

	/**
	 * Checks the credentials. Returns null on success (session started),
	 * or the error message to show.
	 */
	public static function attempt( PDO $pdo, string $username, string $password ): ?string {
		$c        = admin_config();
		$username = strtolower( trim( $username ) );
		$ip_hash  = hash( 'sha256', 'tst-admin|' . client_ip() );
		$window   = max( 1, (int) $c['lockout_minutes'] );

		if ( '' === $username || '' === $password || strlen( $username ) > 60 || strlen( $password ) > 200 ) {
			return 'Enter your username and password.';
		}

		$stmt = $pdo->prepare( 'SELECT COUNT(*) FROM admin_login_attempts WHERE ip_hash = ? AND attempted_at > UTC_TIMESTAMP() - INTERVAL ? MINUTE' );
		$stmt->execute( array( $ip_hash, $window ) );
		$by_ip = (int) $stmt->fetchColumn();
		$stmt  = $pdo->prepare( 'SELECT COUNT(*) FROM admin_login_attempts WHERE username = ? AND attempted_at > UTC_TIMESTAMP() - INTERVAL ? MINUTE' );
		$stmt->execute( array( $username, $window ) );
		$by_user = (int) $stmt->fetchColumn();
		if ( $by_ip >= (int) $c['max_attempts_ip'] || $by_user >= (int) $c['max_attempts_user'] ) {
			return "Too many failed sign-ins. Try again in $window minutes.";
		}

		$stmt = $pdo->prepare( 'SELECT id, password_hash FROM admin_users WHERE username = ?' );
		$stmt->execute( array( $username ) );
		$user = $stmt->fetch();
		// Unknown user: verify against a throwaway hash so the timing matches.
		$hash = $user ? (string) $user['password_hash'] : self::hash_password( bin2hex( random_bytes( 16 ) ) );
		$ok   = password_verify( $password, $hash ) && false !== $user;

		if ( ! $ok ) {
			$pdo->prepare( 'INSERT INTO admin_login_attempts (ip_hash, username, attempted_at) VALUES (?, ?, UTC_TIMESTAMP())' )->execute( array( $ip_hash, $username ) );
			\TstLicense\log_error( 'admin: failed sign-in for "' . substr( $username, 0, 60 ) . '" from ' . client_ip() );
			$left = (int) $c['max_attempts_ip'] - $by_ip - 1;
			return $left > 0 ? 'Wrong username or password.' : "Wrong username or password. Sign-in is now locked for $window minutes.";
		}

		if ( password_needs_rehash( $hash, self::password_algo(), self::password_options() ) ) {
			$pdo->prepare( 'UPDATE admin_users SET password_hash = ? WHERE id = ?' )->execute( array( self::hash_password( $password ), $user['id'] ) );
		}
		$pdo->prepare( 'UPDATE admin_users SET last_login_at = UTC_TIMESTAMP() WHERE id = ?' )->execute( array( $user['id'] ) );
		$pdo->prepare( 'DELETE FROM admin_login_attempts WHERE ip_hash = ? OR username = ?' )->execute( array( $ip_hash, $username ) );

		session_regenerate_id( true );
		$_SESSION = array(
			'admin_id'  => (int) $user['id'],
			'login_at'  => time(),
			'last_seen' => time(),
			'ua'        => self::ua_hash(),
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

	private static function ua_hash(): string {
		return hash( 'sha256', (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ) );
	}
}
