<?php
declare(strict_types=1);

namespace TstLicense;

/**
 * Ed25519 response signing (libsodium, built into PHP 7.2+).
 *
 * The signed bytes are the exact JSON string carried, base64-encoded, in
 * signature.payload. A client verifies the signature over those bytes and
 * then trusts only the decoded payload, never the unsigned copy beside it.
 */
final class Signer {
	public const ALG = 'Ed25519';

	private string $secret_key;
	private string $public_key;

	public function __construct( string $private_key_path, string $public_key_path ) {
		$secret = self::read_key( $private_key_path, SODIUM_CRYPTO_SIGN_SECRETKEYBYTES );
		$public = sodium_crypto_sign_publickey_from_secretkey( $secret );
		if ( is_file( $public_key_path ) && ! hash_equals( self::read_key( $public_key_path, SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES ), $public ) ) {
			throw new \RuntimeException( 'public.key does not belong to private.key.' );
		}
		$this->secret_key = $secret;
		$this->public_key = $public;
	}

	public static function from_config(): self {
		$c = config()['signing'];
		return new self( $c['private_key_path'], $c['public_key_path'] );
	}

	/**
	 * A server-only HMAC key derived from the signing secret, used to sign
	 * short-lived plugin download links. Never leaves the server and needs no
	 * extra config: it is bound to the same key pair the responses are signed with.
	 */
	public function download_token_key(): string {
		return hash_hmac( 'sha256', 'tst-mcp-download-v1', $this->secret_key, true );
	}

	/** Short id of a public key, so keys can be rotated later. */
	public static function key_id( string $public_key_raw ): string {
		return substr( hash( 'sha256', $public_key_raw ), 0, 16 );
	}

	/**
	 * @return array{alg:string,kid:string,payload:string,sig:string}
	 */
	public function sign( array $payload ): array {
		$json = json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
		return array(
			'alg'     => self::ALG,
			'kid'     => self::key_id( $this->public_key ),
			'payload' => base64_encode( $json ),
			'sig'     => base64_encode( sodium_crypto_sign_detached( $json, $this->secret_key ) ),
		);
	}

	/** Reference verifier (the plugin does the same with the embedded public key). */
	public static function verify( array $signature, string $public_key_b64 ): ?array {
		$public = base64_decode( $public_key_b64, true );
		$json   = base64_decode( (string) ( $signature['payload'] ?? '' ), true );
		$sig    = base64_decode( (string) ( $signature['sig'] ?? '' ), true );
		if ( false === $public || false === $json || false === $sig
			|| SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( $public ) || SODIUM_CRYPTO_SIGN_BYTES !== strlen( $sig )
			|| ( $signature['alg'] ?? '' ) !== self::ALG
			|| ! sodium_crypto_sign_verify_detached( $sig, $json, $public ) ) {
			return null;
		}
		$data = json_decode( $json, true );
		return is_array( $data ) ? $data : null;
	}

	private static function read_key( string $path, int $bytes ): string {
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			throw new \RuntimeException( "Signing key not found or not readable: $path (run bin/generate-keypair.php)." );
		}
		$raw = base64_decode( trim( (string) file_get_contents( $path ) ), true );
		if ( false === $raw || strlen( $raw ) !== $bytes ) {
			throw new \RuntimeException( "Signing key file is invalid: $path" );
		}
		return $raw;
	}
}
