<?php
declare(strict_types=1);

namespace TstLicense\Google;

/**
 * The ONE Google service account that reads every client's GSC / GA4 data.
 *
 * - The JSON key lives only on the server, outside the repository, at the path
 *   in config google.service_account_json (chmod 600). It is never sent anywhere
 *   except as a signed JWT to Google's token endpoint.
 * - Read-only scopes only. No domain-wide delegation (no "sub" claim).
 * - Access tokens (1 h) are cached in google.cache_dir with mode 600.
 */
final class ServiceAccount {
	public const SCOPES    = array(
		'https://www.googleapis.com/auth/webmasters.readonly',
		'https://www.googleapis.com/auth/analytics.readonly',
	);
	public const TOKEN_URL = 'https://oauth2.googleapis.com/token';

	private array $key;

	public function __construct( string $json_path, private Transport $transport, private string $cache_dir ) {
		if ( '' === $json_path || ! is_file( $json_path ) || ! is_readable( $json_path ) ) {
			throw new GoogleException( 'not_configured', 'Service account key not found (config google.service_account_json).', 503 );
		}
		$key = json_decode( (string) file_get_contents( $json_path ), true );
		if ( ! is_array( $key ) || ( $key['type'] ?? '' ) !== 'service_account' || empty( $key['client_email'] ) || empty( $key['private_key'] ) ) {
			throw new GoogleException( 'not_configured', 'The service account file is not a Google service account JSON key.', 503 );
		}
		$this->key = $key;
	}

	public function email(): string {
		return (string) $this->key['client_email'];
	}

	/** A valid access token, from the cache when it has more than 2 minutes left. */
	public function access_token(): string {
		$file = rtrim( $this->cache_dir, '/' ) . '/google-token-' . substr( hash( 'sha256', $this->email() ), 0, 16 ) . '.json';
		if ( is_file( $file ) ) {
			$cached = json_decode( (string) file_get_contents( $file ), true );
			if ( is_array( $cached ) && ( $cached['expires_at'] ?? 0 ) > time() + 120 && is_string( $cached['token'] ?? null ) ) {
				return $cached['token'];
			}
		}

		$response = $this->transport->request(
			'POST',
			self::TOKEN_URL,
			array( 'Content-Type' => 'application/x-www-form-urlencoded' ),
			http_build_query(
				array(
					'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
					'assertion'  => $this->jwt( time() ),
				)
			)
		);
		$data = json_decode( $response['body'], true );
		if ( 200 !== $response['status'] || ! is_array( $data ) || empty( $data['access_token'] ) ) {
			\TstLicense\log_error( 'google token: HTTP ' . $response['status'] . ' ' . substr( $response['body'], 0, 300 ) );
			throw new GoogleException( 'auth_failed', 'Google refused the service account sign-in.', 502 );
		}

		if ( is_dir( $this->cache_dir ) || @mkdir( $this->cache_dir, 0700, true ) ) {
			$tmp = $file . '.' . bin2hex( random_bytes( 4 ) );
			if ( false !== @file_put_contents( $tmp, json_encode( array( 'token' => $data['access_token'], 'expires_at' => time() + (int) ( $data['expires_in'] ?? 3600 ) ) ) ) ) {
				@chmod( $tmp, 0600 );
				@rename( $tmp, $file );
			}
		}
		return (string) $data['access_token'];
	}

	/** RS256-signed JWT assertion for the token endpoint. */
	public function jwt( int $now ): string {
		$b64    = static fn( string $s ): string => rtrim( strtr( base64_encode( $s ), '+/', '-_' ), '=' );
		$header = $b64( json_encode( array( 'alg' => 'RS256', 'typ' => 'JWT', 'kid' => (string) ( $this->key['private_key_id'] ?? '' ) ) ) );
		$claims = $b64(
			json_encode(
				array(
					'iss'   => $this->email(),
					'scope' => implode( ' ', self::SCOPES ),
					'aud'   => self::TOKEN_URL,
					'iat'   => $now,
					'exp'   => $now + 3600,
				)
			)
		);
		$pkey = openssl_pkey_get_private( (string) $this->key['private_key'] );
		if ( false === $pkey || ! openssl_sign( $header . '.' . $claims, $signature, $pkey, OPENSSL_ALGO_SHA256 ) ) {
			throw new GoogleException( 'not_configured', 'The service account private key cannot be used.', 503 );
		}
		return $header . '.' . $claims . '.' . $b64( $signature );
	}
}
