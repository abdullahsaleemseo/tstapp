<?php
declare(strict_types=1);

namespace TstLicense\Google;

/** GA4 Admin + Data APIs (read-only). */
final class Analytics {
	private const ADMIN = 'https://analyticsadmin.googleapis.com/v1beta';
	private const DATA  = 'https://analyticsdata.googleapis.com/v1beta';

	public function __construct( private GoogleClient $client ) {}

	/** @return list<array{property:string,displayName:string,account:string}> GA4 properties the service account can read. */
	public function properties(): array {
		$out   = array();
		$token = '';
		for ( $page = 0; $page < 20; $page++ ) {
			$data = $this->client->get( self::ADMIN . '/accountSummaries?pageSize=200' . ( '' !== $token ? '&pageToken=' . rawurlencode( $token ) : '' ) );
			foreach ( (array) ( $data['accountSummaries'] ?? array() ) as $account ) {
				foreach ( (array) ( $account['propertySummaries'] ?? array() ) as $p ) {
					if ( is_string( $p['property'] ?? null ) && self::valid_ref( $p['property'] ) ) {
						$out[] = array( 'property' => $p['property'], 'displayName' => (string) ( $p['displayName'] ?? '' ), 'account' => (string) ( $account['displayName'] ?? '' ) );
					}
				}
			}
			$token = (string) ( $data['nextPageToken'] ?? '' );
			if ( '' === $token ) {
				break;
			}
		}
		return $out;
	}

	/** @return list<string> Normalised hosts of the property's web data streams. */
	public function stream_domains( string $property ): array {
		self::assert_ref( $property );
		$data = $this->client->get( self::ADMIN . '/' . $property . '/dataStreams?pageSize=50' );
		$out  = array();
		foreach ( (array) ( $data['dataStreams'] ?? array() ) as $stream ) {
			$uri = $stream['webStreamData']['defaultUri'] ?? null;
			if ( is_string( $uri ) && null !== ( $host = \TstLicense\Domain::normalize( $uri ) ) ) {
				$out[] = $host;
			}
		}
		return array_values( array_unique( $out ) );
	}

	public function run_report( string $property, array $body ): array {
		self::assert_ref( $property );
		return $this->client->post( self::DATA . '/' . $property . ':runReport', $body );
	}

	public function run_realtime( string $property, array $body ): array {
		self::assert_ref( $property );
		return $this->client->post( self::DATA . '/' . $property . ':runRealtimeReport', $body );
	}

	public static function valid_ref( string $property ): bool {
		return 1 === preg_match( '#^properties/[0-9]{1,20}$#', $property );
	}

	private static function assert_ref( string $property ): void {
		if ( ! self::valid_ref( $property ) ) {
			throw new GoogleException( 'bad_request', 'Invalid GA4 property id.', 400 );
		}
	}
}
