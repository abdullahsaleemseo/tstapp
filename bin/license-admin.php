<?php
/**
 * License administration from the command line (Hostinger: SSH access).
 *
 *   php bin/license-admin.php create --plan=standard --email=a@b.com [--name="Ali"] [--expiry=2027-12-31] [--limit=N] [--status=active]
 *   php bin/license-admin.php show TST-XXXX-XXXX-XXXX
 *   php bin/license-admin.php list [--status=active]
 *   php bin/license-admin.php status TST-XXXX-XXXX-XXXX active|suspended|pending|expired|cancelled
 *   php bin/license-admin.php expiry TST-XXXX-XXXX-XXXX 2027-12-31|never
 *   php bin/license-admin.php plan   TST-XXXX-XXXX-XXXX basic|standard|premium|custom [--limit=N]
 *   php bin/license-admin.php remove-site TST-XXXX-XXXX-XXXX example.com
 *   php bin/license-admin.php payment-add TST-XXXX-XXXX-XXXX --method=bank [--note="TRX 123"]
 *   php bin/license-admin.php payment-approve PAYMENT_ID     (also sets the license to active)
 *   php bin/license-admin.php payment-reject  PAYMENT_ID
 *
 * New licenses start as 'pending' unless --status=active is given.
 */
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}
require dirname( __DIR__ ) . '/src/bootstrap.php';

use TstLicense\Db;
use TstLicense\Domain;
use TstLicense\LicenseKey;

[ $cmd, $args, $opts ] = parse_args( array_slice( $argv, 1 ) );
$pdo = Db::pdo();

try {
	switch ( $cmd ) {
		case 'create':
			$plan  = (string) ( $opts['plan'] ?? '' );
			$limit = LicenseKey::site_limit( $plan, isset( $opts['limit'] ) ? (int) $opts['limit'] : null );
			$email = (string) ( $opts['email'] ?? '' );
			if ( false === filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
				fail( '--email is required and must be a valid address.' );
			}
			$status = (string) ( $opts['status'] ?? 'pending' );
			check_status( $status );
			$expiry = parse_expiry( $opts['expiry'] ?? 'never' );
			for ( $try = 0; ; $try++ ) {
				$key = LicenseKey::generate();
				try {
					$pdo->prepare(
						'INSERT INTO licenses (license_key, plan, site_limit, expiry_date, status, customer_name, customer_email, created_at)
						 VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())'
					)->execute( array( $key, $plan, $limit, $expiry, $status, (string) ( $opts['name'] ?? '' ), $email ) );
					break;
				} catch ( PDOException $e ) {
					if ( '23000' !== $e->getCode() || $try >= 5 ) {
						throw $e; // 23000 = duplicate key: try another one.
					}
				}
			}
			show( $pdo, $key );
			break;

		case 'show':
			show( $pdo, key_arg( $args ) );
			break;

		case 'list':
			$sql    = 'SELECT l.license_key, l.plan, l.site_limit, l.status, l.expiry_date, l.customer_email,
			                  (SELECT COUNT(*) FROM activations a WHERE a.license_id = l.id AND a.is_dev = 0) AS used
			           FROM licenses l';
			$params = array();
			if ( isset( $opts['status'] ) ) {
				$sql     .= ' WHERE l.status = ?';
				$params[] = $opts['status'];
			}
			$stmt = $pdo->prepare( $sql . ' ORDER BY l.id DESC LIMIT 500' );
			$stmt->execute( $params );
			foreach ( $stmt as $r ) {
				printf( "%s  %-8s %3d/%-3d %-9s %-10s %s\n", $r['license_key'], $r['plan'], $r['used'], $r['site_limit'], $r['status'], $r['expiry_date'] ?? 'never', $r['customer_email'] );
			}
			break;

		case 'status':
			$key = key_arg( $args );
			check_status( $args[1] ?? '' );
			update( $pdo, $key, 'status = ?', array( $args[1] ) );
			show( $pdo, $key );
			break;

		case 'expiry':
			$key    = key_arg( $args );
			$expiry = parse_expiry( $args[1] ?? '' );
			update( $pdo, $key, 'expiry_date = ?', array( $expiry ) );
			// A renewed license that the cron marked expired becomes active again.
			if ( null === $expiry || $expiry >= gmdate( 'Y-m-d' ) ) {
				$pdo->prepare( "UPDATE licenses SET status = 'active' WHERE license_key = ? AND status = 'expired'" )->execute( array( $key ) );
			}
			show( $pdo, $key );
			break;

		case 'plan':
			$key  = key_arg( $args );
			$plan = (string) ( $args[1] ?? '' );
			update( $pdo, $key, 'plan = ?, site_limit = ?', array( $plan, LicenseKey::site_limit( $plan, isset( $opts['limit'] ) ? (int) $opts['limit'] : null ) ) );
			show( $pdo, $key );
			break;

		case 'remove-site':
			$key    = key_arg( $args );
			$domain = Domain::normalize( (string) ( $args[1] ?? '' ) ) ?? fail( 'Give a valid domain.' );
			$stmt   = $pdo->prepare( 'DELETE a FROM activations a JOIN licenses l ON l.id = a.license_id WHERE l.license_key = ? AND a.domain = ?' );
			$stmt->execute( array( $key, $domain ) );
			echo $stmt->rowCount() ? "Removed $domain.\n" : "$domain was not activated.\n";
			break;

		case 'payment-add':
			$license = license_row( $pdo, key_arg( $args ) );
			$method  = trim( (string) ( $opts['method'] ?? '' ) );
			if ( '' === $method || strlen( $method ) > 50 ) {
				fail( '--method is required (max 50 characters).' );
			}
			$pdo->prepare( 'INSERT INTO payments (license_id, method, proof_note, status, created_at) VALUES (?, ?, ?, \'pending\', UTC_TIMESTAMP())' )
				->execute( array( $license['id'], $method, $opts['note'] ?? null ) );
			echo 'Payment #' . $pdo->lastInsertId() . " recorded as pending.\n";
			break;

		case 'payment-approve':
		case 'payment-reject':
			$id = (int) ( $args[0] ?? 0 );
			$pdo->beginTransaction();
			$stmt = $pdo->prepare( 'SELECT * FROM payments WHERE id = ? FOR UPDATE' );
			$stmt->execute( array( $id ) );
			$payment = $stmt->fetch() ?: fail( "Payment #$id not found." );
			$new     = 'payment-approve' === $cmd ? 'approved' : 'rejected';
			$pdo->prepare( 'UPDATE payments SET status = ? WHERE id = ?' )->execute( array( $new, $id ) );
			if ( 'approved' === $new ) {
				$pdo->prepare( "UPDATE licenses SET status = 'active' WHERE id = ? AND status = 'pending'" )->execute( array( $payment['license_id'] ) );
			}
			$pdo->commit();
			echo "Payment #$id $new.\n";
			break;

		default:
			$doc = file_get_contents( __FILE__ );
			preg_match( '#/\*\*(.*?)\*/#s', (string) $doc, $m );
			echo preg_replace( '/^\s*\* ?/m', '', trim( $m[1] ?? '' ) ) . "\n";
			exit( '' === $cmd ? 0 : 1 );
	}
} catch ( InvalidArgumentException $e ) {
	fail( $e->getMessage() );
}

