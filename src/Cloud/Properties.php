<?php
declare(strict_types=1);

namespace TstLicense\Cloud;

use PDO;
use TstLicense\Google\Analytics;
use TstLicense\Google\GoogleClient;
use TstLicense\Google\SearchConsole;

/**
 * Binds GSC / GA4 properties to a VERIFIED site. A property can only be bound
 * when (1) the service account can actually see it, (2) its domain equals the
 * site's license-verified domain exactly, and (3) no other client owns it.
 * The candidate list is always recomputed on the server: a property id sent by
 * the browser or the AI is only accepted if it is in that list.
 */
final class Properties {
	public function __construct( private PDO $pdo, private Tenancy $tenancy, private GoogleClient $google ) {}

	/** @return array{gsc:list<array>,ga4:list<array>} Properties matching the site's domain. */
	public function detect( Principal $p, int $site_id ): array {
		$site = $this->tenancy->site( $p, $site_id );
		return $this->candidates( (string) $site['domain'] );
	}

	public function bind( Principal $p, int $site_id, string $kind, string $ref ): void {
		Tenancy::require_manage( $p );
		$site = $this->tenancy->site( $p, $site_id );
		if ( null === $site['verified_at'] ) {
			throw new CloudException( 'site_unverified', 'Verify the site license first: only a verified domain can be bound to Google data.', 403 );
		}
		if ( ! in_array( $kind, array( 'gsc', 'ga4' ), true ) ) {
			throw new CloudException( 'invalid_kind', 'Kind must be gsc or ga4.', 400 );
		}
		$found = null;
		foreach ( $this->candidates( (string) $site['domain'] )[ $kind ] as $c ) {
			if ( $c['ref'] === $ref ) {
				$found = $c;
			}
		}
		if ( null === $found ) {
			Audit::log( $this->pdo, $p, 'property.bind_refused', (int) $site['client_id'], $site_id, $kind . ' ' . mb_substr( $ref, 0, 200 ) );
			throw new CloudException( 'property_not_allowed', 'That property is not visible to the service account or does not belong to ' . $site['domain'] . '.', 403 );
		}
		try {
			$this->pdo->prepare( 'INSERT INTO gproperties (client_id, site_id, kind, property_ref, domain) VALUES (?, ?, ?, ?, ?)' )
				->execute( array( $site['client_id'], $site_id, $kind, $ref, $site['domain'] ) );
		} catch ( \PDOException $e ) {
			if ( '23000' === $e->getCode() ) {
				throw new CloudException( 'property_taken', 'This property is already connected to a site.', 409 );
			}
			throw $e;
		}
		Audit::log( $this->pdo, $p, 'property.bind', (int) $site['client_id'], $site_id, $kind . ' ' . $ref );
	}

	public function unbind( Principal $p, int $site_id, int $gproperty_id ): void {
		Tenancy::require_manage( $p );
		$site = $this->tenancy->site( $p, $site_id );
		$stmt = $this->pdo->prepare( 'DELETE FROM gproperties WHERE id = ? AND site_id = ?' );
		$stmt->execute( array( $gproperty_id, $site_id ) );
		if ( $stmt->rowCount() > 0 ) {
			Audit::log( $this->pdo, $p, 'property.unbind', (int) $site['client_id'], $site_id, (string) $gproperty_id );
		}
	}

	/** @return array{gsc:list<array{ref:string,label:string,bound:bool}>,ga4:list<array{ref:string,label:string,bound:bool}>} */
	private function candidates( string $domain ): array {
		$out = array( 'gsc' => array(), 'ga4' => array() );
		foreach ( ( new SearchConsole( $this->google ) )->sites() as $s ) {
			if ( SearchConsole::property_domain( $s['siteUrl'] ) === $domain ) {
				$out['gsc'][] = array( 'ref' => $s['siteUrl'], 'label' => $s['siteUrl'] );
			}
		}
		$ga = new Analytics( $this->google );
		foreach ( $ga->properties() as $prop ) {
			try {
				$domains = $ga->stream_domains( $prop['property'] );
			} catch ( \TstLicense\Google\GoogleException $e ) {
				continue;
			}
			if ( in_array( $domain, $domains, true ) ) {
				$out['ga4'][] = array( 'ref' => $prop['property'], 'label' => trim( $prop['displayName'] . ' (' . $prop['property'] . ')' ) );
			}
		}
		foreach ( $out as $kind => $list ) {
			foreach ( $list as $i => $c ) {
				$stmt = $this->pdo->prepare( 'SELECT site_id FROM gproperties WHERE kind = ? AND property_ref = ?' );
				$stmt->execute( array( $kind, $c['ref'] ) );
				$out[ $kind ][ $i ]['bound'] = false !== $stmt->fetchColumn();
			}
		}
		return $out;
	}
}
