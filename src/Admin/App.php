<?php
declare(strict_types=1);

namespace TstLicense\Admin;

use PDO;
use TstLicense\Db;

use function TstLicense\config;
use function TstLicense\log_error;

/**
 * Admin panel front controller: index.php?p=<page>.
 * Every change is a POST with a CSRF token, followed by a redirect (PRG).
 */
final class App {
	private PDO $pdo;
	private array $admin;

	private const PAGES = array( 'dashboard', 'licenses', 'license', 'create', 'payments', 'payment', 'file' );
	private const POSTS = array( 'create', 'license-action', 'license-update', 'free-site', 'payment-add', 'payment-review', 'logout' );

	public static function run(): void {
		self::headers();
		try {
			if ( ! empty( config()['require_https'] ) && ! is_https() ) {
				http_response_code( 403 );
				echo 'HTTPS is required.';
				return;
			}
			Auth::start_session();
			( new self() )->dispatch();
		} catch ( \Throwable $e ) {
			log_error( 'admin: ' . get_class( $e ) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() );
			http_response_code( 500 );
			echo View::render_error( 'Something went wrong. The details are in logs/error.log.' );
		}
	}

	private function dispatch(): void {
		$this->pdo = Db::pdo();
		$page      = is_string( $_GET['p'] ?? null ) ? $_GET['p'] : 'dashboard';
		$post      = 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? 'GET' );

		if ( $post && ! Csrf::check() ) {
			http_response_code( 400 );
			echo View::render_error( 'The form expired or came from another site. Go back, reload the page and try again.' );
			return;
		}

		if ( 'login' === $page ) {
			$post ? $this->login_post() : $this->login_form();
			return;
		}

		$admin = Auth::user( $this->pdo );
		if ( null === $admin ) {
			redirect( 'login' );
		}
		$this->admin = $admin;

