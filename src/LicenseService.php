<?php
declare(strict_types=1);

namespace TstLicense;

use PDO;

/**
 * License rules: activate, validate, deactivate, and the stale-slot cleanup.
 *
 * Every method returns the payload of a successful response or throws an
 * ApiException; the HTTP layer signs both.
 */
final class LicenseService {
	public function __construct( private PDO $pdo, private array $dev_rules ) {}

	/**
	 * Adds $domain to the license. The license row is locked (SELECT ... FOR
	 * UPDATE) for the whole check-and-insert, so two sites racing for the last
	 * slot are served one after the other and only one of them gets it.
	 */
	public function activate( string $raw_key, string $raw_domain ): array {
		[ $key, $domain ] = $this->input( $raw_key, $raw_domain );
		$is_dev           = Domain::is_dev( $domain, $this->dev_rules );

		$this->pdo->beginTransaction();
		try {
			$license = $this->find_license( $key, true );
			$this->assert_usable( $license );

			$existing = $this->find_activation( (int) $license['id'], $domain );
			if ( null !== $existing ) {
				$this->touch( (int) $existing['id'] );
				$code    = 'already_active';
				$message = 'This site is already activated.';
			} else {
				$used = $this->used_slots( (int) $license['id'] );
				if ( ! $is_dev && $used >= (int) $license['site_limit'] ) {
					throw new ApiException(
						'limit_reached',
						sprintf( 'limit reached (%d/%d)', $used, (int) $license['site_limit'] ),
						409,
						array( 'license' => $this->license_info( $license, $used ) )
					);
				}
				$this->pdo->prepare(
					'INSERT INTO activations (license_id, domain, is_dev, activated_at, last_check_at)
					 VALUES (?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())'
				)->execute( array( (int) $license['id'], $domain, $is_dev ? 1 : 0 ) );
				$code    = 'activated';
				$message = $is_dev ? 'Development site activated (does not use a slot).' : 'Site activated.';
			}
			$used = $this->used_slots( (int) $license['id'] );
			$this->pdo->commit();
		} catch ( \Throwable $e ) {
			$this->rollback();
			throw $e;
		}

		return array(
			'ok'       => true,
			'code'     => $code,
			'message'  => $message,
			'domain'   => $domain,
			'dev_site' => $is_dev,
			'license'  => $this->license_info( $license, $used ),
		);
	}

	/** Reports the license state for $domain and records the check. */
	public function validate( string $raw_key, string $raw_domain ): array {
		[ $key, $domain ] = $this->input( $raw_key, $raw_domain );
		$license          = $this->find_license( $key, false );
		$activation       = $this->find_activation( (int) $license['id'], $domain );
		if ( null !== $activation ) {
			$this->touch( (int) $activation['id'] );
		}
		$license = $this->refresh_expiry( $license );
		$used    = $this->used_slots( (int) $license['id'] );
		$info    = $this->license_info( $license, $used );

		if ( 'active' !== $license['status'] ) {
			throw new ApiException( 'license_' . $license['status'], $this->status_message( $license['status'] ), 403, array( 'domain' => $domain, 'activated' => null !== $activation, 'license' => $info ) );
		}
		if ( null === $activation ) {
			throw new ApiException( 'not_activated', 'This site is not activated for this license.', 403, array( 'domain' => $domain, 'activated' => false, 'license' => $info ) );
		}
		return array(
			'ok'        => true,
			'code'      => 'valid',
			'message'   => 'License is active for this site.',
			'domain'    => $domain,
			'activated' => true,
			'dev_site'  => (bool) $activation['is_dev'],
			'license'   => $info,
		);
	}

	/** Removes $domain from the license, freeing its slot. Works for any license status. */
	public function deactivate( string $raw_key, string $raw_domain ): array {
		[ $key, $domain ] = $this->input( $raw_key, $raw_domain );
		$license          = $this->find_license( $key, false );
		$stmt             = $this->pdo->prepare( 'DELETE FROM activations WHERE license_id = ? AND domain = ?' );
		$stmt->execute( array( (int) $license['id'], $domain ) );
		$removed = $stmt->rowCount() > 0;
		$used    = $this->used_slots( (int) $license['id'] );
		return array(
			'ok'      => true,
			'code'    => $removed ? 'deactivated' : 'not_activated',
			'message' => $removed ? 'Site deactivated; its slot is free.' : 'This site was not activated.',
			'domain'  => $domain,
			'license' => $this->license_info( $this->refresh_expiry( $license ), $used ),
		);
	}

