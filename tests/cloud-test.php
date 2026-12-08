<?php
/**
 * Cloud platform test: tenant isolation, domain binding, tokens and the read
 * tools, against a TEST database and the fake Google (no network).
 *
 *   TST_LICENSE_CONFIG=/path/to/test-config.php php tests/cloud-test.php
 *
 * Creates agencies named "cloudtest-..." and deletes them (and everything
 * under them) at the end. Never point it at the production database.
 */
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}
require dirname( __DIR__ ) . '/src/bootstrap.php';

use TstLicense\Cloud\{CloudException, DataService, LicenseVerifier, Principal, Properties, Tenancy};
use TstLicense\Db;
use TstLicense\Google\{FakeTransport, GoogleClient, ServiceAccount, Transport};
use TstLicense\Signer;

use function TstLicense\config;

$pdo  = Db::pdo();
$pass = 0;
$fail = 0;
function check( bool $ok, string $label ): void {
	global $pass, $fail;
	$ok ? $pass++ : $fail++;
	echo ( $ok ? '  ok   ' : '  FAIL ' ) . $label . "\n";
}
/** Runs $fn and returns the CloudException code, or 'none'. */
function refused( callable $fn ): string {
	try {
		$fn();
		return 'none';
	} catch ( CloudException $e ) {
		return $e->errorCode;
	}
}
function cleanup( PDO $pdo ): void {
	$ids = $pdo->query( "SELECT id FROM accounts WHERE type = 'agency' AND name LIKE 'cloudtest-%'" )->fetchAll( PDO::FETCH_COLUMN );
	foreach ( $ids as $id ) {
		$pdo->prepare( 'DELETE FROM cloud_audit WHERE agency_id = ?' )->execute( array( $id ) );
		$pdo->prepare( "DELETE FROM accounts WHERE parent_id = ? AND type = 'client'" )->execute( array( $id ) );
		$pdo->prepare( 'DELETE FROM accounts WHERE id = ?' )->execute( array( $id ) );
	}
	$pdo->exec( "DELETE FROM users WHERE email LIKE '%@cloudtest.test'" );
	$pdo->exec( 'DELETE FROM google_cache' );
}
cleanup( $pdo );
$taken = $pdo->query( "SELECT domain FROM sites WHERE domain IN ('example-shop.com', 'rival-agency.com', 'second-client.com')" )->fetchAll( PDO::FETCH_COLUMN );
if ( array() !== $taken ) {
	fwrite( STDERR, 'The test needs these domains free in the TEST database: ' . implode( ', ', $taken ) . " (remove the demo-seed data first).\n" );
	exit( 1 );
}

// Fake Google with a throwaway service-account key.
$tmp = sys_get_temp_dir() . '/tst-cloudtest-' . bin2hex( random_bytes( 4 ) );
mkdir( $tmp, 0700 );
$k = openssl_pkey_new( array( 'private_key_bits' => 2048 ) );
openssl_pkey_export( $k, $pem );
file_put_contents( "$tmp/sa.json", json_encode( array( 'type' => 'service_account', 'private_key' => $pem, 'client_email' => 'tst-reader@test.iam.gserviceaccount.com' ) ) );
$fake   = new FakeTransport();
$google = new GoogleClient( new ServiceAccount( "$tmp/sa.json", $fake, $tmp ), $fake );

