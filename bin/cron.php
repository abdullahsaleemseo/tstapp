<?php
/**
 * Daily maintenance, run by cron (Hostinger: hPanel > Advanced > Cron Jobs):
 *
 *   /usr/bin/php /home/u000000000/license-server/bin/cron.php
 *
 * - Frees the slot of every site that has not validated for `stale_days` (30) days.
 * - Marks active licenses past their expiry date as expired.
 * - Clears old rate-limit counters.
 * - Clears failed admin logins older than 30 days.
 * - Cloud platform: clears expired Google cache rows and old dashboard sign-in failures.
 */
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}
require dirname( __DIR__ ) . '/src/bootstrap.php';

use TstLicense\Db;
use TstLicense\LicenseService;
use TstLicense\RateLimiter;

use function TstLicense\config;
use function TstLicense\log_error;

try {
	$service = new LicenseService( Db::pdo(), config()['dev_domains'] ?? array() );
	$result  = $service->cleanup( (int) ( config()['stale_days'] ?? 30 ) );
	$result['rate_limit_rows_purged'] = RateLimiter::purge();
	$result['admin_login_attempts_purged'] = (int) Db::pdo()->exec( 'DELETE FROM admin_login_attempts WHERE attempted_at < UTC_TIMESTAMP() - INTERVAL 30 DAY' );
	// Cloud platform: expired Google cache rows, old dashboard sign-in failures.
	$result['google_cache_purged'] = ( new \TstLicense\Cloud\Cache( Db::pdo() ) )->purge();
	$result['user_login_attempts_purged'] = (int) Db::pdo()->exec( 'DELETE FROM user_login_attempts WHERE attempted_at < UTC_TIMESTAMP() - INTERVAL 30 DAY' );
	$line = gmdate( 'Y-m-d H:i:s' ) . ' UTC cron: ' . json_encode( $result );
	echo $line . "\n";
} catch ( \Throwable $e ) {
	log_error( 'cron: ' . $e->getMessage() );
	fwrite( STDERR, 'cron failed: ' . $e->getMessage() . "\n" );
	exit( 1 );
}
