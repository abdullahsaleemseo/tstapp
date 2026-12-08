<?php
declare(strict_types=1);

namespace TstLicense\Admin;

use PDO;
use TstLicense\LicenseKey;

/**
 * Everything the admin panel changes. Validates on the server, writes in
 * transactions where several rows change, and records each change in
 * admin_audit. Bad input throws \InvalidArgumentException with a message
 * that is safe to show.
 */
final class LicenseAdmin {
	public const STATUSES = array( 'pending', 'active', 'suspended', 'expired', 'cancelled' );
	public const METHODS  = array( 'bank' => 'Bank transfer', 'jazzcash' => 'JazzCash', 'easypaisa' => 'Easypaisa', 'paypal' => 'PayPal', 'card' => 'Card', 'crypto' => 'Crypto', 'other' => 'Other' );

	public function __construct( private PDO $pdo, private int $admin_id ) {}

	// ------------------------------------------------------------------ reads

	public function license( int $id ): array {
		$stmt = $this->pdo->prepare( 'SELECT * FROM licenses WHERE id = ?' );
		$stmt->execute( array( $id ) );
		$row = $stmt->fetch();
		if ( ! $row ) {
			throw new \InvalidArgumentException( 'License not found.' );
		}
		return $row;
	}

	public function activations( int $license_id ): array {
		$stmt = $this->pdo->prepare( 'SELECT * FROM activations WHERE license_id = ? ORDER BY is_dev, activated_at' );
		$stmt->execute( array( $license_id ) );
		return $stmt->fetchAll();
	}

	public function payments_for( int $license_id ): array {
		$stmt = $this->pdo->prepare( 'SELECT * FROM payments WHERE license_id = ? ORDER BY id DESC' );
		$stmt->execute( array( $license_id ) );
		return $stmt->fetchAll();
	}

	public function audit_for( int $license_id ): array {
		$stmt = $this->pdo->prepare( 'SELECT a.*, u.username FROM admin_audit a LEFT JOIN admin_users u ON u.id = a.admin_id WHERE a.license_id = ? ORDER BY a.id DESC LIMIT 50' );
		$stmt->execute( array( $license_id ) );
		return $stmt->fetchAll();
	}

	public function payment( int $id ): array {
		$stmt = $this->pdo->prepare(
			'SELECT p.*, l.license_key, l.plan, l.site_limit, l.status AS license_status, l.expiry_date, l.customer_name, l.customer_email, u.username AS reviewer
			 FROM payments p JOIN licenses l ON l.id = p.license_id LEFT JOIN admin_users u ON u.id = p.reviewed_by WHERE p.id = ?'
		);
		$stmt->execute( array( $id ) );
		$row = $stmt->fetch();
		if ( ! $row ) {
			throw new \InvalidArgumentException( 'Payment not found.' );
		}
		return $row;
	}

	// ----------------------------------------------------------------- writes

