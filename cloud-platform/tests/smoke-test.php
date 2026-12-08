<?php
/**
 * End-to-end test against a running server and a TEST database.
 *
 *   TST_LICENSE_CONFIG=/path/to/test-config.php php tests/smoke-test.php http://localhost:9090
 *
 * It creates licenses whose customer_email ends in @smoke.test, calls the API
 * over HTTP, verifies every signature with the public key, fires parallel
 * activations at a one-site license to prove only one wins, then deletes its rows.
 * Do not point it at the production database.
 */
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}
require dirname( __DIR__ ) . '/src/bootstrap.php';

use TstLicense\Db;
use TstLicense\LicenseKey;
use TstLicense\LicenseService;
use TstLicense\Signer;

use function TstLicense\config;

$base = rtrim( $argv[1] ?? 'http://localhost:9090', '/' );
$pub  = trim( (string) file_get_contents( config()['signing']['public_key_path'] ) );
$pdo  = Db::pdo();
$fail = 0;
$pass = 0;

function check( bool $cond, string $label ): void {
	global $fail, $pass;
	$cond ? $pass++ : $fail++;
	echo ( $cond ? '  ok   ' : '  FAIL ' ) . $label . "\n";
}

function make_license( PDO $pdo, string $plan, string $status = 'active', ?string $expiry = null, ?int $limit = null ): string {
	$key = LicenseKey::generate();
	$pdo->prepare( 'INSERT INTO licenses (license_key, plan, site_limit, expiry_date, status, customer_name, customer_email) VALUES (?,?,?,?,?,?,?)' )
		->execute( array( $key, $plan, LicenseKey::site_limit( $plan, $limit ), $expiry, $status, 'Smoke', 'x@smoke.test' ) );
	return $key;
}

/** POSTs JSON; returns [http status, body, verified payload|null]. */
function call( string $base, string $route, array $body, string $pub ): array {
	$body['nonce'] ??= bin2hex( random_bytes( 12 ) );
	$ch = curl_init( "$base/$route" );
	curl_setopt_array( $ch, array( CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode( $body ), CURLOPT_HTTPHEADER => array( 'Content-Type: application/json' ), CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '' ) );
	$raw    = (string) curl_exec( $ch );
	$status = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
	$json   = json_decode( $raw, true ) ?: array();
	$signed = isset( $json['signature'] ) ? Signer::verify( $json['signature'], $pub ) : null;
	if ( $signed && $signed['nonce'] !== $body['nonce'] ) {
		$signed = null;
	}
	return array( $status, $json, $signed );
}

