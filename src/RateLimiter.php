<?php
declare(strict_types=1);

namespace TstLicense;

/**
 * Fixed one-minute window per client IP, stored in MySQL (no APCu/Redis on
 * shared hosting). The IP is stored only as a salted hash.
 */
final class RateLimiter {
	public static function hit( string $ip, int $per_minute ): void {
		if ( $per_minute <= 0 ) {
			return;
		}
		$hash = hash( 'sha256', 'tst-rl|' . $ip );
		$pdo  = Db::pdo();
		$pdo->prepare(
			'INSERT INTO rate_limits (ip_hash, window_start, hits) VALUES (?, UTC_TIMESTAMP(), 1)
			 ON DUPLICATE KEY UPDATE
			   hits = IF(window_start <= UTC_TIMESTAMP() - INTERVAL 60 SECOND, 1, hits + 1),
			   window_start = IF(window_start <= UTC_TIMESTAMP() - INTERVAL 60 SECOND, UTC_TIMESTAMP(), window_start)'
		)->execute( array( $hash ) );
		$stmt = $pdo->prepare( 'SELECT hits FROM rate_limits WHERE ip_hash = ?' );
		$stmt->execute( array( $hash ) );
		if ( (int) $stmt->fetchColumn() > $per_minute ) {
			throw new ApiException( 'rate_limited', 'Too many requests. Try again in a minute.', 429 );
		}
	}

	/** Removes old counters (called from bin/cron.php). */
	public static function purge(): int {
		return Db::pdo()->exec( 'DELETE FROM rate_limits WHERE window_start < UTC_TIMESTAMP() - INTERVAL 1 HOUR' );
	}
}