// Fake LIVE license server: signs with this server's test key. Active licenses:
$signer   = Signer::from_config();
$pub      = trim( (string) file_get_contents( config()['signing']['public_key_path'] ) );
$licensed = array( 'example-shop.com' => 'TST-AAAA-BBBB-CCCC', 'rival-agency.com' => 'TST-DDDD-EEEE-FFFF' );
$live     = new class( $signer, $licensed ) implements Transport {
	public function __construct( private Signer $s, private array $licensed ) {}
	public function request( string $method, string $url, array $headers = array(), ?string $body = null ): array {
		$in = json_decode( (string) $body, true );
		$ok = ( $this->licensed[ $in['domain'] ] ?? null ) === $in['license_key'];
		$p  = array( 'ok' => $ok, 'code' => $ok ? 'valid' : 'not_activated', 'message' => '', 'action' => 'validate', 'license_key_hash' => hash( 'sha256', strtoupper( trim( $in['license_key'] ) ) ), 'domain' => $in['domain'], 'nonce' => $in['nonce'], 'issued_at' => time() );
		return array( 'status' => $ok ? 200 : 403, 'body' => json_encode( $p + array( 'signature' => $this->s->sign( $p ) ) ) );
	}
};
$verifier = new LicenseVerifier( 'https://live.invalid/license', $pub, $live );

$t     = new Tenancy( $pdo );
$props = new Properties( $pdo, $t, $google );
$data  = new DataService( $pdo, $t, $google );

echo "Accounts\n";
[ $agA, $ownerA ] = $t->create_agency( 'cloudtest-Agency A', 'owner-a@cloudtest.test', 'x' );
[ $agB, $ownerB ] = $t->create_agency( 'cloudtest-Agency B', 'owner-b@cloudtest.test', 'x' );
$A      = Principal::for_user( $pdo, $ownerA );
$B      = Principal::for_user( $pdo, $ownerB );
$shop   = $t->create_client( $A, 'Example Shop' );
$other  = $t->create_client( $A, 'Second client of A' );
$rival  = $t->create_client( $B, 'Rival client' );
$A      = Principal::for_user( $pdo, $ownerA ); // re-read client list
$B      = Principal::for_user( $pdo, $ownerB );
check( $A->client_ids === array( $shop, $other ) || $A->client_ids === array( $other, $shop ), 'agency A owner sees its two clients' );
check( ! $A->can_read( $rival ) && ! $B->can_read( $shop ), 'agencies cannot read each other\'s clients' );
check( 'email_taken' === refused( fn() => $t->create_agency( 'cloudtest-dup', 'owner-a@cloudtest.test', 'x' ) ), 'duplicate email refused' );

echo "Sites + license verification\n";
$siteA  = $t->add_site( $A, $shop, 'https://www.Example-Shop.com/', 'tst-aaaa-bbbb-cccc' );
$siteA2 = $t->add_site( $A, $other, 'second-client.com', 'TST-GGGG-HHHH-JJJJ' );
$siteB  = $t->add_site( $B, $rival, 'rival-agency.com', 'TST-DDDD-EEEE-FFFF' );
check( 'example-shop.com' === $t->site( $A, $siteA )['domain'], 'domain normalised (scheme, www, case, path)' );
check( 'client_not_found' === refused( fn() => $t->add_site( $A, $rival, 'x-one.com', 'TST-AAAA-BBBB-CCCC' ) ), 'cannot add a site to another agency\'s client' );
check( 'site_taken' === refused( fn() => $t->add_site( $B, $rival, 'example-shop.com', 'TST-AAAA-BBBB-CCCC' ) ), 'a domain can be registered once' );
check( 'site_not_found' === refused( fn() => $t->site( $A, $siteB ) ) && 'site_not_found' === refused( fn() => $t->site( $A, 'rival-agency.com' ) ), 'other agency\'s site is "not found" by id and by domain' );
check( 'site_unverified' === refused( fn() => $props->bind( $A, $siteA, 'gsc', 'sc-domain:example-shop.com' ) ), 'unverified site cannot bind Google properties' );
check( 'verify_failed' === refused( fn() => $t->verify_site( $A, $siteA2, $verifier ) ), 'site whose license is not active there fails verification' );
check( 'none' === refused( fn() => $t->verify_site( $A, $siteA, $verifier ) ) && null !== $t->site( $A, $siteA )['verified_at'], 'licensed site verifies with a signed live answer' );
$t->verify_site( $B, $siteB, $verifier );
$forged = new LicenseVerifier( 'https://live.invalid/license', base64_encode( random_bytes( 32 ) ), $live );
check( null !== $forged->problem( 'TST-AAAA-BBBB-CCCC', 'example-shop.com' ), 'answer signed by another key is rejected' );