try {
	echo "Plans and keys\n";
	check( 1 === preg_match( '/^TST-[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4}$/', LicenseKey::generate() ), 'key format TST-XXXX-XXXX-XXXX' );
	check( array( 1, 5, 25, 7 ) === array( LicenseKey::site_limit( 'basic' ), LicenseKey::site_limit( 'standard' ), LicenseKey::site_limit( 'premium' ), LicenseKey::site_limit( 'custom', 7 ) ), 'plan limits basic=1 standard=5 premium=25 custom=manual' );

	echo "Activate (basic, 1 site)\n";
	$k = make_license( $pdo, 'basic' );
	[ $s, $j, $p ] = call( $base, 'activate', array( 'license_key' => $k, 'domain' => 'https://www.Shop-One.com/wp-admin' ), $pub );
	check( 200 === $s && $p && true === $p['ok'] && 'activated' === $p['code'] && 'shop-one.com' === $p['domain'], 'first site activates, domain normalised to shop-one.com' );
	check( $p && hash( 'sha256', $k ) === $p['license_key_hash'] && 'activate' === $p['action'], 'signed payload binds key hash and action' );
	[ $s, $j, $p ] = call( $base, 'activate', array( 'license_key' => $k, 'domain' => 'shop-one.com' ), $pub );
	check( 200 === $s && $p && 'already_active' === $p['code'], 'same domain again is ok (already_active)' );
	[ $s, $j, $p ] = call( $base, 'activate', array( 'license_key' => $k, 'domain' => 'shop-two.com' ), $pub );
	check( 409 === $s && $p && false === $p['ok'] && 'limit_reached' === $p['code'] && 'limit reached (1/1)' === $p['message'], 'second domain refused: "limit reached (1/1)"' );
	foreach ( array( 'localhost', 'mysite.test', 'mysite.local', 'staging.shop-one.com', 'dev.shop-one.com', '127.0.0.1', '192.168.1.20' ) as $dev ) {
		[ $s, $j, $p ] = call( $base, 'activate', array( 'license_key' => $k, 'domain' => $dev ), $pub );
		check( 200 === $s && $p && $p['ok'] && true === $p['dev_site'] && 1 === $p['license']['sites_used'], "dev host $dev activates without a slot" );
	}

	echo "Validate / deactivate\n";
	[ $s, $j, $p ] = call( $base, 'validate', array( 'license_key' => $k, 'domain' => 'shop-one.com' ), $pub );
	check( 200 === $s && $p && 'valid' === $p['code'] && 'active' === $p['license']['status'], 'validate: valid, status returned' );
	[ $s, $j, $p ] = call( $base, 'validate', array( 'license_key' => $k, 'domain' => 'shop-two.com' ), $pub );
	check( 403 === $s && $p && 'not_activated' === $p['code'], 'validate on a site that is not activated: not_activated' );
	[ $s, $j, $p ] = call( $base, 'deactivate', array( 'license_key' => $k, 'domain' => 'shop-one.com' ), $pub );
	check( 200 === $s && $p && 'deactivated' === $p['code'] && 0 === $p['license']['sites_used'], 'deactivate frees the slot' );
	[ $s, $j, $p ] = call( $base, 'activate', array( 'license_key' => $k, 'domain' => 'shop-two.com' ), $pub );
	check( 200 === $s && $p && 'activated' === $p['code'], 'freed slot can be used by another site' );

	echo "License states\n";
	foreach ( array( 'pending', 'suspended' ) as $st ) {
		[ $s, $j, $p ] = call( $base, 'activate', array( 'license_key' => make_license( $pdo, 'standard', $st ), 'domain' => 'a.com' ), $pub );
		check( 403 === $s && $p && "license_$st" === $p['code'], "$st license refused" );
	}
	$ek = make_license( $pdo, 'standard', 'active', gmdate( 'Y-m-d', time() - 86400 ) );
	[ $s, $j, $p ] = call( $base, 'activate', array( 'license_key' => $ek, 'domain' => 'a.com' ), $pub );
	check( 403 === $s && $p && 'license_expired' === $p['code'], 'past expiry_date refused as expired' );
	$st = $pdo->query( "SELECT status FROM licenses WHERE license_key = '$ek'" )->fetchColumn();
	check( 'expired' === $st, 'expired status written to the database' );
	[ $s, $j, $p ] = call( $base, 'activate', array( 'license_key' => make_license( $pdo, 'basic', 'active', gmdate( 'Y-m-d' ) ), 'domain' => 'a.com' ), $pub );
	check( 200 === $s && $p && $p['ok'], 'license expiring today still works' );
	[ $s, $j, $p ] = call( $base, 'activate', array( 'license_key' => 'TST-AAAA-BBBB-CCCC', 'domain' => 'a.com' ), $pub );
	check( 404 === $s && $p && 'invalid_key' === $p['code'], 'unknown key: invalid_key (signed)' );
	[ $s, $j, $p ] = call( $base, 'activate', array( 'license_key' => $k, 'domain' => 'not a domain!' ), $pub );
	check( 400 === $s && $p && 'invalid_domain' === $p['code'], 'bad domain: invalid_domain' );

	echo "Signature\n";
	[ $s, $j, $p ] = call( $base, 'validate', array( 'license_key' => $k, 'domain' => 'shop-two.com' ), $pub );
	$tampered                       = $j['signature'];
	$data                           = json_decode( base64_decode( $tampered['payload'] ), true );
	$data['license']['site_limit'] = 999;
	$tampered['payload']           = base64_encode( json_encode( $data, JSON_UNESCAPED_SLASHES ) );
	check( null !== Signer::verify( $j['signature'], $pub ), 'genuine response verifies with public.key' );
	check( null === Signer::verify( $tampered, $pub ), 'tampered payload is rejected' );
	check( null === Signer::verify( $j['signature'], base64_encode( sodium_crypto_sign_publickey( sodium_crypto_sign_keypair() ) ) ), 'other public key is rejected' );

	echo "Race for the last slot\n";
	$rk = make_license( $pdo, 'custom', 'active', null, 3 );
	$mh = curl_multi_init();
	$hs = array();
	for ( $i = 0; $i < 20; $i++ ) {
		$ch = curl_init( "$base/activate" );
		curl_setopt_array( $ch, array( CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode( array( 'license_key' => $rk, 'domain' => "race$i.example.com" ) ), CURLOPT_HTTPHEADER => array( 'Content-Type: application/json' ), CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '' ) );
		curl_multi_add_handle( $mh, $ch );
		$hs[] = $ch;
	}
	do {
		curl_multi_exec( $mh, $running );
		curl_multi_select( $mh );
	} while ( $running > 0 );
	$codes = array_map( static fn( $h ) => curl_getinfo( $h, CURLINFO_HTTP_CODE ), $hs );
	$won   = count( array_filter( $codes, static fn( $c ) => 200 === $c ) );
	$count = (int) $pdo->query( "SELECT COUNT(*) FROM activations a JOIN licenses l ON l.id = a.license_id WHERE l.license_key = '$rk'" )->fetchColumn();
	check( 3 === $won && 3 === $count && 17 === count( array_filter( $codes, static fn( $c ) => 409 === $c ) ), "20 parallel activations on a 3-site license: $won won, $count stored" );

	echo "Stale cleanup\n";
	$pdo->exec( "UPDATE activations a JOIN licenses l ON l.id = a.license_id SET a.last_check_at = UTC_TIMESTAMP() - INTERVAL 31 DAY WHERE l.license_key = '$k' AND a.domain = 'shop-two.com'" );
	$res = ( new LicenseService( $pdo, config()['dev_domains'] ) )->cleanup( 30 );
	$left = (int) $pdo->query( "SELECT COUNT(*) FROM activations a JOIN licenses l ON l.id = a.license_id WHERE l.license_key = '$k' AND a.domain = 'shop-two.com'" )->fetchColumn();
	check( 0 === $left && $res['stale_activations_removed'] >= 1, 'site silent for 31 days loses its slot' );
	$kept = (int) $pdo->query( "SELECT COUNT(*) FROM activations a JOIN licenses l ON l.id = a.license_id WHERE l.license_key = '$k'" )->fetchColumn();
	check( $kept > 0, 'recently checked sites are kept' );
} finally {
	$pdo->exec( "DELETE FROM licenses WHERE customer_email = 'x@smoke.test'" );
}

echo "\n$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
