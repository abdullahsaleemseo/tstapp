<?php
declare(strict_types=1);

namespace TstLicense;

/**
 * License keys (TST-XXXX-XXXX-XXXX) and plans.
 */
final class LicenseKey {
	/** No 0/O or 1/I, so keys can be read out and typed without mistakes. */
	private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

	/** Sites per plan; 'custom' is set by hand for each license. */
	public const PLANS = array(
		'basic'    => 1,
		'standard' => 5,
		'premium'  => 25,
		'custom'   => null,
	);

	public static function generate(): string {
		$groups = array();
		for ( $g = 0; $g < 3; $g++ ) {
			$group = '';
			for ( $i = 0; $i < 4; $i++ ) {
				$group .= self::ALPHABET[ random_int( 0, strlen( self::ALPHABET ) - 1 ) ];
			}
			$groups[] = $group;
		}
		return 'TST-' . implode( '-', $groups );
	}

	/** Upper-cases and trims user input; null when it is not a well-formed key. */
	public static function normalize( string $key ): ?string {
		$key = strtoupper( trim( $key ) );
		return 1 === preg_match( '/^TST-[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4}$/', $key ) ? $key : null;
	}

	/**
	 * Site limit for a plan. $custom_limit is required for 'custom' and ignored otherwise.
	 */
	public static function site_limit( string $plan, ?int $custom_limit = null ): int {
		if ( ! array_key_exists( $plan, self::PLANS ) ) {
			throw new \InvalidArgumentException( "Unknown plan '$plan'. Use: " . implode( ', ', array_keys( self::PLANS ) ) );
		}
		if ( 'custom' === $plan ) {
			if ( null === $custom_limit || $custom_limit < 1 ) {
				throw new \InvalidArgumentException( "Plan 'custom' needs a site limit of 1 or more." );
			}
			return $custom_limit;
		}
		return self::PLANS[ $plan ];
	}
}
