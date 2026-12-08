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
 * REST API: /api/v1/...  (Authorization: Bearer tstc_...)
 *
 *   GET|POST /api/v1/sites
 *   POST     /api/v1/gsc/performance   {site, range|start_date+end_date, dimensions, filters, row_limit, type}
 *   POST     /api/v1/gsc/url-inspect   {site, url}
 *   POST     /api/v1/ga4/report        {site, range|start_date+end_date, metrics, dimensions, row_limit}
 *   POST     /api/v1/ga4/realtime      {site, metrics, dimensions}
 */
final class Api {
	public static function handle( string $path ): void {
		try {
			if ( ! empty( config()['require_https'] ) && ! Http::is_https() ) {
				throw new CloudException( 'https_required', 'Use HTTPS.', 403 );
			}
			$pdo = Db::pdo();
			try {
				RateLimiter::hit( 'api|' . Http::client_ip(), (int) ( config()['rate_limit_per_minute'] ?? 60 ) );
			} catch ( ApiException $e ) {
				throw new CloudException( 'rate_limited', 'Too many requests. Wait a minute.', 429 );
			}
			$who = Http::principal( $pdo );
			if ( null === $who ) {
				Http::send( 401, array( 'ok' => false, 'code' => 'unauthorized', 'message' => 'Send Authorization: Bearer <token> (create one in the dashboard).' ), array( 'WWW-Authenticate' => 'Bearer realm="tst-cloud"' ) );
				return;
			}
			$route  = trim( substr( $path, strlen( '/api/v1' ) ), '/' );
			$method = (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' );
			$data   = Http::data_service( $pdo );
			if ( 'sites' === $route ) {
				Http::send( 200, array( 'ok' => true ) + $data->list_sites( $who ) );
				return;
			}
			$routes = array( 'gsc/performance' => 'gsc_performance', 'gsc/url-inspect' => 'url_inspect', 'ga4/report' => 'ga4_report', 'ga4/realtime' => 'ga4_realtime' );
			if ( ! isset( $routes[ $route ] ) ) {
				throw new CloudException( 'not_found', 'Unknown endpoint.', 404 );
			}
			if ( 'POST' !== $method ) {
				throw new CloudException( 'method_not_allowed', 'Use POST with a JSON body.', 405 );
			}
			Http::send( 200, array( 'ok' => true ) + $data->{ $routes[ $route ] }( $who, Http::json_body() ) );
		} catch ( CloudException $e ) {
			Http::send( $e->httpStatus, array( 'ok' => false, 'code' => $e->errorCode, 'message' => $e->getMessage() ) );
		} catch ( GoogleException $e ) {
			Http::send( $e->httpStatus, array( 'ok' => false, 'code' => 'google_' . $e->reason, 'message' => $e->getMessage() ) );
		} catch ( \Throwable $e ) {
			log_error( 'cloud api ' . $path . ': ' . get_class( $e ) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() );
			Http::send( 500, array( 'ok' => false, 'code' => 'server_error', 'message' => 'Server error. Try again later.' ) );
		}
	}
}
