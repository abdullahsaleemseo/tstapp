<?php
declare(strict_types=1);

namespace TstLicense\Cloud;

use PDO;
use TstLicense\Domain;
use TstLicense\Google\Analytics;
use TstLicense\Google\GoogleClient;
use TstLicense\Google\SearchConsole;

/**
 * The read tools (REST API, MCP server and dashboard all call these).
 *
 * Isolation, every call:
 *  1. The site is resolved through Tenancy::site(), which only finds sites of
 *     the Principal's own clients (from the session / token, never the input).
 *  2. The property comes from that site's bound allowlist (gproperties). A
 *     property passed by the caller is accepted only if it is in that list.
 *  3. Only then is the Google cache or API touched. Every read is audited.
 */
final class DataService {
	private const GSC_DIMENSIONS = array( 'query', 'page', 'country', 'device', 'date', 'searchAppearance' );
	private const GSC_OPERATORS  = array( 'equals', 'notEquals', 'contains', 'notContains', 'includingRegex', 'excludingRegex' );
	private const GSC_TYPES      = array( 'web', 'image', 'video', 'news', 'discover', 'googleNews' );
	private const RANGES         = array( 'last_7_days' => 7, 'last_28_days' => 28, 'last_90_days' => 90, 'last_6_months' => 182, 'last_12_months' => 365, 'last_16_months' => 486 );

	private Cache $cache;

	public function __construct( private PDO $pdo, private Tenancy $tenancy, private GoogleClient $google ) {
		$this->cache = new Cache( $pdo );
	}

	/** Sites the caller can read, with what is connected. */
	public function list_sites( Principal $p ): array {
		$out = array();
		foreach ( $this->tenancy->sites( $p ) as $s ) {
			$out[] = array(
				'site'     => $s['domain'],
				'client'   => $s['client_name'],
				'verified' => null !== $s['verified_at'],
				'gsc'      => array_values( array_map( static fn( $x ) => $x['property_ref'], array_filter( $s['properties'], static fn( $x ) => 'gsc' === $x['kind'] ) ) ),
				'ga4'      => array_values( array_map( static fn( $x ) => $x['property_ref'], array_filter( $s['properties'], static fn( $x ) => 'ga4' === $x['kind'] ) ) ),
			);
		}
		return array( 'sites' => $out, 'service_account' => $this->safe_email() );
	}

