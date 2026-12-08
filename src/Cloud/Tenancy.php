<?php
declare(strict_types=1);

namespace TstLicense\Cloud;

use PDO;
use TstLicense\Domain;
use TstLicense\LicenseKey;

/**
 * agency -> client -> site. Every read is filtered by the Principal's client
 * list; a site outside it is "not found" (its existence is not revealed).
 */
final class Tenancy {
	public function __construct( private PDO $pdo ) {}

	/** CLI / admin only: a new agency and its owner. Returns [agency_id, user_id]. */
	public function create_agency( string $name, string $owner_email, string $password_hash ): array {
		$email = self::email( $owner_email );
		$this->pdo->beginTransaction();
		try {
			$this->pdo->prepare( "INSERT INTO accounts (type, parent_id, name) VALUES ('agency', NULL, ?)" )->execute( array( self::name( $name ) ) );
			$agency = (int) $this->pdo->lastInsertId();
			$this->pdo->prepare( "INSERT INTO users (email, password_hash, role, account_id) VALUES (?, ?, 'agency_owner', ?)" )->execute( array( $email, $password_hash, $agency ) );
			$user = (int) $this->pdo->lastInsertId();
			$this->pdo->commit();
			return array( $agency, $user );
		} catch ( \PDOException $e ) {
			$this->pdo->rollBack();
			if ( '23000' === $e->getCode() ) {
				throw new CloudException( 'email_taken', 'A user with this email already exists.', 409 );
			}
			throw $e;
		}
	}

	public function create_client( Principal $p, string $name ): int {
		self::require_manage( $p );
		$this->pdo->prepare( "INSERT INTO accounts (type, parent_id, name) VALUES ('client', ?, ?)" )->execute( array( $p->agency_id, self::name( $name ) ) );
		$id = (int) $this->pdo->lastInsertId();
		Audit::log( $this->pdo, $p, 'client.create', $id, null, $name );
		return $id;
	}

	public function agency_name( Principal $p ): string {
		$stmt = $this->pdo->prepare( 'SELECT name FROM accounts WHERE id = ?' );
		$stmt->execute( array( $p->agency_id ) );
		return (string) $stmt->fetchColumn();
	}

	/** @return list<array> Clients the principal can read. */
	public function clients( Principal $p ): array {
		if ( array() === $p->client_ids ) {
			return array();
		}
		$in   = implode( ',', array_fill( 0, count( $p->client_ids ), '?' ) );
		$stmt = $this->pdo->prepare( "SELECT id, name, created_at FROM accounts WHERE type = 'client' AND id IN ($in) ORDER BY name" );
		$stmt->execute( $p->client_ids );
		return $stmt->fetchAll();
	}

	/** @return list<array> Sites the principal can read, with client name and bound properties. */
	public function sites( Principal $p, ?int $client_id = null ): array {
		$ids = null === $client_id ? $p->client_ids : ( $p->can_read( $client_id ) ? array( $client_id ) : array() );
		if ( array() === $ids ) {
			return array();
		}
		$in   = implode( ',', array_fill( 0, count( $ids ), '?' ) );
		$stmt = $this->pdo->prepare( "SELECT s.id, s.client_id, s.domain, s.license_key, s.verified_at, s.created_at, a.name AS client_name FROM sites s JOIN accounts a ON a.id = s.client_id WHERE s.client_id IN ($in) ORDER BY s.domain" );
		$stmt->execute( $ids );
		$sites = $stmt->fetchAll();
		foreach ( $sites as &$site ) {
			$site['properties'] = $this->bound( (int) $site['id'] );
		}
		return $sites;
	}

	/** A site by id or domain, only if the principal can read its client. */
	public function site( Principal $p, int|string $ref ): array {
		if ( is_int( $ref ) || ctype_digit( (string) $ref ) ) {
			$stmt = $this->pdo->prepare( 'SELECT * FROM sites WHERE id = ?' );
			$stmt->execute( array( (int) $ref ) );
		} else {
			$stmt = $this->pdo->prepare( 'SELECT * FROM sites WHERE domain = ?' );
			$stmt->execute( array( (string) Domain::normalize( (string) $ref ) ) );
		}
		$site = $stmt->fetch();
		if ( ! $site || ! $p->can_read( (int) $site['client_id'] ) ) {
			throw new CloudException( 'site_not_found', 'No such site in your account.', 404 );
		}
		return $site;
	}

