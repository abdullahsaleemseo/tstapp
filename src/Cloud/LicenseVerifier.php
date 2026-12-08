<?php
declare(strict_types=1);

namespace TstLicense\Cloud;

use TstLicense\Google\CurlTransport;
use TstLicense\Google\Transport;

use function TstLicense\config;

/**
 * Proves a site is a real, licensed TST MCP install by asking the LIVE license
 * server (read-only, one-way): POST {base_url}/validate with the license key and
 * domain, then verifies the Ed25519 signature with the live server's PUBLIC key.
 *
 * Knowing the license key that is activated on a domain is the proof of
 * ownership. This server never writes to the live license system. (The live
 * /validate refreshes that activation's last-check time, exactly as the
 * installed plugin's own daily check does.)
 */
final class LicenseVerifier {
	public function __construct( private string $base_url, private string $public_key_b64, private Transport $transport ) {}

	public static function from_config(): self {
		$c = (array) ( config()['live_license'] ?? array() );
		return new self(
			rtrim( (string) ( $c['base_url'] ?? 'https://mcp.trickysofttech.com/license' ), '/' ),
			(string) ( $c['public_key'] ?? '' ),
			new CurlTransport( 15 )
		);
	}

	/** Returns null when the license is active on $domain, else the reason to show. */
	public function problem( string $license_key, string $domain ): ?string {
		$pub = base64_decode( $this->public_key_b64, true );
		if ( false === $pub || SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( $pub ) ) {
			return 'Site verification is not configured yet (live_license.public_key).';
		}
		$nonce = bin2hex( random_bytes( 12 ) );
		try {
			$response = $this->transport->request(
				'POST',
				$this->base_url . '/validate',
				array( 'Content-Type' => 'application/json' ),
				(string) json_encode( array( 'license_key' => $license_key, 'domain' => $domain, 'nonce' => $nonce ) )
			);
		} catch ( \Throwable $e ) {
			\TstLicense\log_error( 'license verify: ' . $e->getMessage() );
			return 'The license server could not be reached. Try again in a minute.';
		}

		$body = json_decode( $response['body'], true );
		$s    = is_array( $body ) ? (array) ( $body['signature'] ?? array() ) : array();
		$json = base64_decode( (string) ( $s['payload'] ?? '' ), true );
		$sig  = base64_decode( (string) ( $s['sig'] ?? '' ), true );
		if ( false === $json || false === $sig || 'Ed25519' !== ( $s['alg'] ?? '' ) || SODIUM_CRYPTO_SIGN_BYTES !== strlen( $sig )
			|| ! sodium_crypto_sign_verify_detached( $sig, $json, $pub ) ) {
			\TstLicense\log_error( 'license verify: unsigned or bad signature (HTTP ' . $response['status'] . ')' );
			return 'The license server answer could not be verified.';
		}
		$p = json_decode( $json, true );
		if ( ! is_array( $p ) || 'validate' !== ( $p['action'] ?? '' ) || $nonce !== ( $p['nonce'] ?? '' ) || $domain !== ( $p['domain'] ?? '' )
			|| ! hash_equals( hash( 'sha256', strtoupper( trim( $license_key ) ) ), (string) ( $p['license_key_hash'] ?? '' ) )
			|| abs( time() - (int) ( $p['issued_at'] ?? 0 ) ) > 600 ) {
			return 'The license server answer did not match this request.';
		}
		if ( true !== ( $p['ok'] ?? false ) ) {
			return match ( (string) ( $p['code'] ?? '' ) ) {
				'invalid_key'    => 'This license key does not exist.',
				'not_activated'  => 'This license is not activated on ' . $domain . '. Install TST MCP on the site and activate it first.',
				default          => 'The license cannot be used: ' . (string) ( $p['message'] ?? $p['code'] ?? 'unknown' ),
			};
		}
		return null;
	}
}