	public function gsc_performance( Principal $p, array $in ): array {
		[ $site, $prop ] = $this->scope( $p, $in, 'gsc' );
		[ $start, $end ] = self::dates( $in, 3 ); // GSC data lags ~2-3 days.

		$dims = self::list_of( $in['dimensions'] ?? array( 'query' ) );
		foreach ( $dims as $d ) {
			if ( ! in_array( $d, self::GSC_DIMENSIONS, true ) ) {
				throw new CloudException( 'invalid_dimension', 'Dimensions: ' . implode( ', ', self::GSC_DIMENSIONS ) . '.', 400 );
			}
		}
		if ( count( $dims ) > 4 ) {
			throw new CloudException( 'invalid_dimension', 'At most 4 dimensions.', 400 );
		}
		$filters = array();
		foreach ( array_slice( (array) ( $in['filters'] ?? array() ), 0, 6 ) as $f ) {
			if ( ! is_array( $f ) || ! in_array( $f['dimension'] ?? '', array( 'query', 'page', 'country', 'device', 'searchAppearance' ), true )
				|| ! in_array( $f['operator'] ?? 'equals', self::GSC_OPERATORS, true ) || ! is_string( $f['expression'] ?? null ) || strlen( $f['expression'] ) > 500 ) {
				throw new CloudException( 'invalid_filter', 'Each filter needs dimension, operator (' . implode( ', ', self::GSC_OPERATORS ) . ') and expression.', 400 );
			}
			$filters[] = array( 'dimension' => $f['dimension'], 'operator' => $f['operator'] ?? 'equals', 'expression' => $f['expression'] );
		}
		$type  = (string) ( $in['type'] ?? 'web' );
		$limit = max( 1, min( 1000, (int) ( $in['row_limit'] ?? 100 ) ) );
		if ( ! in_array( $type, self::GSC_TYPES, true ) ) {
			throw new CloudException( 'invalid_type', 'Type: ' . implode( ', ', self::GSC_TYPES ) . '.', 400 );
		}

		$body = array( 'startDate' => $start, 'endDate' => $end, 'dimensions' => $dims, 'type' => $type, 'rowLimit' => $limit, 'dataState' => 'all' );
		if ( array() !== $filters ) {
			$body['dimensionFilterGroups'] = array( array( 'groupType' => 'and', 'filters' => $filters ) );
		}
		$data = $this->cached( 'gsc.query', $prop, $body, 6 * 3600, fn() => ( new SearchConsole( $this->google ) )->query( $prop, $body ) );
		$this->audit( $p, $site, 'read.gsc_performance', $prop . ' ' . $start . '..' . $end );

		$rows = array();
		foreach ( (array) ( $data['rows'] ?? array() ) as $r ) {
			$row = array_combine( $dims, array_map( 'strval', (array) ( $r['keys'] ?? array() ) + array_fill( 0, count( $dims ), '' ) ) ) ?: array();
			$rows[] = $row + array(
				'clicks'      => (int) ( $r['clicks'] ?? 0 ),
				'impressions' => (int) ( $r['impressions'] ?? 0 ),
				'ctr'         => round( (float) ( $r['ctr'] ?? 0 ), 4 ),
				'position'    => round( (float) ( $r['position'] ?? 0 ), 1 ),
			);
		}
		return array(
			'site'       => $site['domain'],
			'property'   => $prop,
			'start_date' => $start,
			'end_date'   => $end,
			'dimensions' => $dims,
			'rows'       => $rows,
			'note'       => 'Search Console data lags 2-3 days; the latest days can still change.',
		);
	}

	public function url_inspect( Principal $p, array $in ): array {
		[ $site, $prop ] = $this->scope( $p, $in, 'gsc' );
		$url  = trim( (string) ( $in['url'] ?? '' ) );
		$host = 1 === preg_match( '#^https?://#i', $url ) ? Domain::normalize( $url ) : null;
		if ( null === $host || $host !== $site['domain'] || strlen( $url ) > 2000 ) {
			throw new CloudException( 'url_not_on_site', 'The URL must be a full http(s) address on ' . $site['domain'] . '.', 400 );
		}
		if ( ! str_starts_with( $prop, 'sc-domain:' ) && ! str_starts_with( strtolower( $url ), strtolower( $prop ) ) ) {
			throw new CloudException( 'url_not_on_site', 'The URL must start with the connected property ' . $prop . '.', 400 );
		}
		$data = $this->cached( 'gsc.inspect', $prop, array( 'url' => $url ), 3600, fn() => ( new SearchConsole( $this->google ) )->inspect( $prop, $url ) );
		$this->audit( $p, $site, 'read.url_inspect', $url );
		$r = (array) ( $data['inspectionResult'] ?? array() );
		return array(
			'site'     => $site['domain'],
			'url'      => $url,
			'index'    => (array) ( $r['indexStatusResult'] ?? array() ),
			'mobile'   => (array) ( $r['mobileUsabilityResult'] ?? array() ),
			'rich'     => (array) ( $r['richResultsResult'] ?? array() ),
			'link'     => (string) ( $r['inspectionResultLink'] ?? '' ),
		);
	}

