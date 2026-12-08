<?php
declare(strict_types=1);

namespace TstLicense;

/**
 * Turns whatever the plugin sends (URL, host, host:port) into a bare,
 * lower-case host name, and decides whether it is a development site.
 */
final class Domain {
	/** Returns the normalised host, or null when the input is not a valid host. */
	public static function normalize( string $raw ): ?string {
		$value = strtolower( trim( $raw ) );
		if ( '' === $value || strlen( $value ) > 2000 ) {
			return null;
		}
		if ( 1 !== preg_match( '#^[a-z][a-z0-9+.\-]*://#', $value ) ) {
			$value = 'http://' . $value;
		}
		$host = parse_url( $value, PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === $host ) {
			return null;
		}
		$host = rtrim( trim( $host, '[]' ), '.' );

		if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return $host;
		}
		if ( 1 === preg_match( '/[^\x21-\x7e]/', $host ) ) {
			if ( ! function_exists( 'idn_to_ascii' ) ) {
				return null;
			}
			$ascii = idn_to_ascii( $host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46 );
			if ( false === $ascii ) {
				return null;
			}
			$host = strtolower( $ascii );
		}
		if ( str_starts_with( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}
		$label = '[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?';
		if ( strlen( $host ) > 253 || 1 !== preg_match( "/^$label(?:\\.$label)*$/", $host ) ) {
			return null;
		}
		return $host;
	}

	/** True for localhost, private IPs, *.test, *.local, staging.*, dev.* and the like. */
	public static function is_dev( string $host, array $rules ): bool {
		if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return false === filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		}
		if ( in_array( $host, $rules['exact'] ?? array(), true ) ) {
			return true;
		}
		foreach ( $rules['suffixes'] ?? array() as $suffix ) {
			if ( str_ends_with( $host, $suffix ) ) {
				return true;
			}
		}
		foreach ( $rules['prefixes'] ?? array() as $prefix ) {
			if ( str_starts_with( $host, $prefix ) ) {
				return true;
			}
		}
		return false;
	}
}