	/**
	 * Creates a license (and optionally its first payment). Returns the new id.
	 *
	 * @param array $in name, email, plan, site_limit, expiry (1m|1y|custom|none), expiry_date, activate (bool),
	 *                  payment_method, payment_note
	 */
	public function create( array $in, ?string $proof_file ): int {
		$name  = $this->text( $in['name'] ?? '', 190, 'Customer name', true );
		$email = $this->email( $in['email'] ?? '' );
		$plan  = (string) ( $in['plan'] ?? '' );
		$limit = $this->site_limit( $plan, $in['site_limit'] ?? '' );
		$exp   = $this->expiry_from_choice( (string) ( $in['expiry'] ?? '' ), (string) ( $in['expiry_date'] ?? '' ), today() );

		$method = trim( (string) ( $in['payment_method'] ?? '' ) );
		$note   = $this->text( $in['payment_note'] ?? '', 2000, 'Payment note', false );
		if ( '' !== $method && ! isset( self::METHODS[ $method ] ) ) {
			throw new \InvalidArgumentException( 'Choose a payment method from the list.' );
		}
		if ( '' === $method && ( null !== $proof_file || '' !== $note ) ) {
			throw new \InvalidArgumentException( 'Choose the payment method for the screenshot or note.' );
		}
		$status = ! empty( $in['activate'] ) ? 'active' : 'pending';

		$this->pdo->beginTransaction();
		try {
			for ( $try = 0; ; $try++ ) {
				$key = LicenseKey::generate();
				try {
					$this->pdo->prepare(
						'INSERT INTO licenses (license_key, plan, site_limit, expiry_date, status, customer_name, customer_email, created_at)
						 VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())'
					)->execute( array( $key, $plan, $limit, $exp, $status, $name, $email ) );
					break;
				} catch ( \PDOException $e ) {
					if ( '23000' !== $e->getCode() || $try >= 5 ) {
						throw $e; // 23000: the random key already exists, try another.
					}
				}
			}
			$id = (int) $this->pdo->lastInsertId();
			$this->audit( $id, 'create', "$key, $plan ($limit sites), expiry " . ( $exp ?? 'never' ) . ", $status" );
			if ( '' !== $method ) {
				$this->insert_payment( $id, $method, $note, $proof_file, 'active' === $status ? 'approved' : 'pending' );
			}
			$this->pdo->commit();
		} catch ( \Throwable $e ) {
			$this->pdo->rollBack();
			throw $e;
		}
		return $id;
	}

	/** Edits customer, plan, limit and expiry. */
	public function update( int $id, array $in ): void {
		$l     = $this->license( $id );
		$name  = $this->text( $in['name'] ?? '', 190, 'Customer name', true );
		$email = $this->email( $in['email'] ?? '' );
		$plan  = (string) ( $in['plan'] ?? '' );
		$limit = $this->site_limit( $plan, $in['site_limit'] ?? '' );
		$exp   = ! empty( $in['no_expiry'] ) ? null : $this->date( (string) ( $in['expiry_date'] ?? '' ), 'Expiry date' );
		$this->pdo->prepare( 'UPDATE licenses SET customer_name = ?, customer_email = ?, plan = ?, site_limit = ?, expiry_date = ? WHERE id = ?' )
			->execute( array( $name, $email, $plan, $limit, $exp, $id ) );
		// A new future expiry brings an expired license back.
		if ( 'expired' === $l['status'] && ( null === $exp || $exp >= today() ) ) {
			$this->pdo->prepare( "UPDATE licenses SET status = 'active' WHERE id = ?" )->execute( array( $id ) );
		}
		$this->audit( $id, 'update', "$plan ($limit sites), expiry " . ( $exp ?? 'never' ) . ", $email" );
	}

	/** Sets active. Refuses when the expiry date has passed (extend it first). */
	public function activate( int $id ): void {
		$l = $this->license( $id );
		if ( null !== $l['expiry_date'] && $l['expiry_date'] < today() ) {
			throw new \InvalidArgumentException( 'The expiry date (' . $l['expiry_date'] . ') has passed. Extend it first; extending also activates the license.' );
		}
		$this->set_status( $id, 'active' );
	}

	/** Kill switch, reversible: activations are kept, every check answers "suspended". */
	public function suspend( int $id ): void {
		$this->license( $id );
		$this->set_status( $id, 'suspended' );
	}

	/** Kill switch, final: status cancelled and every activated site is removed. */
	public function cancel( int $id ): void {
		$this->license( $id );
		$this->pdo->beginTransaction();
		try {
			$stmt = $this->pdo->prepare( 'DELETE FROM activations WHERE license_id = ?' );
			$stmt->execute( array( $id ) );
			$this->pdo->prepare( "UPDATE licenses SET status = 'cancelled' WHERE id = ?" )->execute( array( $id ) );
			$this->audit( $id, 'cancel', $stmt->rowCount() . ' site(s) removed' );
			$this->pdo->commit();
		} catch ( \Throwable $e ) {
			$this->pdo->rollBack();
			throw $e;
		}
	}

	/**
	 * Adds 1 month or 1 year to the expiry, counted from the current expiry or
	 * from today when that has passed, and makes the license active (renewal).
	 * Returns the new expiry date.
	 */
	public function extend( int $id, string $period ): string {
		$l = $this->license( $id );
		if ( null === $l['expiry_date'] ) {
			throw new \InvalidArgumentException( 'This license never expires; there is nothing to extend.' );
		}
		if ( 'cancelled' === $l['status'] || 'suspended' === $l['status'] ) {
			throw new \InvalidArgumentException( 'This license is ' . $l['status'] . '. Activate it first, then extend.' );
		}
		$new = $this->extended( $l['expiry_date'], $period );
		$this->pdo->prepare( "UPDATE licenses SET expiry_date = ?, status = 'active' WHERE id = ?" )->execute( array( $new, $id ) );
		$this->audit( $id, 'extend', "+$period: {$l['expiry_date']} -> $new" );
		return $new;
	}

	/** Frees one site's slot. Returns the domain. */
	public function free_domain( int $license_id, int $activation_id ): string {
		$stmt = $this->pdo->prepare( 'SELECT domain FROM activations WHERE id = ? AND license_id = ?' );
		$stmt->execute( array( $activation_id, $license_id ) );
		$domain = $stmt->fetchColumn();
		if ( false === $domain ) {
			throw new \InvalidArgumentException( 'That site is no longer activated.' );
		}
		$this->pdo->prepare( 'DELETE FROM activations WHERE id = ? AND license_id = ?' )->execute( array( $activation_id, $license_id ) );
		$this->audit( $license_id, 'free_site', (string) $domain );
		return (string) $domain;
	}

	public function add_payment( int $license_id, array $in, ?string $proof_file ): int {
		$this->license( $license_id );
		$method = (string) ( $in['method'] ?? '' );
		if ( ! isset( self::METHODS[ $method ] ) ) {
			throw new \InvalidArgumentException( 'Choose a payment method from the list.' );
		}
		$note = $this->text( $in['note'] ?? '', 2000, 'Payment note', false );
		if ( null === $proof_file && '' === $note ) {
			throw new \InvalidArgumentException( 'Attach the screenshot or write a reference note.' );
		}
		return $this->insert_payment( $license_id, $method, $note, $proof_file, 'pending' );
	}

	/**
	 * Approves a pending payment and activates its license, optionally
	 * extending the expiry by 1 month or 1 year in the same step.
	 */
	public function approve_payment( int $payment_id, string $extend ): void {
		if ( ! in_array( $extend, array( '', '1m', '1y' ), true ) ) {
			throw new \InvalidArgumentException( 'Choose how long to extend.' );
		}
		$this->pdo->beginTransaction();
		try {
			$p = $this->locked_pending_payment( $payment_id );
			$l = $this->license( (int) $p['license_id'] );
			$exp = $l['expiry_date'];
			if ( '' !== $extend && null !== $exp ) {
				$exp = $this->extended( $exp, $extend );
			}
			if ( null !== $exp && $exp < today() ) {
				throw new \InvalidArgumentException( "The license expired on $exp. Choose +1 month or +1 year to renew it while approving." );
			}
			$this->pdo->prepare( 'UPDATE payments SET status = \'approved\', reviewed_by = ?, reviewed_at = UTC_TIMESTAMP() WHERE id = ?' )->execute( array( $this->admin_id, $payment_id ) );
			$this->pdo->prepare( "UPDATE licenses SET status = 'active', expiry_date = ? WHERE id = ?" )->execute( array( $exp, $l['id'] ) );
			$this->audit( (int) $l['id'], 'approve_payment', "payment #$payment_id ({$p['method']}), active, expiry " . ( $exp ?? 'never' ) );
			$this->pdo->commit();
		} catch ( \Throwable $e ) {
			$this->pdo->rollBack();
			throw $e;
		}
	}

	public function reject_payment( int $payment_id ): void {
		$this->pdo->beginTransaction();
		try {
			$p = $this->locked_pending_payment( $payment_id );
			$this->pdo->prepare( 'UPDATE payments SET status = \'rejected\', reviewed_by = ?, reviewed_at = UTC_TIMESTAMP() WHERE id = ?' )->execute( array( $this->admin_id, $payment_id ) );
			$this->audit( (int) $p['license_id'], 'reject_payment', "payment #$payment_id ({$p['method']})" );
			$this->pdo->commit();
		} catch ( \Throwable $e ) {
			$this->pdo->rollBack();
			throw $e;
		}
	}

	// ---------------------------------------------------------------- helpers

	private function set_status( int $id, string $status ): void {
		$this->pdo->prepare( 'UPDATE licenses SET status = ? WHERE id = ?' )->execute( array( $status, $id ) );
		$this->audit( $id, 'status', $status );
	}

	private function insert_payment( int $license_id, string $method, string $note, ?string $proof_file, string $status ): int {
		$this->pdo->prepare(
			'INSERT INTO payments (license_id, method, proof_note, proof_file, status, reviewed_by, reviewed_at, created_at)
			 VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())'
		)->execute( array( $license_id, $method, '' === $note ? null : $note, $proof_file, $status, 'approved' === $status ? $this->admin_id : null, 'approved' === $status ? gmdate( 'Y-m-d H:i:s' ) : null ) );
		$pid = (int) $this->pdo->lastInsertId();
		$this->audit( $license_id, 'add_payment', "payment #$pid ($method), $status" . ( $proof_file ? ', screenshot attached' : '' ) );
		return $pid;
	}

	private function locked_pending_payment( int $id ): array {
		$stmt = $this->pdo->prepare( 'SELECT * FROM payments WHERE id = ? FOR UPDATE' );
		$stmt->execute( array( $id ) );
		$p = $stmt->fetch();
		if ( ! $p ) {
			throw new \InvalidArgumentException( 'Payment not found.' );
		}
		if ( 'pending' !== $p['status'] ) {
			throw new \InvalidArgumentException( "Payment #$id was already {$p['status']}." );
		}
		return $p;
	}

	private function extended( string $expiry, string $period ): string {
		$base = max( $expiry, today() );
		return match ( $period ) {
			'1m'    => add_months( $base, 1 ),
			'1y'    => add_months( $base, 12 ),
			default => throw new \InvalidArgumentException( 'Choose +1 month or +1 year.' ),
		};
	}

	private function expiry_from_choice( string $choice, string $custom, string $from ): ?string {
		return match ( $choice ) {
			'1m'     => add_months( $from, 1 ),
			'1y'     => add_months( $from, 12 ),
			'custom' => $this->future_date( $custom ),
			'none'   => null,
			default  => throw new \InvalidArgumentException( 'Choose an expiry: 1 month, 1 year, a custom date or no expiry.' ),
		};
	}

	private function site_limit( string $plan, mixed $custom ): int {
		if ( ! array_key_exists( $plan, LicenseKey::PLANS ) ) {
			throw new \InvalidArgumentException( 'Choose a plan.' );
		}
		if ( 'custom' !== $plan ) {
			return LicenseKey::site_limit( $plan );
		}
		$n = filter_var( $custom, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1, 'max_range' => 100000 ) ) );
		if ( false === $n ) {
			throw new \InvalidArgumentException( 'Custom plan: enter a site limit between 1 and 100000.' );
		}
		return $n;
	}

	private function text( mixed $value, int $max, string $label, bool $required ): string {
		$value = is_string( $value ) ? trim( preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value ) ?? '' ) : '';
		if ( $required && '' === $value ) {
			throw new \InvalidArgumentException( "$label is required." );
		}
		if ( mb_strlen( $value ) > $max ) {
			throw new \InvalidArgumentException( "$label is too long (max $max characters)." );
		}
		return $value;
	}

	private function email( mixed $value ): string {
		$value = is_string( $value ) ? trim( $value ) : '';
		if ( false === filter_var( $value, FILTER_VALIDATE_EMAIL ) || strlen( $value ) > 190 ) {
			throw new \InvalidArgumentException( 'Enter a valid customer email.' );
		}
		return strtolower( $value );
	}

	private function date( string $value, string $label ): string {
		$d = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value );
		if ( ! $d || $d->format( 'Y-m-d' ) !== $value || $value < '2000-01-01' || $value > '2199-12-31' ) {
			throw new \InvalidArgumentException( "$label must be a valid date." );
		}
		return $value;
	}

	private function future_date( string $value ): string {
		$value = $this->date( $value, 'Custom expiry date' );
		if ( $value < today() ) {
			throw new \InvalidArgumentException( 'The custom expiry date is in the past.' );
		}
		return $value;
	}

	private function audit( int $license_id, string $action, string $details ): void {
		$this->pdo->prepare( 'INSERT INTO admin_audit (admin_id, license_id, action, details, created_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())' )
			->execute( array( $this->admin_id, $license_id, $action, mb_substr( $details, 0, 500 ) ) );
	}
}