	public function ga4_report( Principal $p, array $in ): array {
		[ $site, $prop ] = $this->scope( $p, $in, 'ga4' );
		[ $start, $end ] = self::dates( $in, 0 );
		$metrics         = self::names( $in['metrics'] ?? array( 'sessions', 'totalUsers', 'screenPageViews' ), 10, 'metrics' );
		$dims            = self::names( $in['dimensions'] ?? array(), 9, 'dimensions' );
		$body            = array(
			'dateRanges' => array( array( 'startDate' => $start, 'endDate' => $end ) ),
			'metrics'    => array_map( static fn( $m ) => array( 'name' => $m ), $metrics ),
			'limit'      => max( 1, min( 1000, (int) ( $in['row_limit'] ?? 100 ) ) ),
		);
		if ( array() !== $dims ) {
			$body['dimensions'] = array_map( static fn( $d ) => array( 'name' => $d ), $dims );
		}
		$data = $this->cached( 'ga4.report', $prop, $body, 3600, fn() => ( new Analytics( $this->google ) )->run_report( $prop, $body ) );
		$this->audit( $p, $site, 'read.ga4_report', $prop . ' ' . $start . '..' . $end );
		return array( 'site' => $site['domain'], 'property' => $prop, 'start_date' => $start, 'end_date' => $end ) + self::ga4_rows( $data );
	}

	public function ga4_realtime( Principal $p, array $in ): array {
		[ $site, $prop ] = $this->scope( $p, $in, 'ga4' );
		$metrics         = self::names( $in['metrics'] ?? array( 'activeUsers' ), 10, 'metrics' );
		$dims            = self::names( $in['dimensions'] ?? array(), 4, 'dimensions' );
		$body            = array( 'metrics' => array_map( static fn( $m ) => array( 'name' => $m ), $metrics ), 'limit' => 100 );
		if ( array() !== $dims ) {
			$body['dimensions'] = array_map( static fn( $d ) => array( 'name' => $d ), $dims );
		}
		$data = ( new Analytics( $this->google ) )->run_realtime( $prop, $body );
		$this->audit( $p, $site, 'read.ga4_realtime', $prop );
		return array( 'site' => $site['domain'], 'property' => $prop, 'window' => 'last 30 minutes' ) + self::ga4_rows( $data );
	}

	/**
	 * THE isolation check. Returns [site row, property ref] for the caller.
	 * @return array{0:array,1:string}
	 */
	public function scope( Principal $p, array $in, string $kind ): array {
		$ref = $in['site'] ?? $in['site_id'] ?? null;
		if ( ! is_string( $ref ) && ! is_int( $ref ) ) {
			$sites = $this->tenancy->sites( $p );
			if ( 1 !== count( $sites ) ) {
				throw new CloudException( 'site_required', 'Say which site (domain). Use list_sites to see them.', 400 );
			}
			$ref = (int) $sites[0]['id'];
		}
		$site  = $this->tenancy->site( $p, $ref );
		$bound = array_column( $this->tenancy->bound( (int) $site['id'], $kind ), 'property_ref' );
		if ( array() === $bound ) {
			throw new CloudException( 'not_connected', strtoupper( $kind ) . ' is not connected for ' . $site['domain'] . ' yet. Connect it in the dashboard (Google tab).', 404 );
		}
		$asked = $in['property'] ?? null;
		if ( is_string( $asked ) && '' !== $asked ) {
			if ( ! in_array( $asked, $bound, true ) ) {
				$this->audit( $p, $site, 'read.refused', $kind . ' ' . mb_substr( $asked, 0, 200 ) );
				throw new CloudException( 'property_not_allowed', 'That property is not connected to ' . $site['domain'] . '.', 403 );
			}
			return array( $site, $asked );
		}
		usort( $bound, static fn( $a, $b ) => (int) str_starts_with( $b, 'sc-domain:' ) <=> (int) str_starts_with( $a, 'sc-domain:' ) );
		return array( $site, $bound[0] );
	}

	private function cached( string $what, string $prop, array $body, int $ttl, callable $fetch ): array {
		$key = Cache::key( $what, $prop, (string) json_encode( $body ), gmdate( 'Y-m-d' ) );
		$hit = $this->cache->get( $key );
		if ( null !== $hit ) {
			return $hit;
		}
		$data = $fetch();
		$this->cache->set( $key, $data, $ttl );
		return $data;
	}

