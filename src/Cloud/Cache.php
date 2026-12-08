<?php
declare(strict_types=1);

namespace TstLicense\Cloud;

use PDO;

/** Google answers cached per (property, query). Callers check access BEFORE using it. */
final class Cache {
	public function __construct( private PDO $pdo ) {}

	public static function key( string ...$parts ): string {
		return hash( 'sha256', implode( "\x1f", $parts ) );
	}

	public function get( string $key ): ?array {
		$stmt = $this->pdo->prepare( 'SELECT payload FROM google_cache WHERE cache_key = ? AND expires_at > UTC_TIMESTAMP()' );
		$stmt->execute( array( $key ) );
		$raw = $stmt->fetchColumn();
		$val = false !== $raw ? json_decode( (string) $raw, true ) : null;
		return is_array( $val ) ? $val : null;
	}

	public function set( string $key, array $value, int $ttl ): void {
		if ( $ttl <= 0 ) {
			return;
		}
		$this->pdo->prepare( 'REPLACE INTO google_cache (cache_key, payload, expires_at) VALUES (?, ?, UTC_TIMESTAMP() + INTERVAL ? SECOND)' )
			->execute( array( $key, json_encode( $value, JSON_UNESCAPED_SLASHES ), $ttl ) );
	}

	public function purge(): int {
		return (int) $this->pdo->exec( 'DELETE FROM google_cache WHERE expires_at < UTC_TIMESTAMP()' );
	}
}
