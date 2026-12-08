<?php
declare(strict_types=1);

namespace TstLicense;

/**
 * HTTP layer: routing, input, rate limiting, and signing every response.
 *
 * Response shape (both success and error):
 *   {
 *     "ok": true|false, "code": "...", "message": "...", ...fields...,
 *     "signature": { "alg": "Ed25519", "kid": "...", "payload": "<base64 JSON>", "sig": "<base64>" }
 *   }
 * The top-level fields are an unsigned copy for humans and logs. Clients must
 * verify "sig" over the decoded "payload" bytes and use only that payload,
 * checking its action, license_key_hash, domain, nonce and issued_at.
 */
final class Api {
	private const ROUTES = array( 'activate', 'validate', 'deactivate', 'update-check' );

	public static function handle(): void {
		// Plugin zip download: returns bytes, not a signed JSON envelope, so it
		// is handled before the normal flow and validates itself.
		if ( isset( $_GET['download'] ) ) {
			try {
				$config = config();
				( new Updater( Db::pdo(), $config, $config['dev_domains'] ?? array() ) )->download();
			} catch ( \Throwable $e ) {
				log_error( 'download bootstrap: ' . get_class( $e ) . ': ' . $e->getMessage() );
				http_response_code( 500 );
				header( 'Content-Type: text/plain; charset=utf-8' );
				echo 'Server error.';
			}
			return;
		}

		$route   = self::route();
		$input   = array();
		$payload = array();
		$status  = 200;

		try {
			$config = config();
			$signer = Signer::from_config(); // Fail early: never answer unsigned.

			try {
				if ( ! empty( $config['require_https'] ) && ! self::is_https() ) {
					throw new ApiException( 'https_required', 'Use HTTPS.', 403 );
				}
				if ( ! in_array( $route, self::ROUTES, true ) ) {
					throw new ApiException( 'not_found', 'Unknown endpoint. Use POST /activate, /validate or /deactivate.', 404 );
				}
				if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
					throw new ApiException( 'method_not_allowed', 'Use POST.', 405 );
				}
				RateLimiter::hit( self::client_ip( $config ), (int) ( $config['rate_limit_per_minute'] ?? 60 ) );

				$input   = self::input();
				$service = new LicenseService( Db::pdo(), $config['dev_domains'] ?? array() );
				$key     = is_string( $input['license_key'] ?? null ) ? $input['license_key'] : '';
				$domain  = is_string( $input['domain'] ?? null ) ? $input['domain'] : '';
				$payload = match ( $route ) {
					'activate'     => $service->activate( $key, $domain ),
					'validate'     => $service->validate( $key, $domain ),
					'deactivate'   => $service->deactivate( $key, $domain ),
					'update-check' => ( new Updater( Db::pdo(), $config, $config['dev_domains'] ?? array() ) )
						->check( $key, $domain, is_string( $input['version'] ?? null ) ? $input['version'] : '0.0.0' ),
				};
			} catch ( ApiException $e ) {
				$status  = $e->httpStatus;
				$payload = array_merge(
					array( 'ok' => false, 'code' => $e->errorCode, 'message' => $e->getMessage() ),
					$e->extra
				);
			} catch ( \Throwable $e ) {
				log_error( $route . ': ' . get_class( $e ) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() );
				$status  = 500;
				$payload = array( 'ok' => false, 'code' => 'server_error', 'message' => 'Server error. Try again later.' );
			}

			$payload = self::envelope( $payload, $route, $input, (string) ( $config['server_id'] ?? '' ) );
			self::send( $status, $payload + array( 'signature' => $signer->sign( $payload ) ) );
		} catch ( \Throwable $e ) {
			// Config or key problem: the only unsigned answer, and it says nothing useful to an attacker.
			log_error( 'fatal: ' . get_class( $e ) . ': ' . $e->getMessage() );
			self::send( 500, array( 'ok' => false, 'code' => 'server_misconfigured', 'message' => 'Server error. Try again later.' ) );
		}
	}

	/**
	 * Binds the response to this request, so a signed answer cannot be replayed
	 * for another key, another site, another action or (with a nonce) later.
	 */
	private static function envelope( array $payload, string $route, array $input, string $server_id ): array {
		$key   = is_string( $input['license_key'] ?? null ) ? LicenseKey::normalize( $input['license_key'] ) : null;
		$nonce = is_string( $input['nonce'] ?? null ) ? $input['nonce'] : '';
		if ( 1 !== preg_match( '/^[A-Za-z0-9_\-]{8,128}$/', $nonce ) ) {
			$nonce = '';
		}
		return array_merge(
			array(
				'ok'      => false,
				'code'    => '',
				'message' => '',
			),
			$payload,
			array(
				'action'           => $route,
				'license_key_hash' => null !== $key ? hash( 'sha256', $key ) : null,
				'domain'           => $payload['domain'] ?? ( is_string( $input['domain'] ?? null ) ? Domain::normalize( $input['domain'] ) : null ),
				'nonce'            => $nonce,
				'issued_at'        => time(),
				'server'           => $server_id,
			)
		);
	}

	/** Path after the folder that holds index.php, e.g. "activate". */
	private static function route(): string {
		if ( isset( $_GET['route'] ) && is_string( $_GET['route'] ) ) {
			return trim( strtolower( $_GET['route'] ), '/' );
		}
		$path = (string) parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '/' ), PHP_URL_PATH );
		$base = rtrim( str_replace( '\\', '/', dirname( (string) ( $_SERVER['SCRIPT_NAME'] ?? '' ) ) ), '/' );
		if ( '' !== $base && str_starts_with( $path, $base ) ) {
			$path = substr( $path, strlen( $base ) );
		}
		$path = preg_replace( '#^/index\.php#', '', $path );
		return trim( strtolower( (string) $path ), '/' );
	}

	/** Accepts JSON or form-encoded bodies. */
	private static function input(): array {
		$raw = (string) file_get_contents( 'php://input', false, null, 0, 8192 );
		$ct  = strtolower( (string) ( $_SERVER['CONTENT_TYPE'] ?? '' ) );
		if ( str_contains( $ct, 'application/json' ) || ( '' !== $raw && '{' === $raw[0] ) ) {
			$data = json_decode( $raw, true );
			if ( ! is_array( $data ) ) {
				throw new ApiException( 'invalid_json', 'The request body is not valid JSON.', 400 );
			}
			return $data;
		}
		return $_POST;
	}

	private static function is_https(): bool {
		return ( ! empty( $_SERVER['HTTPS'] ) && 'off' !== strtolower( (string) $_SERVER['HTTPS'] ) )
			|| 443 === (int) ( $_SERVER['SERVER_PORT'] ?? 0 )
			|| 'https' === strtolower( (string) ( $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '' ) ); // Hostinger's proxy sets this.
	}

	private static function client_ip( array $config ): string {
		$header = $config['trusted_ip_header'] ?? null;
		if ( is_string( $header ) && ! empty( $_SERVER[ $header ] ) ) {
			$ip = trim( explode( ',', (string) $_SERVER[ $header ] )[0] );
			if ( false !== filter_var( $ip, FILTER_VALIDATE_IP ) ) {
				return $ip;
			}
		}
		return (string) ( $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0' );
	}

	private static function send( int $status, array $body ): void {
		http_response_code( $status );
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Cache-Control: no-store' );
		header( 'X-Content-Type-Options: nosniff' );
		if ( self::is_https() ) {
			header( 'Strict-Transport-Security: max-age=31536000' );
		}
		echo json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}
}