	private function audit( Principal $p, array $site, string $action, string $detail ): void {
		Audit::log( $this->pdo, $p, $action, (int) $site['client_id'], (int) $site['id'], $detail );
	}

	private function safe_email(): string {
		try {
			return $this->google->email();
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/** [start, end] from range or start_date/end_date. $lag shifts relative ranges back. */
	private static function dates( array $in, int $lag ): array {
		$today = new \DateTimeImmutable( 'today', new \DateTimeZone( 'UTC' ) );
		if ( isset( $in['start_date'] ) || isset( $in['end_date'] ) ) {
			$s = \DateTimeImmutable::createFromFormat( '!Y-m-d', (string) ( $in['start_date'] ?? '' ), new \DateTimeZone( 'UTC' ) );
			$e = \DateTimeImmutable::createFromFormat( '!Y-m-d', (string) ( $in['end_date'] ?? $today->format( 'Y-m-d' ) ), new \DateTimeZone( 'UTC' ) );
			if ( false === $s || false === $e || $s > $e || $e > $today || $s < $today->modify( '-16 months' ) ) {
				throw new CloudException( 'invalid_dates', 'Use start_date and end_date as YYYY-MM-DD, start <= end, within the last 16 months.', 400 );
			}
			return array( $s->format( 'Y-m-d' ), $e->format( 'Y-m-d' ) );
		}
		$range = (string) ( $in['range'] ?? 'last_28_days' );
		if ( ! isset( self::RANGES[ $range ] ) ) {
			throw new CloudException( 'invalid_range', 'Range: ' . implode( ', ', array_keys( self::RANGES ) ) . ' (or start_date + end_date).', 400 );
		}
		$end = $today->modify( '-' . max( 1, $lag ) . ' days' );
		return array( $end->modify( '-' . ( self::RANGES[ $range ] - 1 ) . ' days' )->format( 'Y-m-d' ), $end->format( 'Y-m-d' ) );
	}

	private static function list_of( mixed $v ): array {
		if ( is_string( $v ) ) {
			$v = array_filter( array_map( 'trim', explode( ',', $v ) ) );
		}
		return array_values( array_filter( (array) $v, 'is_string' ) );
	}

	private static function names( mixed $v, int $max, string $what ): array {
		$list = self::list_of( $v );
		foreach ( $list as $n ) {
			if ( 1 !== preg_match( '/^[A-Za-z][A-Za-z0-9_:]{0,99}$/', $n ) ) {
				throw new CloudException( 'invalid_' . $what, 'Invalid GA4 ' . $what . ' name: ' . mb_substr( $n, 0, 60 ), 400 );
			}
		}
		if ( count( $list ) > $max ) {
			throw new CloudException( 'invalid_' . $what, "At most $max $what.", 400 );
		}
		return $list;
	}

	private static function ga4_rows( array $data ): array {
		$dh   = array_map( static fn( $h ) => (string) $h['name'], (array) ( $data['dimensionHeaders'] ?? array() ) );
		$mh   = array_map( static fn( $h ) => (string) $h['name'], (array) ( $data['metricHeaders'] ?? array() ) );
		$rows = array();
		foreach ( (array) ( $data['rows'] ?? array() ) as $r ) {
			$row = array();
			foreach ( $dh as $i => $n ) {
				$row[ $n ] = (string) ( $r['dimensionValues'][ $i ]['value'] ?? '' );
			}
			foreach ( $mh as $i => $n ) {
				$v         = (string) ( $r['metricValues'][ $i ]['value'] ?? '0' );
				$row[ $n ] = is_numeric( $v ) ? $v + 0 : $v;
			}
			$rows[] = $row;
		}
		return array( 'dimensions' => $dh, 'metrics' => $mh, 'rows' => $rows );
	}
}