	/**
	 * Cron: frees slots of sites that have not checked in for $days days, and
	 * marks overdue licenses as expired. Returns counts.
	 */
	public function cleanup( int $days ): array {
		$stmt = $this->pdo->prepare(
			'DELETE FROM activations WHERE COALESCE(last_check_at, activated_at) < UTC_TIMESTAMP() - INTERVAL ? DAY'
		);
		$stmt->execute( array( max( 1, $days ) ) );
		$freed   = $stmt->rowCount();
		$expired = $this->pdo->exec(
			"UPDATE licenses SET status = 'expired' WHERE status = 'active' AND expiry_date IS NOT NULL AND expiry_date < UTC_DATE()"
		);
		return array( 'stale_activations_removed' => $freed, 'licenses_expired' => (int) $expired );
	}

	// ----------------------------------------------------------------------

	/** @return array{0:string,1:string} */
	private function input( string $raw_key, string $raw_domain ): array {
		$key = LicenseKey::normalize( $raw_key );
		if ( null === $key ) {
			throw new ApiException( 'invalid_key', 'License key not found.', 404 );
		}
		$domain = Domain::normalize( $raw_domain );
		if ( null === $domain ) {
			throw new ApiException( 'invalid_domain', 'The domain is missing or not valid.', 400 );
		}
		return array( $key, $domain );
	}

	private function find_license( string $key, bool $lock ): array {
		$stmt = $this->pdo->prepare( 'SELECT * FROM licenses WHERE license_key = ?' . ( $lock ? ' FOR UPDATE' : '' ) );
		$stmt->execute( array( $key ) );
		$row = $stmt->fetch();
		if ( ! $row ) {
			throw new ApiException( 'invalid_key', 'License key not found.', 404 );
		}
		return $row;
	}

	/** Marks an active license past its expiry date as expired. */
	private function refresh_expiry( array $license ): array {
		if ( 'active' === $license['status'] && null !== $license['expiry_date'] && $license['expiry_date'] < gmdate( 'Y-m-d' ) ) {
			$this->pdo->prepare( "UPDATE licenses SET status = 'expired' WHERE id = ? AND status = 'active'" )->execute( array( (int) $license['id'] ) );
			$license['status'] = 'expired';
		}
		return $license;
	}

	private function assert_usable( array $license ): void {
		$license = $this->refresh_expiry( $license );
		if ( 'active' !== $license['status'] ) {
			if ( $this->pdo->inTransaction() ) {
				$this->pdo->commit(); // Keep the expired flag written by refresh_expiry().
			}
			throw new ApiException( 'license_' . $license['status'], $this->status_message( $license['status'] ), 403, array( 'license' => $this->license_info( $license, $this->used_slots( (int) $license['id'] ) ) ) );
		}
	}

	private function status_message( string $status ): string {
		return match ( $status ) {
			'pending'   => 'This license is waiting for payment approval.',
			'suspended' => 'This license is suspended.',
			'expired'   => 'This license has expired.',
			'cancelled' => 'This license has been cancelled.',
			default     => 'This license cannot be used.',
		};
	}

	private function find_activation( int $license_id, string $domain ): ?array {
		$stmt = $this->pdo->prepare( 'SELECT * FROM activations WHERE license_id = ? AND domain = ?' );
		$stmt->execute( array( $license_id, $domain ) );
		$row = $stmt->fetch();
		return $row ?: null;
	}

	/** Slots in use: activations that are not development sites. */
	private function used_slots( int $license_id ): int {
		$stmt = $this->pdo->prepare( 'SELECT COUNT(*) FROM activations WHERE license_id = ? AND is_dev = 0' );
		$stmt->execute( array( $license_id ) );
		return (int) $stmt->fetchColumn();
	}

	private function touch( int $activation_id ): void {
		$this->pdo->prepare( 'UPDATE activations SET last_check_at = UTC_TIMESTAMP() WHERE id = ?' )->execute( array( $activation_id ) );
	}

	private function license_info( array $license, int $used ): array {
		return array(
			'status'      => $license['status'],
			'plan'        => $license['plan'],
			'expiry_date' => $license['expiry_date'],
			'site_limit'  => (int) $license['site_limit'],
			'sites_used'  => $used,
		);
	}

	private function rollback(): void {
		if ( $this->pdo->inTransaction() ) {
			$this->pdo->rollBack();
		}
	}
}
