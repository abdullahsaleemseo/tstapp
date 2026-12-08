<?php
/**
 * End-to-end test of the admin panel against a running server and a TEST database.
 *
 *   TST_LICENSE_CONFIG=/path/test-config.php php tests/admin-test.php http://localhost:9090 USERNAME PASSWORD
 *
 * The admin user must exist (bin/admin-user.php create). Creates licenses for
 * @admin-test.example and deletes them at the end. Never run it on production.
 */
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}
require dirname( __DIR__ ) . '/src/bootstrap.php';
require TST_LS_ROOT . '/src/Admin/helpers.php';

use TstLicense\Db;
use TstLicense\Signer;

use function TstLicense\Admin\add_months;
use function TstLicense\Admin\today;
use function TstLicense\config;

[ , $base, $user, $pass ] = $argv + array( '', 'http://localhost:9090', '', '' );
$base  = rtrim( $base, '/' );
$admin = "$base/admin/index.php";
$pdo   = Db::pdo();
$pub   = trim( (string) file_get_contents( config()['signing']['public_key_path'] ) );
$jar   = tempnam( sys_get_temp_dir(), 'tstjar' );
$pass_n = 0;
$fail_n = 0;

function check( bool $c, string $label ): void {
	global $pass_n, $fail_n;
	$c ? $pass_n++ : $fail_n++;
	echo ( $c ? '  ok   ' : '  FAIL ' ) . $label . "\n";
}

/** @return array{0:int,1:string,2:array} status, body, headers */
function http( string $url, ?array $post = null, array $headers = array(), bool $multipart = false ): array {
	global $jar;
	$ch = curl_init( $url );
	$h  = array();
	curl_setopt_array( $ch, array( CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_PROXY => '', CURLOPT_HTTPHEADER => $headers,
		CURLOPT_HEADERFUNCTION => static function ( $c, $line ) use ( &$h ) { if ( str_contains( $line, ':' ) ) { [ $k, $v ] = explode( ':', $line, 2 ); $h[ strtolower( trim( $k ) ) ] = trim( $v ); } return strlen( $line ); } ) );
	if ( null !== $post ) {
		curl_setopt( $ch, CURLOPT_POST, true );
		curl_setopt( $ch, CURLOPT_POSTFIELDS, $multipart ? $post : http_build_query( $post ) );
	}
	$body = (string) curl_exec( $ch );
	return array( (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE ), $body, $h );
}

function csrf( string $html ): string {
	return preg_match( '/name="csrf" value="([a-f0-9]{64})"/', $html, $m ) ? $m[1] : '';
}

function page( string $p, array $q = array() ): string {
	global $admin;
	return $admin . '?' . http_build_query( array( 'p' => $p ) + $q );
}

function api( string $route, string $key, string $domain ): array {
	global $base, $pub;
	$ch = curl_init( "$base/$route" );
	curl_setopt_array( $ch, array( CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode( array( 'license_key' => $key, 'domain' => $domain ) ), CURLOPT_HTTPHEADER => array( 'Content-Type: application/json' ), CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '' ) );
	$j = json_decode( (string) curl_exec( $ch ), true );
	return Signer::verify( $j['signature'] ?? array(), $pub ) ?? array( 'code' => 'UNSIGNED' );
}

function png( string $path ): string {
	$img = imagecreatetruecolor( 40, 20 );
	imagefill( $img, 0, 0, imagecolorallocate( $img, 79, 70, 229 ) );
	imagepng( $img, $path );
	return $path;
}

function license_by_email( string $email ): array {
	global $pdo;
	$s = $pdo->prepare( 'SELECT * FROM licenses WHERE customer_email = ? ORDER BY id DESC LIMIT 1' );
	$s->execute( array( $email ) );
	return $s->fetch() ?: array();
}