// --------------------------------------------------------------------------

function parse_args( array $argv ): array {
	$cmd  = (string) array_shift( $argv );
	$args = array();
	$opts = array();
	foreach ( $argv as $a ) {
		if ( preg_match( '/^--([a-z-]+)=(.*)$/s', $a, $m ) ) {
			$opts[ $m[1] ] = $m[2];
		} else {
			$args[] = $a;
		}
	}
	return array( $cmd, $args, $opts );
}

function fail( string $message ): never {
	fwrite( STDERR, $message . "\n" );
	exit( 1 );
}

function key_arg( array $args ): string {
	return LicenseKey::normalize( (string) ( $args[0] ?? '' ) ) ?? fail( 'Give a license key (TST-XXXX-XXXX-XXXX).' );
}

function check_status( string $status ): void {
	if ( ! in_array( $status, array( 'pending', 'active', 'suspended', 'expired', 'cancelled' ), true ) ) {
		fail( 'Status must be pending, active, suspended, expired or cancelled.' );
	}
}

function parse_expiry( string $value ): ?string {
	if ( 'never' === $value ) {
		return null;
	}
	$d = DateTimeImmutable::createFromFormat( '!Y-m-d', $value );
	if ( ! $d || $d->format( 'Y-m-d' ) !== $value ) {
		fail( 'Expiry must be YYYY-MM-DD or never.' );
	}
	return $value;
}

function license_row( PDO $pdo, string $key ): array {
	$stmt = $pdo->prepare( 'SELECT * FROM licenses WHERE license_key = ?' );
	$stmt->execute( array( $key ) );
	return $stmt->fetch() ?: fail( "License $key not found." );
}

function update( PDO $pdo, string $key, string $set, array $params ): void {
	license_row( $pdo, $key );
	$params[] = $key;
	$pdo->prepare( "UPDATE licenses SET $set WHERE license_key = ?" )->execute( $params );
}

function show( PDO $pdo, string $key ): void {
	$l = license_row( $pdo, $key );
	echo "License:  {$l['license_key']}\n";
	echo "Customer: {$l['customer_name']} <{$l['customer_email']}>\n";
	echo "Plan:     {$l['plan']} ({$l['site_limit']} sites)\n";
	echo "Status:   {$l['status']}\n";
	echo 'Expiry:   ' . ( $l['expiry_date'] ?? 'never' ) . "\n";
	echo "Created:  {$l['created_at']} UTC\n";
	$stmt = $pdo->prepare( 'SELECT domain, is_dev, activated_at, last_check_at FROM activations WHERE license_id = ? ORDER BY activated_at' );
	$stmt->execute( array( $l['id'] ) );
	$rows = $stmt->fetchAll();
	echo 'Sites:    ' . count( array_filter( $rows, static fn( $r ) => ! $r['is_dev'] ) ) . "/{$l['site_limit']} used\n";
	foreach ( $rows as $r ) {
		printf( "  - %s%s  activated %s, last check %s\n", $r['domain'], $r['is_dev'] ? ' (dev)' : '', $r['activated_at'], $r['last_check_at'] ?? '-' );
	}
	$stmt = $pdo->prepare( 'SELECT id, method, status, created_at FROM payments WHERE license_id = ? ORDER BY id' );
	$stmt->execute( array( $l['id'] ) );
	foreach ( $stmt as $p ) {
		echo "  payment #{$p['id']} {$p['method']} {$p['status']} {$p['created_at']}\n";
	}
}
