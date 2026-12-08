<?php
/**
 * Admin accounts for the license admin panel.
 *
 *   php bin/admin-user.php create USERNAME      asks for the password (hidden), stores its hash
 *   php bin/admin-user.php password USERNAME    sets a new password
 *   php bin/admin-user.php delete USERNAME
 *   php bin/admin-user.php list
 *   php bin/admin-user.php unlock [USERNAME]    clears failed sign-ins (all, or one username)
 *   php bin/admin-user.php hash                 prints a hash only, for an INSERT in phpMyAdmin
 *                                               when the server has no SSH (run it on your computer)
 *
 * The password is never stored or printed, only its password_hash().
 */
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}
require dirname( __DIR__ ) . '/src/bootstrap.php';
require TST_LS_ROOT . '/src/Admin/helpers.php';

use TstLicense\Admin\Auth;
use TstLicense\Db;

$cmd  = $argv[1] ?? '';
$user = strtolower( trim( (string) ( $argv[2] ?? '' ) ) );

function out_fail( string $m ): never {
	fwrite( STDERR, $m . "\n" );
	exit( 1 );
}

function ask_password( string $username ): string {
	$read = static function ( string $prompt ): string {
		fwrite( STDOUT, $prompt );
		$tty = stream_isatty( STDIN ) && function_exists( 'shell_exec' );
		if ( $tty ) {
			shell_exec( 'stty -echo' );
		}
		$line = fgets( STDIN );
		if ( $tty ) {
			shell_exec( 'stty echo' );
			fwrite( STDOUT, "\n" );
		}
		return rtrim( (string) $line, "\r\n" );
	};
	$pass = $read( 'Password: ' );
	if ( null !== ( $problem = Auth::password_problem( $pass, $username ) ) ) {
		out_fail( $problem );
	}
	if ( $read( 'Repeat password: ' ) !== $pass ) {
		out_fail( 'The passwords do not match.' );
	}
	return $pass;
}

function check_username( string $u ): void {
	if ( 1 !== preg_match( '/^[a-z0-9._-]{3,60}$/', $u ) ) {
		out_fail( 'Username: 3-60 characters, a-z 0-9 . _ - only.' );
	}
}

switch ( $cmd ) {
	case 'hash':
		echo Auth::hash_password( ask_password( '' ) ) . "\n";
		echo "Insert it with: INSERT INTO admin_users (username, password_hash) VALUES ('yourname', '<hash above>');\n";
		break;

	case 'create':
		check_username( $user );
		$hash = Auth::hash_password( ask_password( $user ) );
		try {
			Db::pdo()->prepare( 'INSERT INTO admin_users (username, password_hash, created_at) VALUES (?, ?, UTC_TIMESTAMP())' )->execute( array( $user, $hash ) );
		} catch ( PDOException $e ) {
			out_fail( '23000' === $e->getCode() ? "Admin '$user' already exists (use: password $user)." : $e->getMessage() );
		}
		echo "Admin '$user' created.\n";
		break;

	case 'password':
		check_username( $user );
		$stmt = Db::pdo()->prepare( 'UPDATE admin_users SET password_hash = ? WHERE username = ?' );
		$stmt->execute( array( Auth::hash_password( ask_password( $user ) ), $user ) );
		echo $stmt->rowCount() ? "Password changed for '$user'.\n" : out_fail( "No admin '$user'." );
		break;

	case 'delete':
		$stmt = Db::pdo()->prepare( 'DELETE FROM admin_users WHERE username = ?' );
		$stmt->execute( array( $user ) );
		echo $stmt->rowCount() ? "Admin '$user' deleted.\n" : out_fail( "No admin '$user'." );
		break;

	case 'list':
		foreach ( Db::pdo()->query( 'SELECT username, created_at, last_login_at FROM admin_users ORDER BY id' ) as $r ) {
			printf( "%-30s created %s, last sign-in %s\n", $r['username'], $r['created_at'], $r['last_login_at'] ?? 'never' );
		}
		break;

	case 'unlock':
		$stmt = '' === $user ? Db::pdo()->prepare( 'DELETE FROM admin_login_attempts' ) : Db::pdo()->prepare( 'DELETE FROM admin_login_attempts WHERE username = ?' );
		$stmt->execute( '' === $user ? array() : array( $user ) );
		echo $stmt->rowCount() . " failed sign-in(s) cleared.\n";
		break;

	default:
		preg_match( '#/\*\*(.*?)\*/#s', (string) file_get_contents( __FILE__ ), $m );
		echo preg_replace( '/^\s*\* ?/m', '', trim( $m[1] ?? '' ) ) . "\n";
		exit( '' === $cmd ? 0 : 1 );
}
