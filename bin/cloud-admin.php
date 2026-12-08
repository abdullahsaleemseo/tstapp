<?php
/**
 * Cloud platform accounts, run by Tricky Soft Tech staff over SSH.
 *
 *   php bin/cloud-admin.php create-agency "Agency Name" owner@agency.com   (asks for the owner's password)
 *   php bin/cloud-admin.php password owner@agency.com                      (set a new password)
 *   php bin/cloud-admin.php list                                           (agencies, clients, sites)
 *   php bin/cloud-admin.php token <account_id> "Token name"                (API/MCP token, printed once)
 *   php bin/cloud-admin.php verify-site example.com                        (manual override: mark verified)
 *   php bin/cloud-admin.php sa-email                                       (service account email to share)
 *   php bin/cloud-admin.php demo-seed demo@demo.test                       (ONLY with google.transport = 'fake')
 */
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}
require dirname( __DIR__ ) . '/src/bootstrap.php';
require dirname( __DIR__ ) . '/src/Admin/helpers.php';

use TstLicense\Admin\Auth;
use TstLicense\Cloud\{Audit, CloudException, Principal, Properties, Tenancy};
use TstLicense\Db;
use TstLicense\Google\GoogleClient;

use function TstLicense\config;

function out_fail( string $m ): never {
	fwrite( STDERR, $m . "\n" );
	exit( 1 );
}

function ask_password( string $email ): string {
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
	if ( null !== ( $problem = Auth::password_problem( $pass, strtok( $email, '@' ) ?: '' ) ) ) {
		out_fail( $problem );
	}
	if ( $read( 'Repeat password: ' ) !== $pass ) {
		out_fail( 'The passwords do not match.' );
	}
	return $pass;
}

$pdo = Db::pdo();
$t   = new Tenancy( $pdo );
$cmd = $argv[1] ?? '';

try {
	switch ( $cmd ) {
		case 'create-agency':
			$name  = (string) ( $argv[2] ?? '' );
			$email = Tenancy::email( (string) ( $argv[3] ?? '' ) );
			[ $agency, $user ] = $t->create_agency( $name, $email, Auth::hash_password( ask_password( $email ) ) );
			echo "Agency #$agency created. Owner $email can sign in at /dashboard/.\n";
			break;

		case 'password':
			$email = Tenancy::email( (string) ( $argv[2] ?? '' ) );
			$stmt  = $pdo->prepare( 'UPDATE users SET password_hash = ? WHERE email = ?' );
			$stmt->execute( array( Auth::hash_password( ask_password( $email ) ), $email ) );
			echo $stmt->rowCount() ? "Password changed.\n" : "No such user.\n";
			break;

		case 'list':
			foreach ( $pdo->query( "SELECT id, name FROM accounts WHERE type = 'agency' ORDER BY id" ) as $a ) {
				echo "#{$a['id']} {$a['name']}\n";
				$u = $pdo->prepare( 'SELECT email, role FROM users WHERE account_id = ?' );
				$u->execute( array( $a['id'] ) );
				foreach ( $u as $row ) {
					echo "    user {$row['email']} ({$row['role']})\n";
				}
				$c = $pdo->prepare( "SELECT id, name FROM accounts WHERE parent_id = ? AND type = 'client' ORDER BY name" );
				$c->execute( array( $a['id'] ) );
				foreach ( $c as $client ) {
					echo "    client #{$client['id']} {$client['name']}\n";
					$s = $pdo->prepare( 'SELECT domain, verified_at FROM sites WHERE client_id = ?' );
					$s->execute( array( $client['id'] ) );
					foreach ( $s as $site ) {
						echo "        site {$site['domain']} " . ( $site['verified_at'] ? 'verified' : 'NOT verified' ) . "\n";
					}
				}
			}
			break;

		case 'token':
			$account = (int) ( $argv[2] ?? 0 );
			$stmt    = $pdo->prepare( 'SELECT id FROM accounts WHERE id = ?' );
			$stmt->execute( array( $account ) );
			if ( ! $stmt->fetchColumn() ) {
				out_fail( 'No such account id (see: list).' );
			}
			echo Principal::create_token( $pdo, $account, (string) ( $argv[3] ?? 'CLI token' ), null ) . "\n";
			fwrite( STDERR, "Shown once. Use it as: Authorization: Bearer <token>\n" );
			break;

		case 'verify-site':
			$stmt = $pdo->prepare( 'UPDATE sites SET verified_at = UTC_TIMESTAMP() WHERE domain = ?' );
			$stmt->execute( array( (string) \TstLicense\Domain::normalize( (string) ( $argv[2] ?? '' ) ) ) );
			echo $stmt->rowCount() ? "Marked verified.\n" : "No such site.\n";
			Audit::log( $pdo, null, 'site.verify_manual', null, null, (string) ( $argv[2] ?? '' ) );
			break;

		case 'sa-email':
			echo GoogleClient::from_config()->email() . "\n";
			break;

		case 'demo-seed':
			if ( 'fake' !== ( config()['google']['transport'] ?? '' ) ) {
				out_fail( 'demo-seed only runs with google.transport = fake (local tests).' );
			}
			$email = Tenancy::email( (string) ( $argv[2] ?? 'demo@demo.test' ) );
			[ $agency, $user ] = $t->create_agency( 'Demo Agency', $email, Auth::hash_password( ask_password( $email ) ) );
			$p      = Principal::for_user( $pdo, $user );
			$client = $t->create_client( $p, 'Example Shop' );
			$p      = Principal::for_user( $pdo, $user );
			$site   = $t->add_site( $p, $client, 'example-shop.com', 'TST-AAAA-BBBB-CCCC' );
			$pdo->prepare( 'UPDATE sites SET verified_at = UTC_TIMESTAMP() WHERE id = ?' )->execute( array( $site ) );
			$props = new Properties( $pdo, $t, GoogleClient::from_config() );
			$props->bind( $p, $site, 'gsc', 'sc-domain:example-shop.com' );
			$props->bind( $p, $site, 'ga4', 'properties/1001' );
			echo "Demo agency #$agency, client #$client, site example-shop.com (verified, GSC + GA4 bound).\n";
			echo 'Token: ' . Principal::create_token( $pdo, $client, 'Demo', $user ) . "\n";
			break;

		default:
			fwrite( STDERR, "Commands: create-agency, password, list, token, verify-site, sa-email, demo-seed (see the top of this file).\n" );
			exit( 1 );
	}
} catch ( CloudException $e ) {
	out_fail( $e->getMessage() );
}
