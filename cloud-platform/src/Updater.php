<?php
declare(strict_types=1);

namespace TstLicense;

/**
 * Plugin auto-update support.
 *
 * Two jobs:
 *  - update-check (POST, signed like the other endpoints): tells an active,
 *    activated site whether a newer plugin version exists and, if so, a
 *    short-lived download link bound to that license.
 *  - download (GET, streams a zip): serves the plugin zip to a site that
 *    presents a valid, unexpired download token for an active license.
 *
 * Releases live outside the web root. A JSON manifest names the current
 * version and file; publish a new one with bin/publish-release.php.
 */
final class Updater {

	public function __construct(
		private \PDO $pdo,
		private array $config,
		private array $dev_domains
	) {}

	/**
	 * POST /update-check. Returns a payload (Api signs it).
	 * Only an active, activated license is told about an update.
	 */
	public function check( string $key, string $domain, string $current_version ): array {
		// Reuse the full license + domain-activation check. Throws ApiException
		// (signed and returned) when the license is not active/activated, so an
		// unlicensed site is simply never offered an update.
		$service = new LicenseService( $this->pdo, $this->dev_domains );
		$info    = $service->validate( $key, $domain );

		$rel       = $this->manifest();
		$available = version_compare( $rel['version'], $current_version, '>' );

		$payload = array(
			'ok'               => true,
			'version'          => $rel['version'],
			'requires'         => (string) ( $rel['requires'] ?? '' ),
			'tested'           => (string) ( $rel['tested'] ?? '' ),
			'requires_php'     => (string) ( $rel['requires_php'] ?? '' ),
			'update_available' => $available,
			'package'          => $available ? $this->download_url( $key, $rel['version'] ) : '',
			'changelog'        => (string) ( $rel['changelog'] ?? '' ),
			'homepage'         => (string) ( $this->config['public_base_url'] ?? '' ),
		);
		if ( isset( $info['license'] ) ) {
			$payload['license'] = $info['license'];
		}
		return $payload;
	}

	/**
	 * GET /?download=plugin&key=&v=&exp=&sig=. Streams the zip or sends an
	 * error. This bypasses the JSON/signature envelope (it returns bytes), so
	 * it does its own validation and never reveals why beyond a status code.
	 */
	public function download(): void {
		try {
			$key = LicenseKey::normalize( (string) ( $_GET['key'] ?? '' ) );
			$ver = (string) ( $_GET['v'] ?? '' );
			$exp = (int) ( $_GET['exp'] ?? 0 );
			$sig = (string) ( $_GET['sig'] ?? '' );

			if ( null === $key || '' === $ver ) {
				$this->fail( 400, 'Bad request.' );
			}
			if ( $exp < time() ) {
				$this->fail( 410, 'Download link expired.' );
			}
			if ( ! hash_equals( $this->token( $key, $ver, $exp ), $sig ) ) {
				$this->fail( 403, 'Invalid download token.' );
			}

			$rel = $this->manifest();
			if ( ! hash_equals( (string) $rel['version'], $ver ) ) {
				$this->fail( 404, 'That version is no longer available.' );
			}

			// The license must still be active and unexpired at download time.
			$stmt = $this->pdo->prepare( 'SELECT status, expiry_date FROM licenses WHERE license_key = ? LIMIT 1' );
			$stmt->execute( array( $key ) );
			$lic = $stmt->fetch();
			if ( ! $lic
				|| 'active' !== $lic['status']
				|| ( ! empty( $lic['expiry_date'] ) && $lic['expiry_date'] < gmdate( 'Y-m-d' ) ) ) {
				$this->fail( 403, 'License is not active.' );
			}

			$file = rtrim( (string) ( $this->config['releases']['dir'] ?? '' ), '/' ) . '/' . basename( (string) $rel['file'] );
			if ( '' === (string) ( $this->config['releases']['dir'] ?? '' ) || ! is_file( $file ) ) {
				$this->fail( 404, 'Release file not found.' );
			}

			$this->stream_zip( $file );
		} catch ( \Throwable $e ) {
			log_error( 'download: ' . get_class( $e ) . ': ' . $e->getMessage() );
			$this->fail( 500, 'Server error.' );
		}
	}

	/** @return array{version:string,file:string,...} */
	private function manifest(): array {
		$path = (string) ( $this->config['releases']['manifest'] ?? '' );
		if ( '' !== $path && is_file( $path ) ) {
			$m = json_decode( (string) file_get_contents( $path ), true );
			if ( is_array( $m ) && ! empty( $m['version'] ) && ! empty( $m['file'] ) ) {
				return $m;
			}
		}
		throw new ApiException( 'no_release', 'No release is published yet.', 404 );
	}

	private function download_url( string $key, string $version ): string {
		$exp  = time() + 7200; // 2 hours: longer than the plugin's update-check cache, so a cached link is never stale when WordPress uses it.
		$base = rtrim( (string) ( $this->config['public_base_url'] ?? '' ), '/' );
		return $base . '/?download=plugin'
			. '&key=' . rawurlencode( $key )
			. '&v=' . rawurlencode( $version )
			. '&exp=' . $exp
			. '&sig=' . $this->token( $key, $version, $exp );
	}

	private function token( string $key, string $version, int $exp ): string {
		$secret = Signer::from_config()->download_token_key();
		return hash_hmac( 'sha256', $key . '|' . $version . '|' . $exp, $secret );
	}

	private function stream_zip( string $file ): void {
		if ( function_exists( 'header_remove' ) ) {
			header_remove();
		}
		http_response_code( 200 );
		header( 'Content-Type: application/zip' );
		header( 'Content-Length: ' . filesize( $file ) );
		header( 'Content-Disposition: attachment; filename="' . basename( $file ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Cache-Control: no-store' );
		readfile( $file );
		exit;
	}

	private function fail( int $status, string $message ): void {
		http_response_code( $status );
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'Cache-Control: no-store' );
		echo $message;
		exit;
	}
}
