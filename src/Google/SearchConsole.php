<?php
declare(strict_types=1);

namespace TstLicense\Google;

/** Search Console API (read-only). Every method takes an already-authorised property. */
final class SearchConsole {
	private const BASE = 'https://www.googleapis.com/webmasters/v3';

	public function __construct( private GoogleClient $client ) {}

	/** @return list<array{siteUrl:string,permissionLevel:string}> Properties the service account can read. */
	public function sites(): array {
		$data = $this->client->get( self::BASE . '/sites' );
		$out  = array();
		foreach ( (array) ( $data['siteEntry'] ?? array() ) as $entry ) {
			if ( is_string( $entry['siteUrl'] ?? null ) && 'siteUnverifiedUser' !== ( $entry['permissionLevel'] ?? '' ) ) {
				$out[] = array( 'siteUrl' => $entry['siteUrl'], 'permissionLevel' => (string) ( $entry['permissionLevel'] ?? '' ) );
			}
		}
		return $out;
	}

	public function query( string $site_url, array $body ): array {
		return $this->client->post( self::BASE . '/sites/' . rawurlencode( $site_url ) . '/searchAnalytics/query', $body );
	}

	public function inspect( string $site_url, string $url ): array {
		return $this->client->post(
			'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect',
			array( 'inspectionUrl' => $url, 'siteUrl' => $site_url, 'languageCode' => 'en-US' )
		);
	}

	/** The host a GSC property covers: sc-domain:x.com => x.com, https://www.x.com/blog/ => x.com. */
	public static function property_domain( string $site_url ): ?string {
		if ( str_starts_with( $site_url, 'sc-domain:' ) ) {
			return \TstLicense\Domain::normalize( substr( $site_url, 10 ) );
		}
		return 1 === preg_match( '#^https?://#i', $site_url ) ? \TstLicense\Domain::normalize( $site_url ) : null;
	}
}
