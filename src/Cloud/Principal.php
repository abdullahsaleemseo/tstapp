<?php
declare(strict_types=1);

namespace TstLicense\Cloud;

use PDO;

/**
 * WHO is asking, and therefore WHICH clients they may read. Built only from a
 * signed-in session or a bearer token, never from request input: this is the
 * root of tenant isolation. Everything else checks clients against it.
 */
final class Principal {
	/** @param list<int> $client_ids */
	private function __construct(
		public readonly string $kind,       // 'user' | 'token'
		public readonly int $id,            // users.id or api_tokens.id
		public readonly int $agency_id,
		public readonly string $role,       // agency_owner | agency_staff | client_viewer | token
		public readonly array $client_ids,
		public readonly string $label,
	) {}

	public static function for_user( PDO $pdo, int $user_id ): ?self {
		$stmt = $pdo->prepare( 'SELECT u.id, u.email, u.role, u.account_id, a.type, a.parent_id FROM users u JOIN accounts a ON a.id = u.account_id WHERE u.id = ?' );
		$stmt->execute( array( $user_id ) );
		$u = $stmt->fetch();
		if ( ! $u ) {
			return null;
		}
		if ( 'client_viewer' === $u['role'] ) {
			if ( 'client' !== $u['type'] ) {
				return null;
			}
			return new self( 'user', (int) $u['id'], (int) $u['parent_id'], 'client_viewer', array( (int) $u['account_id'] ), (string) $u['email'] );
		}
		if ( 'agency' !== $u['type'] ) {
			return null;
		}
		$agency = (int) $u['account_id'];
		if ( 'agency_owner' === $u['role'] ) {
			$ids = self::agency_clients( $pdo, $agency );
		} else {
			$stmt = $pdo->prepare( "SELECT c.id FROM user_client_access x JOIN accounts c ON c.id = x.client_id AND c.type = 'client' AND c.parent_id = ? WHERE x.user_id = ?" );
			$stmt->execute( array( $agency, $user_id ) );
			$ids = array_map( 'intval', $stmt->fetchAll( PDO::FETCH_COLUMN ) );
		}
		return new self( 'user', (int) $u['id'], $agency, (string) $u['role'], $ids, (string) $u['email'] );
	}

	/** From an "Authorization: Bearer tstc_..." token. Null when unknown or revoked. */
	public static function for_token( PDO $pdo, string $raw ): ?self {
		if ( 1 !== preg_match( '/^tstc_[A-Za-z0-9]{40}$/', $raw ) ) {
			return null;
		}
		$stmt = $pdo->prepare( 'SELECT t.id, t.name, t.account_id, a.type, a.parent_id FROM api_tokens t JOIN accounts a ON a.id = t.account_id WHERE t.token_hash = ? AND t.revoked_at IS NULL' );
		$stmt->execute( array( hash( 'sha256', $raw ) ) );
		$t = $stmt->fetch();
		if ( ! $t ) {
			return null;
		}
		$pdo->prepare( 'UPDATE api_tokens SET last_used_at = UTC_TIMESTAMP() WHERE id = ? AND (last_used_at IS NULL OR last_used_at < UTC_TIMESTAMP() - INTERVAL 5 MINUTE)' )->execute( array( $t['id'] ) );
		if ( 'agency' === $t['type'] ) {
			$agency = (int) $t['account_id'];
			$ids    = self::agency_clients( $pdo, $agency );
		} else {
			$agency = (int) $t['parent_id'];
			$ids    = array( (int) $t['account_id'] );
		}
		return new self( 'token', (int) $t['id'], $agency, 'token', $ids, 'token: ' . $t['name'] );
	}

	/** Creates a token and returns the raw value (shown once; only its hash is stored). */
	public static function create_token( PDO $pdo, int $account_id, string $name, ?int $created_by ): string {
		$alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
		$raw      = 'tstc_';
		for ( $i = 0; $i < 40; $i++ ) {
			$raw .= $alphabet[ random_int( 0, strlen( $alphabet ) - 1 ) ];
		}
		$pdo->prepare( 'INSERT INTO api_tokens (account_id, name, token_hash, token_prefix, created_by) VALUES (?, ?, ?, ?, ?)' )
			->execute( array( $account_id, mb_substr( $name, 0, 100 ), hash( 'sha256', $raw ), substr( $raw, 0, 12 ), $created_by ) );
		return $raw;
	}

	public function can_read( int $client_id ): bool {
		return in_array( $client_id, $this->client_ids, true );
	}

	/** Agency owners manage clients, sites, bindings, tokens and team. */
	public function can_manage(): bool {
		return 'user' === $this->kind && 'agency_owner' === $this->role;
	}

	private static function agency_clients( PDO $pdo, int $agency ): array {
		$stmt = $pdo->prepare( "SELECT id FROM accounts WHERE type = 'client' AND parent_id = ?" );
		$stmt->execute( array( $agency ) );
		return array_map( 'intval', $stmt->fetchAll( PDO::FETCH_COLUMN ) );
	}
}
