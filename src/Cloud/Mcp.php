<?php
declare(strict_types=1);

namespace TstLicense\Cloud;

use TstLicense\ApiException;
use TstLicense\Db;
use TstLicense\Google\GoogleException;
use TstLicense\RateLimiter;

use function TstLicense\config;
use function TstLicense\log_error;

/**
 * MCP server (Streamable HTTP, JSON responses): POST /mcp
 * Authorization: Bearer tstc_...  (a dashboard API token)
 *
 * Connect it as a SECOND connector next to the site's own TST MCP connector.
 * Tools only read Google data of the token's own clients.
 */
final class Mcp {
	private const VERSIONS = array( '2025-06-18', '2025-03-26', '2024-11-05' );

	public static function handle(): void {
		$method = (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' );
		if ( 'POST' !== $method ) {
			// No server-initiated stream: GET is not offered (spec allows 405).
			Http::send( 405, array( 'error' => 'Use POST.' ), array( 'Allow' => 'POST' ) );
			return;
		}
		try {
			if ( ! empty( config()['require_https'] ) && ! Http::is_https() ) {
				Http::send( 403, self::error( null, -32000, 'Use HTTPS.' ) );
				return;
			}
			$pdo = Db::pdo();
			try {
				RateLimiter::hit( 'mcp|' . Http::client_ip(), (int) ( config()['rate_limit_per_minute'] ?? 60 ) );
			} catch ( ApiException $e ) {
				Http::send( 429, self::error( null, -32000, 'Too many requests. Wait a minute.' ) );
				return;
			}
			$who = Http::principal( $pdo );
			if ( null === $who ) {
				Http::send( 401, self::error( null, -32001, 'Unauthorized: send Authorization: Bearer <token> from the TST MCP dashboard.' ), array( 'WWW-Authenticate' => 'Bearer realm="tst-cloud"' ) );
				return;
			}
			try {
				$msg = Http::json_body();
			} catch ( CloudException $e ) {
				Http::send( 400, self::error( null, -32700, 'Parse error.' ) );
				return;
			}
			if ( array_is_list( $msg ) && array() !== $msg ) {
				$out = array();
				foreach ( $msg as $one ) {
					$r = is_array( $one ) ? self::dispatch( $who, $one ) : self::error( null, -32600, 'Invalid request.' );
					if ( null !== $r ) {
						$out[] = $r;
					}
				}
				array() === $out ? self::accepted() : Http::send( 200, $out );
				return;
			}
			$r = self::dispatch( $who, $msg );
			null === $r ? self::accepted() : Http::send( 200, $r );
		} catch ( \Throwable $e ) {
			log_error( 'mcp: ' . get_class( $e ) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() );
			Http::send( 500, self::error( null, -32603, 'Internal error.' ) );
		}
	}

	/** One JSON-RPC message. Null for notifications / responses (nothing to send). */
	public static function dispatch( Principal $who, array $msg ): ?array {
		$id     = $msg['id'] ?? null;
		$method = $msg['method'] ?? null;
		if ( ! is_string( $method ) ) {
			return array_key_exists( 'result', $msg ) || array_key_exists( 'error', $msg ) ? null : self::error( $id, -32600, 'Invalid request.' );
		}
		if ( ! array_key_exists( 'id', $msg ) ) {
			return null; // Notification (e.g. notifications/initialized).
		}
		$params = is_array( $msg['params'] ?? null ) ? $msg['params'] : array();
		switch ( $method ) {
			case 'initialize':
				$asked = (string) ( $params['protocolVersion'] ?? '' );
				return self::result(
					$id,
					array(
						'protocolVersion' => in_array( $asked, self::VERSIONS, true ) ? $asked : self::VERSIONS[0],
						'capabilities'    => array( 'tools' => array( 'listChanged' => false ) ),
						'serverInfo'      => array( 'name' => 'tst-mcp-cloud', 'title' => 'TST MCP Cloud (Search Console + GA4)', 'version' => '0.1.0' ),
						'instructions'    => 'Reads Google Search Console and GA4 data for the sites in this TST MCP account. Call list_sites first. '
							. 'Immediate: URL inspection, GA4 realtime. Not immediate: Search Console clicks/rankings lag 2-3 days, and SEO changes take weeks to show.',
					)
				);
			case 'ping':
				return self::result( $id, new \stdClass() );
			case 'tools/list':
				return self::result( $id, array( 'tools' => self::tools() ) );
			case 'tools/call':
				return self::result( $id, self::call( $who, (string) ( $params['name'] ?? '' ), is_array( $params['arguments'] ?? null ) ? $params['arguments'] : array() ) );
			default:
				return self::error( $id, -32601, 'Method not found: ' . mb_substr( $method, 0, 60 ) );
		}
	}

	private static function call( Principal $who, string $name, array $args ): array {
		$map = array( 'list_sites' => 'list_sites', 'gsc_performance' => 'gsc_performance', 'url_inspect' => 'url_inspect', 'ga4_report' => 'ga4_report', 'ga4_realtime' => 'ga4_realtime' );
		if ( ! isset( $map[ $name ] ) ) {
			return self::tool_error( 'Unknown tool: ' . mb_substr( $name, 0, 60 ) );
		}
		try {
			$data = Http::data_service( Db::pdo() );
			$out  = 'list_sites' === $name ? $data->list_sites( $who ) : $data->{ $map[ $name ] }( $who, $args );
			return array(
				'content'           => array( array( 'type' => 'text', 'text' => (string) json_encode( $out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) ) ),
				'structuredContent' => $out,
				'isError'           => false,
			);
		} catch ( CloudException $e ) {
			return self::tool_error( $e->getMessage() . ' (' . $e->errorCode . ')' );
		} catch ( GoogleException $e ) {
			return self::tool_error( $e->getMessage() . ' (google_' . $e->reason . ')' );
		}
	}

	public static function tools(): array {
		$site  = array( 'type' => 'string', 'description' => 'Site domain, e.g. example.com (from list_sites). Optional when the account has one site.' );
		$range = array( 'type' => 'string', 'enum' => array( 'last_7_days', 'last_28_days', 'last_90_days', 'last_6_months', 'last_12_months', 'last_16_months' ), 'description' => 'Relative date range (default last_28_days). Or give start_date and end_date.' );
		$date  = array( 'type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}$' );
		$ro    = array( 'readOnlyHint' => true, 'destructiveHint' => false, 'openWorldHint' => true );
		return array(
			array(
				'name'        => 'list_sites',
				'title'       => 'List sites',
				'description' => 'Sites in this TST MCP account and which Search Console / GA4 properties are connected.',
				'inputSchema' => array( 'type' => 'object', 'properties' => new \stdClass() ),
				'annotations' => $ro,
			),
			array(
				'name'        => 'gsc_performance',
				'title'       => 'Search Console performance',
				'description' => 'Clicks, impressions, CTR and average position from Google Search Console, grouped by dimensions. Data lags 2-3 days.',
				'inputSchema' => array(
					'type'       => 'object',
					'properties' => array(
						'site'       => $site,
						'range'      => $range,
						'start_date' => $date,
						'end_date'   => $date,
						'dimensions' => array( 'type' => 'array', 'items' => array( 'type' => 'string', 'enum' => array( 'query', 'page', 'country', 'device', 'date', 'searchAppearance' ) ), 'maxItems' => 4, 'description' => 'Default ["query"].' ),
						'filters'    => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'dimension'  => array( 'type' => 'string', 'enum' => array( 'query', 'page', 'country', 'device', 'searchAppearance' ) ),
									'operator'   => array( 'type' => 'string', 'enum' => array( 'equals', 'notEquals', 'contains', 'notContains', 'includingRegex', 'excludingRegex' ) ),
									'expression' => array( 'type' => 'string' ),
								),
								'required'   => array( 'dimension', 'expression' ),
							),
						),
						'row_limit'  => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 1000 ),
						'type'       => array( 'type' => 'string', 'enum' => array( 'web', 'image', 'video', 'news', 'discover', 'googleNews' ) ),
					),
				),
				'annotations' => $ro,
			),
			array(
				'name'        => 'url_inspect',
				'title'       => 'Inspect URL in Google',
				'description' => 'Google\'s index status for one URL of the site (indexed?, canonical, last crawl, mobile, rich results). Immediate.',
				'inputSchema' => array( 'type' => 'object', 'properties' => array( 'site' => $site, 'url' => array( 'type' => 'string', 'description' => 'Full URL on the site.' ) ), 'required' => array( 'url' ) ),
				'annotations' => $ro,
			),
			array(
				'name'        => 'ga4_report',
				'title'       => 'GA4 report',
				'description' => 'Google Analytics 4 report: GA4 metric and dimension API names, e.g. metrics ["sessions","totalUsers","conversions"], dimensions ["date","sessionDefaultChannelGroup","landingPage"].',
				'inputSchema' => array(
					'type'       => 'object',
					'properties' => array(
						'site'       => $site,
						'range'      => $range,
						'start_date' => $date,
						'end_date'   => $date,
						'metrics'    => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'maxItems' => 10 ),
						'dimensions' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'maxItems' => 9 ),
						'row_limit'  => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 1000 ),
					),
				),
				'annotations' => $ro,
			),
			array(
				'name'        => 'ga4_realtime',
				'title'       => 'GA4 realtime',
				'description' => 'Active users in the last 30 minutes (GA4 realtime). Immediate.',
				'inputSchema' => array(
					'type'       => 'object',
					'properties' => array(
						'site'       => $site,
						'metrics'    => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => 'Default ["activeUsers"].' ),
						'dimensions' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => 'e.g. ["unifiedScreenName"] or ["country"].' ),
					),
				),
				'annotations' => $ro,
			),
		);
	}

	private static function accepted(): void {
		http_response_code( 202 );
	}

	private static function result( mixed $id, mixed $result ): array {
		return array( 'jsonrpc' => '2.0', 'id' => $id, 'result' => $result );
	}

	private static function error( mixed $id, int $code, string $message ): array {
		return array( 'jsonrpc' => '2.0', 'id' => $id, 'error' => array( 'code' => $code, 'message' => $message ) );
	}

	private static function tool_error( string $message ): array {
		return array( 'content' => array( array( 'type' => 'text', 'text' => $message ) ), 'isError' => true );
	}
}