echo "Property binding (domain-matched, server-side candidates)\n";
$det = $props->detect( $A, $siteA );
check( array( 'sc-domain:example-shop.com' ) === array_column( $det['gsc'], 'ref' ) && array( 'properties/1001' ) === array_column( $det['ga4'], 'ref' ), 'detect shows only properties of the site\'s own domain' );
check( 'property_not_allowed' === refused( fn() => $props->bind( $A, $siteA, 'gsc', 'https://www.rival-agency.com/' ) ), 'binding another domain\'s GSC property refused' );
check( 'property_not_allowed' === refused( fn() => $props->bind( $A, $siteA, 'ga4', 'properties/2002' ) ), 'binding another domain\'s GA4 property refused' );
check( 'property_not_allowed' === refused( fn() => $props->bind( $A, $siteA, 'gsc', 'sc-domain:unclaimed.com' ) ), 'binding a property the SA sees but for another domain refused' );
$props->bind( $A, $siteA, 'gsc', 'sc-domain:example-shop.com' );
$props->bind( $A, $siteA, 'ga4', 'properties/1001' );
$props->bind( $B, $siteB, 'gsc', 'https://www.rival-agency.com/' );
$props->bind( $B, $siteB, 'ga4', 'properties/2002' );
check( 2 === count( $t->bound( $siteA ) ), 'site A has GSC + GA4 bound' );
check( 'property_taken' === refused( fn() => $props->bind( $A, $siteA, 'gsc', 'sc-domain:example-shop.com' ) ), 'same property cannot be bound twice' );
check( 'site_not_found' === refused( fn() => $props->bind( $A, $siteB, 'gsc', 'https://www.rival-agency.com/' ) ), 'cannot bind on another agency\'s site' );

echo "Reads are scoped to the caller\n";
$r = $data->gsc_performance( $A, array( 'site' => 'example-shop.com', 'dimensions' => array( 'query' ), 'row_limit' => 3 ) );
check( 'sc-domain:example-shop.com' === $r['property'] && str_contains( $r['rows'][0]['query'], 'example-shop.com' ), 'GSC performance returns the caller\'s own property data' );
check( 'property_not_allowed' === refused( fn() => $data->gsc_performance( $A, array( 'site' => 'example-shop.com', 'property' => 'https://www.rival-agency.com/' ) ) ), 'AI-supplied property of another tenant is refused' );
check( 'site_not_found' === refused( fn() => $data->gsc_performance( $A, array( 'site' => 'rival-agency.com' ) ) ), 'reading another tenant\'s site is refused' );
check( 'site_not_found' === refused( fn() => $data->ga4_report( $A, array( 'site' => $siteB ) ) ), 'reading another tenant\'s site by id is refused' );
check( 'not_connected' === refused( fn() => $data->gsc_performance( $A, array( 'site' => 'second-client.com' ) ) ), 'site without a connected property gives not_connected' );
$g = $data->ga4_report( $A, array( 'site' => 'example-shop.com', 'metrics' => 'sessions,totalUsers', 'dimensions' => array( 'date' ) ) );
check( 'properties/1001' === $g['property'] && 100 === $g['rows'][0]['sessions'], 'GA4 report returns the caller\'s own property data' );
check( 'url_not_on_site' === refused( fn() => $data->url_inspect( $A, array( 'site' => 'example-shop.com', 'url' => 'https://rival-agency.com/x' ) ) ), 'URL inspection of another domain refused' );
check( 'PASS' === $data->url_inspect( $A, array( 'site' => 'example-shop.com', 'url' => 'https://example-shop.com/page-1' ) )['index']['verdict'], 'URL inspection of own URL works' );
check( 'invalid_dimension' === refused( fn() => $data->gsc_performance( $A, array( 'site' => 'example-shop.com', 'dimensions' => array( 'drop table' ) ) ) ), 'unknown GSC dimension refused' );
check( 'invalid_dates' === refused( fn() => $data->gsc_performance( $A, array( 'site' => 'example-shop.com', 'start_date' => '2001-01-01', 'end_date' => '2001-02-01' ) ) ), 'dates outside 16 months refused' );
$calls = count( $fake->calls );
$data->gsc_performance( $A, array( 'site' => 'example-shop.com', 'dimensions' => array( 'query' ), 'row_limit' => 3 ) );
check( count( $fake->calls ) === $calls, 'repeat query is served from the cache (no Google call)' );
$audits = (int) $pdo->query( "SELECT COUNT(*) FROM cloud_audit WHERE agency_id = $agA AND action LIKE 'read.%'" )->fetchColumn();
check( $audits >= 5, 'reads and refusals are audited' );

