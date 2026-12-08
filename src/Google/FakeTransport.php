<?php
declare(strict_types=1);

namespace TstLicense\Google;

/**
 * Pretend Google, for local tests and demos ONLY (config google.transport = 'fake').
 * Never enable it on app.trickysofttech.com.
 *
 * The fake service account can see:
 *   GSC: sc-domain:example-shop.com, https://www.rival-agency.com/, sc-domain:unclaimed.com
 *   GA4: properties/1001 (stream https://example-shop.com), properties/2002 (https://rival-agency.com)
 * Data is deterministic per property, so tests can tell whose data came back.
 */
final class FakeTransport implements Transport {
	/** @var list<array{method:string,url:string,body:?string}> */
	public array $calls = array();

	public function request( string $method, string $url, array $headers = array(), ?string $body = null ): array {
		$this->calls[] = array( 'method' => $method, 'url' => $url, 'body' => $body );
		$json          = null !== $body ? json_decode( $body, true ) : null;
		$path          = (string) parse_url( $url, PHP_URL_PATH );

		if ( ServiceAccount::TOKEN_URL === $url ) {
			parse_str( (string) $body, $form );
			$ok = 'urn:ietf:params:oauth:grant-type:jwt-bearer' === ( $form['grant_type'] ?? '' ) && 3 === count( explode( '.', (string) ( $form['assertion'] ?? '' ) ) );
			return $ok ? self::ok( array( 'access_token' => 'fake-token', 'expires_in' => 3600 ) ) : self::err( 400, 'invalid_grant' );
		}
		if ( 'Bearer fake-token' !== ( $headers['Authorization'] ?? '' ) ) {
			return self::err( 401, 'Request had invalid authentication credentials.' );
		}

		if ( '/webmasters/v3/sites' === $path ) {
			return self::ok(
				array(
					'siteEntry' => array(
						array( 'siteUrl' => 'sc-domain:example-shop.com', 'permissionLevel' => 'siteRestrictedUser' ),
						array( 'siteUrl' => 'https://www.rival-agency.com/', 'permissionLevel' => 'siteRestrictedUser' ),
						array( 'siteUrl' => 'sc-domain:unclaimed.com', 'permissionLevel' => 'siteRestrictedUser' ),
					),
				)
			);
		}
		if ( preg_match( '#^/webmasters/v3/sites/(.+)/searchAnalytics/query$#', $path, $m ) ) {
			$site = rawurldecode( $m[1] );
			$seed = crc32( $site );
			$dims = (array) ( $json['dimensions'] ?? array() );
			$rows = array();
			$n    = min( 5, (int) ( $json['rowLimit'] ?? 5 ) );
			for ( $i = 0; $i < $n; $i++ ) {
				$keys = array();
				foreach ( $dims as $d ) {
					$keys[] = match ( $d ) {
						'date'  => gmdate( 'Y-m-d', strtotime( (string) ( $json['startDate'] ?? 'today' ) ) + 86400 * $i ),
						'page'  => 'https://' . self::host( $site ) . '/page-' . ( $i + 1 ),
						default => $d . '-' . self::host( $site ) . '-' . ( $i + 1 ),
					};
				}
				$clicks = ( $seed % 50 ) + 10 * ( $n - $i );
				$impr   = $clicks * 20;
				$rows[] = array( 'keys' => $keys, 'clicks' => $clicks, 'impressions' => $impr, 'ctr' => $clicks / $impr, 'position' => 3.5 + $i );
			}
			return self::ok( array( 'rows' => $rows, 'responseAggregationType' => 'byProperty' ) );
		}
		if ( '/v1/urlInspection/index:inspect' === $path ) {
			return self::ok(
				array(
					'inspectionResult' => array(
						'inspectionResultLink' => 'https://search.google.com/search-console/inspect',
						'indexStatusResult'    => array(
							'verdict'       => 'PASS',
							'coverageState' => 'Submitted and indexed',
							'lastCrawlTime' => '2026-12-01T10:00:00Z',
							'googleCanonical' => (string) ( $json['inspectionUrl'] ?? '' ),
						),
					),
				)
			);
		}
		if ( '/v1beta/accountSummaries' === $path ) {
			return self::ok(
				array(
					'accountSummaries' => array(
						array(
							'account'           => 'accounts/1',
							'displayName'       => 'Example Shop',
							'propertySummaries' => array( array( 'property' => 'properties/1001', 'displayName' => 'example-shop.com - GA4' ) ),
						),
						array(
							'account'           => 'accounts/2',
							'displayName'       => 'Rival Agency',
							'propertySummaries' => array( array( 'property' => 'properties/2002', 'displayName' => 'Rival - GA4' ) ),
						),
					),
				)
			);
		}
		if ( preg_match( '#^/v1beta/properties/([0-9]+)/dataStreams$#', $path, $m ) ) {
			$uri = array( '1001' => 'https://example-shop.com', '2002' => 'https://rival-agency.com' )[ $m[1] ] ?? null;
			return null === $uri ? self::err( 403, 'User does not have sufficient permissions.' )
				: self::ok( array( 'dataStreams' => array( array( 'type' => 'WEB_DATA_STREAM', 'webStreamData' => array( 'defaultUri' => $uri ) ) ) ) );
		}
		if ( preg_match( '#^/v1beta/properties/([0-9]+):(runReport|runRealtimeReport)$#', $path, $m ) ) {
			if ( ! in_array( $m[1], array( '1001', '2002' ), true ) ) {
				return self::err( 403, 'User does not have sufficient permissions.' );
			}
			$metrics = array_map( static fn( $x ) => $x['name'], (array) ( $json['metrics'] ?? array() ) );
			$dims    = array_map( static fn( $x ) => $x['name'], (array) ( $json['dimensions'] ?? array() ) );
			$rows    = array();
			for ( $i = 0; $i < 3; $i++ ) {
				$rows[] = array(
					'dimensionValues' => array_map( static fn( $d ) => array( 'value' => $d . '-' . $m[1] . '-' . ( $i + 1 ) ), $dims ),
					'metricValues'    => array_map( static fn( $x ) => array( 'value' => (string) ( intdiv( (int) $m[1], 10 ) + $i ) ), $metrics ),
				);
			}
			return self::ok(
				array(
					'dimensionHeaders' => array_map( static fn( $d ) => array( 'name' => $d ), $dims ),
					'metricHeaders'    => array_map( static fn( $x ) => array( 'name' => $x, 'type' => 'TYPE_INTEGER' ), $metrics ),
					'rows'             => $rows,
					'rowCount'         => 3,
				)
			);
		}
		return self::err( 404, 'Not found' );
	}

	private static function host( string $site ): string {
		return (string) SearchConsole::property_domain( $site );
	}

	private static function ok( array $data ): array {
		return array( 'status' => 200, 'body' => (string) json_encode( $data ) );
	}

	private static function err( int $status, string $message ): array {
		return array( 'status' => $status, 'body' => (string) json_encode( array( 'error' => array( 'code' => $status, 'message' => $message ) ) ) );
	}
}