$tmp = sys_get_temp_dir();
try {
	echo "Helpers\n";
	check( '2027-02-28' === add_months( '2027-01-31', 1 ) && '2029-02-28' === add_months( '2028-02-29', 12 ) && '2028-01-15' === add_months( '2027-12-15', 1 ), 'add_months clamps month ends and crosses years' );

	echo "Login\n";
	$pdo->exec( 'DELETE FROM admin_login_attempts' );
	[ $s, , $h ] = http( page( 'dashboard' ) );
	check( 303 === $s && str_contains( $h['location'] ?? '', 'p=login' ), 'dashboard without a session redirects to login' );
	[ $s, $body ] = http( page( 'login' ) );
	check( 200 === $s && str_contains( $body, 'TST' ) && str_contains( $body, 'License Admin' ), 'login page shows TST MCP branding' );
	$token = csrf( $body );
	[ $s ] = http( page( 'login' ), array( 'username' => $user, 'password' => $pass ) );
	check( 400 === $s, 'login without CSRF token is refused' );
	[ $s, $body ] = http( page( 'login' ), array( 'csrf' => $token, 'username' => $user, 'password' => 'wrong-password' ) );
	check( 401 === $s && str_contains( $body, 'Wrong username or password' ), 'wrong password: 401 and a generic message' );
	[ $s, $body ] = http( page( 'login' ), array( 'csrf' => $token, 'username' => 'nobody-here', 'password' => 'whatever' ) );
	check( 401 === $s && str_contains( $body, 'Wrong username or password' ), 'unknown user: same message' );
	for ( $i = 0; $i < 3; $i++ ) {
		[ $s, $body ] = http( page( 'login' ), array( 'csrf' => $token, 'username' => $user, 'password' => 'wrong' ) );
	}
	check( str_contains( $body, 'locked' ), '5th failure announces the lockout' );
	[ $s, $body ] = http( page( 'login' ), array( 'csrf' => $token, 'username' => $user, 'password' => $pass ) );
	check( 401 === $s && str_contains( $body, 'Too many failed sign-ins' ), 'locked: even the right password is refused' );
	$pdo->exec( 'DELETE FROM admin_login_attempts' );
	$old_cookie = file_get_contents( $jar );
	[ $s, , $h ] = http( page( 'login' ), array( 'csrf' => $token, 'username' => $user, 'password' => $pass ) );
	check( 303 === $s && str_contains( $h['location'] ?? '', 'p=dashboard' ), 'right password after unlock signs in' );
	preg_match( '/tst_app_admin\s+(\S+)$/m', $old_cookie, $a );
	preg_match( '/tst_app_admin\s+(\S+)$/m', (string) file_get_contents( $jar ), $b );
	check( ( $a[1] ?? 'x' ) !== ( $b[1] ?? 'x' ), 'session id changes at sign-in (no fixation)' );
	[ $s, $body ] = http( page( 'dashboard' ) );
	check( 200 === $s && str_contains( $body, 'Pending payments' ) && str_contains( $body, 'Active licenses' ) && str_contains( $body, 'Expiring in' ), 'dashboard shows pending payments, active and expiring' );
	$token = csrf( $body );

	echo "CSRF and validation\n";
	[ $s ] = http( page( 'create' ), array( 'name' => 'X', 'email' => 'x@admin-test.example', 'plan' => 'basic', 'expiry' => '1y' ) );
	check( 400 === $s && array() === license_by_email( 'x@admin-test.example' ), 'POST without token is refused and changes nothing' );
	[ $s ] = http( page( 'create' ), array( 'csrf' => $token, 'name' => 'X', 'email' => 'x@admin-test.example', 'plan' => 'basic', 'expiry' => '1y' ), array( 'Origin: https://evil.example' ) );
	check( 400 === $s && array() === license_by_email( 'x@admin-test.example' ), 'POST from another origin is refused' );
	[ $s, $body ] = http( page( 'create' ), array( 'csrf' => $token, 'name' => 'X', 'email' => 'x@admin-test.example', 'plan' => 'custom', 'site_limit' => '', 'expiry' => '1y' ) );
	check( str_contains( $body, 'Custom plan: enter a site limit' ) && array() === license_by_email( 'x@admin-test.example' ), 'custom plan without a site limit is rejected server-side' );
	[ $s, $body ] = http( page( 'create' ), array( 'csrf' => $token, 'name' => 'X', 'email' => 'not-an-email', 'plan' => 'basic', 'expiry' => '1y' ) );
	check( str_contains( $body, 'valid customer email' ), 'bad email rejected' );
	[ $s, $body ] = http( page( 'create' ), array( 'csrf' => $token, 'name' => 'X', 'email' => 'x@admin-test.example', 'plan' => 'basic', 'expiry' => 'custom', 'expiry_date' => '2020-01-01' ) );
	check( str_contains( $body, 'in the past' ), 'custom expiry in the past rejected' );
	file_put_contents( "$tmp/fake.png", '<?php echo 1; ?>' );
	[ $s, $body ] = http( page( 'create' ), array( 'csrf' => $token, 'name' => 'X', 'email' => 'x@admin-test.example', 'plan' => 'basic', 'expiry' => '1y', 'payment_method' => 'bank', 'proof' => new CURLFile( "$tmp/fake.png", 'image/png', 'fake.png' ) ), array(), true );
	check( str_contains( $body, 'Upload a PNG, JPG, WebP or PDF' ) && array() === license_by_email( 'x@admin-test.example' ), 'PHP file renamed .png is rejected by content' );

	echo "Create license with a payment screenshot, then approve\n";
	[ $s, , $h ] = http( page( 'create' ), array( 'csrf' => $token, 'name' => '<script>alert(1)</script> Ali', 'email' => 'Ali@Admin-Test.example', 'plan' => 'custom', 'site_limit' => '7', 'expiry' => '1m', 'payment_method' => 'jazzcash', 'payment_note' => 'TRX 998877', 'proof' => new CURLFile( png( "$tmp/proof.png" ), 'image/png', 'proof.png' ) ), array(), true );
	$l = license_by_email( 'ali@admin-test.example' );
	check( 303 === $s && $l && 'pending' === $l['status'] && 7 === (int) $l['site_limit'] && add_months( today(), 1 ) === $l['expiry_date'] && 1 === preg_match( '/^TST-[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4}$/', $l['license_key'] ), 'license created: key generated, custom 7 sites, 1 month, pending' );
	[ $s, $body ] = http( page( 'license', array( 'id' => $l['id'] ) ) );
	check( ! str_contains( $body, '<script>alert(1)</script>' ) && str_contains( $body, '&lt;script&gt;' ), 'customer name is HTML-escaped' );
	$p = $pdo->query( 'SELECT * FROM payments WHERE license_id = ' . (int) $l['id'] )->fetch();
	check( $p && 'pending' === $p['status'] && 1 === preg_match( '/^[a-f0-9]{32}\.png$/', (string) $p['proof_file'] ), 'payment stored as pending with a random-named screenshot' );
	[ $s, $img, $h ] = http( page( 'file', array( 'id' => $p['id'] ) ) );
	check( 200 === $s && 'image/png' === ( $h['content-type'] ?? '' ) && str_starts_with( $img, "\x89PNG" ) && str_contains( $h['content-security-policy'] ?? '', 'sandbox' ), 'screenshot is served to the admin (image/png, sandboxed)' );
	[ $s, $body ] = http( page( 'payment', array( 'id' => $p['id'] ) ) );
	check( str_contains( $body, 'Approve &amp; activate' ) && str_contains( $body, 'TRX 998877' ), 'payment review page shows the proof and approve button' );
	[ $s ] = http( page( 'payment-review' ), array( 'csrf' => $token, 'payment_id' => $p['id'], 'decision' => 'approve', 'extend' => '1y' ) );
	$l2 = license_by_email( 'ali@admin-test.example' );
	check( 'active' === $l2['status'] && add_months( add_months( today(), 1 ), 12 ) === $l2['expiry_date'], 'approve +1 year: license active, expiry moved one year on' );
	[ $s, $body ] = http( page( 'payment-review' ), array( 'csrf' => $token, 'payment_id' => $p['id'], 'decision' => 'approve', 'extend' => '' ) );
	[ $s, $body ] = http( page( 'payment', array( 'id' => $p['id'] ) ) );
	check( str_contains( $body, 'already approved' ), 'approving twice is refused' );
	$key = $l2['license_key'];
	check( 'activated' === api( 'activate', $key, 'shop.example.com' )['code'], 'API accepts the approved license' );

	echo "One-click actions and kill switch\n";
	$lid = (int) $l2['id'];
	http( page( 'license-action' ), array( 'csrf' => $token, 'id' => $lid, 'action' => 'extend_1m' ) );
	check( add_months( $l2['expiry_date'], 1 ) === license_by_email( 'ali@admin-test.example' )['expiry_date'], '+1 month button' );
	http( page( 'license-action' ), array( 'csrf' => $token, 'id' => $lid, 'action' => 'suspend' ) );
	check( 'suspended' === license_by_email( 'ali@admin-test.example' )['status'] && 'license_suspended' === api( 'validate', $key, 'shop.example.com' )['code'], 'suspend: API answers license_suspended (signed)' );
	http( page( 'license-action' ), array( 'csrf' => $token, 'id' => $lid, 'action' => 'activate' ) );
	check( 'valid' === api( 'validate', $key, 'shop.example.com' )['code'], 'activate again: API valid, site kept' );
	$act = $pdo->query( "SELECT id FROM activations WHERE license_id = $lid AND domain = 'shop.example.com'" )->fetchColumn();
	[ $s, $body ] = http( page( 'license', array( 'id' => $lid ) ) );
	check( str_contains( $body, 'shop.example.com' ) && str_contains( $body, 'Free slot' ), 'license page lists activated domains' );
	http( page( 'free-site' ), array( 'csrf' => $token, 'id' => $lid, 'activation_id' => $act ) );
	check( 'not_activated' === api( 'validate', $key, 'shop.example.com' )['code'], 'free slot: domain removed, API not_activated' );
	api( 'activate', $key, 'a.example.com' );
	api( 'activate', $key, 'b.example.com' );
	http( page( 'license-action' ), array( 'csrf' => $token, 'id' => $lid, 'action' => 'cancel' ) );
	$left = (int) $pdo->query( "SELECT COUNT(*) FROM activations WHERE license_id = $lid" )->fetchColumn();
	check( 'cancelled' === license_by_email( 'ali@admin-test.example' )['status'] && 0 === $left && 'license_cancelled' === api( 'activate', $key, 'c.example.com' )['code'], 'cancel: all sites removed, API license_cancelled' );
	[ $s, $body ] = http( page( 'license', array( 'id' => $lid ) ) );
	check( str_contains( $body, 'approve payment' ) && str_contains( $body, 'cancel' ) && str_contains( $body, $user ), 'history shows who did what' );

	echo "Expired license and pending payment flow\n";
	http( page( 'create' ), array( 'csrf' => $token, 'name' => 'Old', 'email' => 'old@admin-test.example', 'plan' => 'basic', 'expiry' => '1m', 'activate' => '1' ) );
	$o = license_by_email( 'old@admin-test.example' );
	check( 'active' === $o['status'] && 1 === (int) $o['site_limit'], 'create with "activate now": active' );
	$pdo->exec( "UPDATE licenses SET expiry_date = UTC_DATE() - INTERVAL 10 DAY, status = 'expired' WHERE id = {$o['id']}" );
	[ $s, $body ] = http( page( 'license-action' ), array( 'csrf' => $token, 'id' => $o['id'], 'action' => 'activate' ) );
	check( 'expired' === license_by_email( 'old@admin-test.example' )['status'], 'activate refused while the expiry date has passed' );
	http( page( 'payment-add' ), array( 'csrf' => $token, 'id' => $o['id'], 'method' => 'bank', 'note' => '', 'proof' => new CURLFile( png( "$tmp/p2.png" ), 'image/png', 'p2.png' ) ), array(), true );
	$p2 = (int) $pdo->query( "SELECT id FROM payments WHERE license_id = {$o['id']}" )->fetchColumn();
	http( page( 'payment-review' ), array( 'csrf' => $token, 'payment_id' => $p2, 'decision' => 'approve', 'extend' => '' ) );
	check( 'expired' === license_by_email( 'old@admin-test.example' )['status'], 'approving without renewal on an expired license is refused' );
	http( page( 'payment-review' ), array( 'csrf' => $token, 'payment_id' => $p2, 'decision' => 'approve', 'extend' => '1m' ) );
	$o2 = license_by_email( 'old@admin-test.example' );
	check( 'active' === $o2['status'] && add_months( today(), 1 ) === $o2['expiry_date'], 'approve +1 month renews from today' );
	http( page( 'payment-add' ), array( 'csrf' => $token, 'id' => $o['id'], 'method' => 'bank', 'note' => 'second' ) );
	$p3 = (int) $pdo->query( "SELECT MAX(id) FROM payments WHERE license_id = {$o['id']}" )->fetchColumn();
	http( page( 'payment-review' ), array( 'csrf' => $token, 'payment_id' => $p3, 'decision' => 'reject' ) );
	check( 'rejected' === $pdo->query( "SELECT status FROM payments WHERE id = $p3" )->fetchColumn(), 'reject payment' );
	http( page( 'license-update' ), array( 'csrf' => $token, 'id' => $o['id'], 'name' => 'Old', 'email' => 'old@admin-test.example', 'plan' => 'premium', 'site_limit' => '', 'expiry_date' => '', 'no_expiry' => '1' ) );
	$o3 = license_by_email( 'old@admin-test.example' );
	check( 'premium' === $o3['plan'] && 25 === (int) $o3['site_limit'] && null === $o3['expiry_date'], 'edit: premium plan (25 sites), lifetime' );

	echo "Sign out\n";
	[ $s, $body ] = http( page( 'dashboard' ) );
	http( page( 'logout' ), array( 'csrf' => csrf( $body ) ) );
	[ $s, , $h ] = http( page( 'file', array( 'id' => $p2 ) ) );
	check( 303 === $s && str_contains( $h['location'] ?? '', 'p=login' ), 'after sign-out, screenshots and pages need a new sign-in' );
} finally {
	foreach ( $pdo->query( "SELECT p.proof_file FROM payments p JOIN licenses l ON l.id = p.license_id WHERE l.customer_email LIKE '%@admin-test.example'" ) as $r ) {
		$f = \TstLicense\Admin\Uploads::path( $r['proof_file'] );
		if ( $f ) {
			unlink( $f );
		}
	}
	$pdo->exec( "DELETE a FROM admin_audit a JOIN licenses l ON l.id = a.license_id WHERE l.customer_email LIKE '%@admin-test.example'" );
	$pdo->exec( "DELETE FROM licenses WHERE customer_email LIKE '%@admin-test.example'" );
	@unlink( $jar );
}
echo "\n$pass_n passed, $fail_n failed\n";
exit( $fail_n ? 1 : 0 );