	public function add_site( Principal $p, int $client_id, string $raw_domain, string $raw_key ): int {
		self::require_manage( $p );
		if ( ! $p->can_read( $client_id ) ) {
			throw new CloudException( 'client_not_found', 'No such client in your account.', 404 );
		}
		$domain = Domain::normalize( $raw_domain );
		if ( null === $domain || false !== filter_var( $domain, FILTER_VALIDATE_IP ) || ! str_contains( $domain, '.' ) ) {
			throw new CloudException( 'invalid_domain', 'Enter the site domain, e.g. example.com.', 400 );
		}
		$key = LicenseKey::normalize( $raw_key );
		if ( null === $key ) {
			throw new CloudException( 'invalid_key', 'Enter the TST MCP license key (TST-XXXX-XXXX-XXXX) used on this site.', 400 );
		}
		try {
			$this->pdo->prepare( 'INSERT INTO sites (client_id, domain, license_key) VALUES (?, ?, ?)' )->execute( array( $client_id, $domain, $key ) );
		} catch ( \PDOException $e ) {
			if ( '23000' === $e->getCode() ) {
				throw new CloudException( 'site_taken', $domain . ' is already registered on the platform.', 409 );
			}
			throw $e;
		}
		$id = (int) $this->pdo->lastInsertId();
		Audit::log( $this->pdo, $p, 'site.add', $client_id, $id, $domain );
		return $id;
	}

	/** Checks the license with the live license server and marks the site verified. */
	public function verify_site( Principal $p, int $site_id, LicenseVerifier $verifier ): void {
		self::require_manage( $p );
		$site    = $this->site( $p, $site_id );
		$problem = $verifier->problem( (string) $site['license_key'], (string) $site['domain'] );
		Audit::log( $this->pdo, $p, null === $problem ? 'site.verify' : 'site.verify_failed', (int) $site['client_id'], $site_id, (string) $problem );
		if ( null !== $problem ) {
			throw new CloudException( 'verify_failed', $problem, 403 );
		}
		$this->pdo->prepare( 'UPDATE sites SET verified_at = UTC_TIMESTAMP() WHERE id = ?' )->execute( array( $site_id ) );
	}

	public function remove_site( Principal $p, int $site_id ): void {
		self::require_manage( $p );
		$site = $this->site( $p, $site_id );
		$this->pdo->prepare( 'DELETE FROM sites WHERE id = ?' )->execute( array( $site_id ) );
		Audit::log( $this->pdo, $p, 'site.remove', (int) $site['client_id'], null, (string) $site['domain'] );
	}

	/** @return list<array{id:int,kind:string,property_ref:string,bound_at:string}> */
	public function bound( int $site_id, ?string $kind = null ): array {
		$sql  = 'SELECT id, kind, property_ref, bound_at FROM gproperties WHERE site_id = ?' . ( null !== $kind ? ' AND kind = ?' : '' ) . ' ORDER BY kind, property_ref';
		$stmt = $this->pdo->prepare( $sql );
		$stmt->execute( null !== $kind ? array( $site_id, $kind ) : array( $site_id ) );
		return $stmt->fetchAll();
	}

	public static function require_manage( Principal $p ): void {
		if ( ! $p->can_manage() ) {
			throw new CloudException( 'forbidden', 'Only the agency owner can do this.', 403 );
		}
	}

	private static function name( string $name ): string {
		$name = trim( preg_replace( '/\s+/', ' ', $name ) ?? '' );
		if ( '' === $name || mb_strlen( $name ) > 190 ) {
			throw new CloudException( 'invalid_name', 'Enter a name (up to 190 characters).', 400 );
		}
		return $name;
	}

	public static function email( string $email ): string {
		$email = strtolower( trim( $email ) );
		if ( false === filter_var( $email, FILTER_VALIDATE_EMAIL ) || strlen( $email ) > 190 ) {
			throw new CloudException( 'invalid_email', 'Enter a valid email address.', 400 );
		}
		return $email;
	}
}