echo "Roles and tokens\n";
$pdo->prepare( "INSERT INTO users (email, role, account_id) VALUES ('staff@cloudtest.test', 'agency_staff', ?)" )->execute( array( $agA ) );
$staffId = (int) $pdo->lastInsertId();
$S       = Principal::for_user( $pdo, $staffId );
check( array() === $S->client_ids && 'site_not_found' === refused( fn() => $data->gsc_performance( $S, array( 'site' => 'example-shop.com' ) ) ), 'staff with no assigned clients sees nothing' );
$pdo->prepare( 'INSERT INTO user_client_access (user_id, client_id) VALUES (?, ?)' )->execute( array( $staffId, $shop ) );
$S = Principal::for_user( $pdo, $staffId );
check( array( $shop ) === $S->client_ids && 'forbidden' === refused( fn() => $t->create_client( $S, 'x' ) ), 'staff reads assigned client but cannot manage' );
$pdo->prepare( "INSERT INTO users (email, role, account_id) VALUES ('viewer@cloudtest.test', 'client_viewer', ?)" )->execute( array( $shop ) );
$V = Principal::for_user( $pdo, (int) $pdo->lastInsertId() );
check( array( $shop ) === $V->client_ids && 'forbidden' === refused( fn() => $props->unbind( $V, $siteA, 1 ) ), 'client viewer reads own client only, read-only' );

$raw = Principal::create_token( $pdo, $shop, 'Claude', $ownerA );
$T   = Principal::for_token( $pdo, $raw );
check( null !== $T && array( $shop ) === $T->client_ids, 'client token resolves to that client only' );
check( 'site_not_found' === refused( fn() => $data->gsc_performance( $T, array( 'site' => 'second-client.com' ) ) ), 'client token cannot read a sibling client of the same agency' );
check( 'example-shop.com' === $data->gsc_performance( $T, array() )['site'], 'client token with one site needs no site argument' );
check( 'forbidden' === refused( fn() => $t->create_client( $T, 'x' ) ), 'tokens are read-only' );
$AT = Principal::for_token( $pdo, Principal::create_token( $pdo, $agA, 'Agency key', $ownerA ) );
check( 2 === count( $AT->client_ids ), 'agency token covers all the agency\'s clients' );
$pdo->prepare( 'UPDATE api_tokens SET revoked_at = UTC_TIMESTAMP() WHERE token_hash = ?' )->execute( array( hash( 'sha256', $raw ) ) );
check( null === Principal::for_token( $pdo, $raw ), 'revoked token is refused' );
check( null === Principal::for_token( $pdo, 'tstc_' . str_repeat( 'A', 40 ) ) && null === Principal::for_token( $pdo, 'garbage' ), 'unknown / malformed token is refused' );

cleanup( $pdo );
array_map( 'unlink', glob( "$tmp/*" ) ?: array() );
rmdir( $tmp );
echo "\n$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