		if ( $post ) {
			if ( ! in_array( $page, self::POSTS, true ) ) {
				redirect( 'dashboard' );
			}
			$this->{ 'post_' . str_replace( '-', '_', $page ) }();
			return;
		}
		if ( ! in_array( $page, self::PAGES, true ) ) {
			$page = 'dashboard';
		}
		$this->{ 'page_' . $page }();
	}

	private function service(): LicenseAdmin {
		return new LicenseAdmin( $this->pdo, (int) $this->admin['id'] );
	}

	private function view( string $template, array $vars = array(), string $title = '' ): void {
		echo View::render( $template, $vars + array( 'admin' => $this->admin, 'title' => $title ) );
	}

	private static function int_param( array $src, string $key ): int {
		$v = filter_var( $src[ $key ] ?? null, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		return false === $v ? 0 : $v;
	}

	// ----------------------------------------------------------------- login

	private function login_form( string $error = '', string $username = '' ): void {
		if ( ! empty( $_SESSION['admin_id'] ) && null !== Auth::user( $this->pdo ) ) {
			redirect( 'dashboard' );
		}
		echo View::render( 'login', array( 'error' => $error, 'username' => $username, 'title' => 'Sign in' ), false );
	}

	private function login_post(): void {
		$username = is_string( $_POST['username'] ?? null ) ? $_POST['username'] : '';
		$password = is_string( $_POST['password'] ?? null ) ? $_POST['password'] : '';
		$error    = Auth::attempt( $this->pdo, $username, $password );
		if ( null === $error ) {
			redirect( 'dashboard' );
		}
		http_response_code( 401 );
		$this->login_form( $error, substr( $username, 0, 60 ) );
	}

	private function post_logout(): void {
		Auth::logout();
		Auth::start_session();
		flash( 'info', 'Signed out.' );
		redirect( 'login' );
	}

	// ----------------------------------------------------------------- pages

	private function page_dashboard(): void {
		$days = max( 1, (int) admin_config()['expiring_days'] );
		$q    = fn( string $sql, array $p = array() ) => $this->query( $sql, $p );
		$this->view(
			'dashboard',
			array(
				'counts'   => array(
					'pending_payments' => (int) $q( "SELECT COUNT(*) FROM payments WHERE status = 'pending'" )->fetchColumn(),
					'active'           => (int) $q( "SELECT COUNT(*) FROM licenses WHERE status = 'active'" )->fetchColumn(),
					'expiring'         => (int) $q( "SELECT COUNT(*) FROM licenses WHERE status = 'active' AND expiry_date BETWEEN UTC_DATE() AND UTC_DATE() + INTERVAL ? DAY", array( $days ) )->fetchColumn(),
					'pending_licenses' => (int) $q( "SELECT COUNT(*) FROM licenses WHERE status = 'pending'" )->fetchColumn(),
					'sites'            => (int) $q( 'SELECT COUNT(*) FROM activations a JOIN licenses l ON l.id = a.license_id WHERE a.is_dev = 0 AND l.status = \'active\'' )->fetchColumn(),
				),
				'payments' => $q( "SELECT p.*, l.license_key, l.customer_name, l.customer_email, l.plan FROM payments p JOIN licenses l ON l.id = p.license_id WHERE p.status = 'pending' ORDER BY p.id LIMIT 25" )->fetchAll(),
				'expiring' => $q( "SELECT l.*, (SELECT COUNT(*) FROM activations a WHERE a.license_id = l.id AND a.is_dev = 0) AS used FROM licenses l WHERE l.status = 'active' AND l.expiry_date BETWEEN UTC_DATE() AND UTC_DATE() + INTERVAL ? DAY ORDER BY l.expiry_date LIMIT 25", array( $days ) )->fetchAll(),
				'recent'   => $q( 'SELECT l.*, (SELECT COUNT(*) FROM activations a WHERE a.license_id = l.id AND a.is_dev = 0) AS used FROM licenses l ORDER BY l.id DESC LIMIT 10' )->fetchAll(),
				'days'     => $days,
			),
			'Dashboard'
		);
	}

	private function page_licenses(): void {
		$search = is_string( $_GET['q'] ?? null ) ? trim( mb_substr( $_GET['q'], 0, 100 ) ) : '';
		$status = is_string( $_GET['status'] ?? null ) && in_array( $_GET['status'], LicenseAdmin::STATUSES, true ) ? $_GET['status'] : '';
		$filter = is_string( $_GET['filter'] ?? null ) ? $_GET['filter'] : '';
		$page   = max( 1, self::int_param( $_GET, 'page' ) );
		$where  = array();
		$params = array();
		if ( '' !== $search ) {
			$where[] = '(l.license_key LIKE ? OR l.customer_email LIKE ? OR l.customer_name LIKE ? OR EXISTS (SELECT 1 FROM activations a2 WHERE a2.license_id = l.id AND a2.domain LIKE ?))';
			$like    = '%' . addcslashes( $search, '%_\\' ) . '%';
			array_push( $params, $like, $like, $like, $like );
		}
		if ( '' !== $status ) {
			$where[]  = 'l.status = ?';
			$params[] = $status;
		}
		if ( 'expiring' === $filter ) {
			$where[]  = "l.status = 'active' AND l.expiry_date BETWEEN UTC_DATE() AND UTC_DATE() + INTERVAL ? DAY";
			$params[] = max( 1, (int) admin_config()['expiring_days'] );
		}
		$sql_where = $where ? ' WHERE ' . implode( ' AND ', $where ) : '';
		$total     = (int) $this->query( "SELECT COUNT(*) FROM licenses l$sql_where", $params )->fetchColumn();
		$per       = 50;
		$rows      = $this->query(
			"SELECT l.*, (SELECT COUNT(*) FROM activations a WHERE a.license_id = l.id AND a.is_dev = 0) AS used FROM licenses l$sql_where ORDER BY l.id DESC LIMIT $per OFFSET " . ( ( $page - 1 ) * $per ),
			$params
		)->fetchAll();
		$this->view( 'licenses', compact( 'rows', 'search', 'status', 'filter', 'page', 'total', 'per' ), 'Licenses' );
	}

	private function page_license(): void {
		$id = self::int_param( $_GET, 'id' );
		$s  = $this->service();
		try {
			$license = $s->license( $id );
		} catch ( \InvalidArgumentException $e ) {
			flash( 'error', $e->getMessage() );
			redirect( 'licenses' );
		}
		$this->view(
			'license',
			array(
				'l'           => $license,
				'activations' => $s->activations( $id ),
				'payments'    => $s->payments_for( $id ),
				'audit'       => $s->audit_for( $id ),
			),
			$license['license_key']
		);
	}

	private function page_create( array $old = array(), string $error = '' ): void {
		$this->view( 'create', array( 'old' => $old, 'error' => $error ), 'New license' );
	}

	private function page_payments(): void {
		$status = is_string( $_GET['status'] ?? null ) && in_array( $_GET['status'], array( 'pending', 'approved', 'rejected', 'all' ), true ) ? $_GET['status'] : 'pending';
		$sql    = 'SELECT p.*, l.license_key, l.customer_name, l.customer_email, l.plan FROM payments p JOIN licenses l ON l.id = p.license_id';
		$params = array();
		if ( 'all' !== $status ) {
			$sql     .= ' WHERE p.status = ?';
			$params[] = $status;
		}
		$rows = $this->query( $sql . ( 'pending' === $status ? ' ORDER BY p.id' : ' ORDER BY p.id DESC' ) . ' LIMIT 200', $params )->fetchAll();
		$this->view( 'payments', compact( 'rows', 'status' ), 'Payments' );
	}

	private function page_payment(): void {
		try {
			$p = $this->service()->payment( self::int_param( $_GET, 'id' ) );
		} catch ( \InvalidArgumentException $e ) {
			flash( 'error', $e->getMessage() );
			redirect( 'payments' );
		}
		$this->view( 'payment', array( 'p' => $p, 'has_file' => null !== Uploads::path( $p['proof_file'] ) ), 'Payment #' . $p['id'] );
	}

	/** Streams a payment screenshot (signed-in admins only). */
	private function page_file(): void {
		$stmt = $this->pdo->prepare( 'SELECT proof_file FROM payments WHERE id = ?' );
		$stmt->execute( array( self::int_param( $_GET, 'id' ) ) );
		$path = Uploads::path( $stmt->fetchColumn() ?: null );
		if ( null === $path ) {
			http_response_code( 404 );
			echo View::render_error( 'Screenshot not found.' );
			return;
		}
		Uploads::send( $path );
	}

	// ----------------------------------------------------------------- posts

	private function post_create(): void {
		$in   = array_map( static fn( $v ) => is_string( $v ) ? $v : '', $_POST );
		$file = null;
		try {
			$file = Uploads::store( $_FILES['proof'] ?? null );
			$id   = $this->service()->create( $in, $file );
		} catch ( \InvalidArgumentException $e ) {
			$this->delete_upload( $file );
			$this->page_create( $in, $e->getMessage() );
			return;
		}
		$key = $this->service()->license( $id )['license_key'];
		flash( 'success', "License $key created." );
		redirect( 'license', array( 'id' => $id ) );
	}

	private function post_license_action(): void {
		$id     = self::int_param( $_POST, 'id' );
		$action = is_string( $_POST['action'] ?? null ) ? $_POST['action'] : '';
		$s      = $this->service();
		try {
			$message = match ( $action ) {
				'activate'  => ( $s->activate( $id ) ?? 'License activated.' ),
				'extend_1m' => 'Expiry extended to ' . $s->extend( $id, '1m' ) . '; license active.',
				'extend_1y' => 'Expiry extended to ' . $s->extend( $id, '1y' ) . '; license active.',
				'suspend'   => ( $s->suspend( $id ) ?? 'License suspended. Every site now gets "suspended" on its next check.' ),
				'cancel'    => ( $s->cancel( $id ) ?? 'License cancelled and all its sites removed.' ),
				default     => throw new \InvalidArgumentException( 'Unknown action.' ),
			};
			flash( 'success', $message );
		} catch ( \InvalidArgumentException $e ) {
			flash( 'error', $e->getMessage() );
		}
		redirect( 'license', array( 'id' => $id ) );
	}

	private function post_license_update(): void {
		$id = self::int_param( $_POST, 'id' );
		try {
			$this->service()->update( $id, array_map( static fn( $v ) => is_string( $v ) ? $v : '', $_POST ) );
			flash( 'success', 'License updated.' );
		} catch ( \InvalidArgumentException $e ) {
			flash( 'error', $e->getMessage() );
		}
		redirect( 'license', array( 'id' => $id ) );
	}

	private function post_free_site(): void {
		$id = self::int_param( $_POST, 'id' );
		try {
			$domain = $this->service()->free_domain( $id, self::int_param( $_POST, 'activation_id' ) );
			flash( 'success', "$domain removed; its slot is free." );
		} catch ( \InvalidArgumentException $e ) {
			flash( 'error', $e->getMessage() );
		}
		redirect( 'license', array( 'id' => $id ) );
	}

	private function post_payment_add(): void {
		$id   = self::int_param( $_POST, 'id' );
		$file = null;
		try {
			$file = Uploads::store( $_FILES['proof'] ?? null );
			$pid  = $this->service()->add_payment( $id, array_map( static fn( $v ) => is_string( $v ) ? $v : '', $_POST ), $file );
			flash( 'success', "Payment #$pid recorded as pending. Review it below." );
			redirect( 'payment', array( 'id' => $pid ) );
		} catch ( \InvalidArgumentException $e ) {
			$this->delete_upload( $file );
			flash( 'error', $e->getMessage() );
		}
		redirect( 'license', array( 'id' => $id ) );
	}

	private function post_payment_review(): void {
		$pid      = self::int_param( $_POST, 'payment_id' );
		$decision = is_string( $_POST['decision'] ?? null ) ? $_POST['decision'] : '';
		try {
			if ( 'approve' === $decision ) {
				$this->service()->approve_payment( $pid, is_string( $_POST['extend'] ?? null ) ? $_POST['extend'] : '' );
				flash( 'success', "Payment #$pid approved; the license is active." );
			} elseif ( 'reject' === $decision ) {
				$this->service()->reject_payment( $pid );
				flash( 'success', "Payment #$pid rejected." );
			} else {
				throw new \InvalidArgumentException( 'Choose approve or reject.' );
			}
		} catch ( \InvalidArgumentException $e ) {
			flash( 'error', $e->getMessage() );
		}
		redirect( 'payment', array( 'id' => $pid ) );
	}

	// ----------------------------------------------------------------- misc

	private function query( string $sql, array $params = array() ): \PDOStatement {
		$stmt = $this->pdo->prepare( $sql );
		$stmt->execute( $params );
		return $stmt;
	}

	private function delete_upload( ?string $file ): void {
		$path = Uploads::path( $file );
		if ( null !== $path ) {
			@unlink( $path );
		}
	}

	private static function headers(): void {
		header( "Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; img-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'" );
		header( 'X-Frame-Options: DENY' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Referrer-Policy: same-origin' );
		header( 'Cache-Control: no-store' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		if ( ( ! empty( $_SERVER['HTTPS'] ) && 'off' !== strtolower( (string) $_SERVER['HTTPS'] ) )
			|| 'https' === strtolower( (string) ( $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '' ) ) ) {
			header( 'Strict-Transport-Security: max-age=31536000' );
		}
	}
}
