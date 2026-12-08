<?php
declare(strict_types=1);

namespace TstLicense\Cloud;

use PDO;
use TstLicense\Db;
use TstLicense\Google\GoogleClient;

use function TstLicense\config;

/** Shared HTTP plumbing for the REST API and the MCP endpoint. */
final class Http {
	public static function is_https(): bool {
		return ( ! empty( $_SERVER['HTTPS'] ) && 'off' !== strtolower( (string) $_SERVER['HTTPS'] ) )
			|| 443 === (int) ( $_SERVER['SERVER_PORT'] ?? 0 )
			|| 'https' === strtolower( (string) ( $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '' ) );
	}

	public static function client_ip(): string {
		$header = config()['trusted_ip_header'] ?? null;
		if ( is_string( $header ) && ! empty( $_SERVER[ $header ] ) ) {
			$ip = trim( explode( ',', (string) $_SERVER[ $header ] )[0] );
			if ( false !== filter_var( $ip, FILTER_VALIDATE_IP ) ) {
				return $ip;
			}
		}
		return (string) ( $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0' );
	}

	/** The bearer token (Apache/LiteSpeed may move the header; see public/.htaccess). */
	public static function bearer(): string {
		$h = (string) ( $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '' );
		if ( '' === $h && function_exists( 'getallheaders' ) ) {
			foreach ( (array) getallheaders() as $k => $v ) {
				if ( 'authorization' === strtolower( (string) $k ) ) {
					$h = (string) $v;
				}
			}
		}
		return 1 === preg_match( '/^Bearer\s+(\S+)$/i', trim( $h ), $m ) ? $m[1] : '';
	}

	public static function principal( PDO $pdo ): ?Principal {
		$token = self::bearer();
		return '' === $token ? null : Principal::for_token( $pdo, $token );
	}

	public static function json_body(): array {
		$raw = (string) file_get_contents( 'php://input', false, null, 0, 65536 );
		if ( '' === trim( $raw ) ) {
			return array();
		}
		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) ) {
			throw new CloudException( 'invalid_json', 'The body must be JSON.', 400 );
		}
		return $data;
	}

	public static function send( int $status, array $body, array $headers = array() ): void {
		http_response_code( $status );
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Cache-Control: no-store' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		foreach ( $headers as $name => $value ) {
			header( $name . ': ' . $value );
		}
		echo json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	public static function data_service( PDO $pdo ): DataService {
		return new DataService( $pdo, new Tenancy( $pdo ), GoogleClient::from_config() );
	}
}
