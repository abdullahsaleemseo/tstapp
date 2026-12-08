<?php
declare(strict_types=1);

namespace TstLicense\Dashboard;

use PDO;
use TstLicense\Admin\Csrf;
use TstLicense\Cloud\{Audit, CloudException, DataService, LicenseVerifier, Principal, Properties, Tenancy};
use TstLicense\Db;
use TstLicense\Google\{GoogleClient, GoogleException};

use function TstLicense\Admin\{flash, is_https, redirect};
use function TstLicense\config;
use function TstLicense\log_error;

/**
 * Agency dashboard: index.php?p=<page>. Every change is a CSRF-checked POST
 * followed by a redirect. What a user sees comes only from their Principal.
 */
final class App {
	private PDO $pdo;
	private Principal $who;
	private Tenancy $tenancy;

	private const PAGES = array( 'sites', 'site', 'connect', 'google' );
	private const POSTS = array( 'client-create', 'site-add', 'site-verify', 'site-remove', 'bind', 'unbind', 'token-create', 'token-revoke', 'logout' );

	public static function run(): void {
		header( "Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; img-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'" );
		header( 'X-Frame-Options: DENY' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Referrer-Policy: same-origin' );
		header( 'Cache-Control: no-store' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		try {
			if ( ! empty( config()['require_https'] ) && ! is_https() ) {
				http_response_code( 403 );
				echo 'HTTPS is required.';
				return;
			}
			if ( is_https() ) {
				header( 'Strict-Transport-Security: max-age=31536000' );
			}
			UserAuth::start_session();
			( new self() )->dispatch();
		} catch ( \Throwable $e ) {
			log_error( 'dashboard: ' . get_class( $e ) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() );
			http_response_code( 500 );
			echo View::render_error( 'Something went wrong. Please try again.' );
		}
	}

	private function dispatch(): void {
		$this->pdo     = Db::pdo();
		$this->tenancy = new Tenancy( $this->pdo );
		$page          = is_string( $_GET['p'] ?? null ) ? $_GET['p'] : 'sites';
		$post          = 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? 'GET' );

		if ( $post && ! Csrf::check() ) {
			http_response_code( 400 );
			echo View::render_error( 'The form expired or came from another site. Go back, reload the page and try again.' );
			return;
		}
		if ( 'login' === $page ) {
			$post ? $this->login_post() : $this->login_form();
			return;
		}
		$uid = UserAuth::user_id();
		$who = $uid > 0 ? Principal::for_user( $this->pdo, $uid ) : null;
		if ( null === $who ) {
			redirect( 'login' );
		}
		$this->who = $who;

		if ( $post ) {
			if ( ! in_array( $page, self::POSTS, true ) ) {
				redirect( 'sites' );
			}
			try {
				$this->{ 'post_' . str_replace( '-', '_', $page ) }();
			} catch ( CloudException | GoogleException $e ) {
				flash( 'error', $e->getMessage() );
				$back = (int) ( $_POST['site_id'] ?? 0 );
				$back > 0 ? redirect( 'site', array( 'id' => $back ) ) : redirect( (string) ( $_POST['back'] ?? '' ) === 'connect' ? 'connect' : 'sites' );
			}
			return;
		}
		$this->{ 'page_' . ( in_array( $page, self::PAGES, true ) ? $page : 'sites' ) }();
	}

	private function view( string $template, array $vars, string $title ): void {
		echo View::render( $template, $vars + array( 'who' => $this->who, 'agency' => $this->tenancy->agency_name( $this->who ), 'title' => $title ) );
	}

	private function google(): ?GoogleClient {
		try {
			$g = GoogleClient::from_config();
			$g->email();
			return $g;
		} catch ( GoogleException $e ) {
			return null;
		}
	}

	private function sa_email(): string {
		return $this->google()?->email() ?? '';
	}

	// --------------------------------------------------------------- login

	private function login_form( string $error = '', string $email = '' ): void {
		if ( UserAuth::user_id() > 0 ) {
			redirect( 'sites' );
		}
		echo View::render( 'login', array( 'error' => $error, 'email' => $email, 'title' => 'Sign in' ), false );
	}

	private function login_post(): void {
		$email = is_string( $_POST['email'] ?? null ) ? $_POST['email'] : '';
		$error = UserAuth::attempt( $this->pdo, $email, is_string( $_POST['password'] ?? null ) ? $_POST['password'] : '' );
		if ( null === $error ) {
			redirect( 'sites' );
		}
		http_response_code( 401 );
		$this->login_form( $error, substr( $email, 0, 190 ) );
	}

	private function post_logout(): void {
		UserAuth::logout();
		UserAuth::start_session();
		flash( 'info', 'Signed out.' );
		redirect( 'login' );
	}

	// --------------------------------------------------------------- pages

	private function page_sites(): void {
		$this->view( 'sites', array( 'clients' => $this->tenancy->clients( $this->who ), 'sites' => $this->tenancy->sites( $this->who ) ), 'Sites' );
	}

	private function page_site(): void {
		$site_id = (int) ( $_GET['id'] ?? 0 );
		try {
			$site = $this->tenancy->site( $this->who, $site_id );
		} catch ( CloudException $e ) {
			flash( 'error', $e->getMessage() );
			redirect( 'sites' );
		}
		$google     = $this->google();
		$candidates = null;
		$detect_err = '';
		if ( isset( $_GET['detect'] ) && null !== $google ) {
			try {
				$candidates = ( new Properties( $this->pdo, $this->tenancy, $google ) )->detect( $this->who, $site_id );
			} catch ( GoogleException $e ) {
				$detect_err = $e->getMessage();
			}
		}
		$preview = array();
		$bound   = $this->tenancy->bound( $site_id );
		if ( null !== $google && array() !== $bound ) {
			$data = new DataService( $this->pdo, $this->tenancy, $google );
			$try  = static function ( callable $fn ): array {
				try {
					return array( 'ok' => true, 'data' => $fn() );
				} catch ( CloudException | GoogleException $e ) {
					return array( 'ok' => false, 'error' => $e->getMessage() );
				}
			};
			$kinds = array_column( $bound, 'kind' );
			if ( in_array( 'gsc', $kinds, true ) ) {
				$preview['gsc_total']   = $try( fn() => $data->gsc_performance( $this->who, array( 'site' => $site_id, 'dimensions' => array() ) ) );
				$preview['gsc_queries'] = $try( fn() => $data->gsc_performance( $this->who, array( 'site' => $site_id, 'dimensions' => array( 'query' ), 'row_limit' => 10 ) ) );
			}
			if ( in_array( 'ga4', $kinds, true ) ) {
				$preview['ga4'] = $try( fn() => $data->ga4_report( $this->who, array( 'site' => $site_id, 'metrics' => array( 'sessions', 'totalUsers', 'screenPageViews' ) ) ) );
			}
		}
		$this->view(
			'site',
			array( 'site' => $site, 'bound' => $bound, 'candidates' => $candidates, 'detect_err' => $detect_err, 'preview' => $preview, 'sa_email' => $google?->email() ?? '' ),
			$site['domain']
		);
	}

	private function page_connect(): void {
		$tokens = array();
		$ids    = array_merge( array( $this->who->agency_id ), $this->who->client_ids );
		if ( $this->who->can_manage() ) {
			$in   = implode( ',', array_fill( 0, count( $ids ), '?' ) );
			$stmt = $this->pdo->prepare( "SELECT t.id, t.name, t.token_prefix, t.created_at, t.last_used_at, a.name AS account_name, a.type FROM api_tokens t JOIN accounts a ON a.id = t.account_id WHERE t.revoked_at IS NULL AND t.account_id IN ($in) ORDER BY t.id DESC" );
			$stmt->execute( $ids );
			$tokens = $stmt->fetchAll();
		}
		$new = $_SESSION['new_token'] ?? null;
		unset( $_SESSION['new_token'] );
		$base = rtrim( (string) ( config()['public_base_url'] ?? '' ), '/' );
		$this->view( 'connect', array( 'tokens' => $tokens, 'clients' => $this->tenancy->clients( $this->who ), 'new_token' => is_string( $new ) ? $new : null, 'base' => $base ), 'API & MCP' );
	}

	private function page_google(): void {
		$this->view( 'google', array( 'sa_email' => $this->sa_email() ), 'Google setup' );
	}

	// --------------------------------------------------------------- actions

	private function post_client_create(): void {
		$this->tenancy->create_client( $this->who, (string) ( $_POST['name'] ?? '' ) );
		flash( 'success', 'Client added.' );
		redirect( 'sites' );
	}

	private function post_site_add(): void {
		$id = $this->tenancy->add_site( $this->who, (int) ( $_POST['client_id'] ?? 0 ), (string) ( $_POST['domain'] ?? '' ), (string) ( $_POST['license_key'] ?? '' ) );
		try {
			$this->tenancy->verify_site( $this->who, $id, LicenseVerifier::from_config() );
			flash( 'success', 'Site added and its license verified. Now connect Google.' );
		} catch ( CloudException $e ) {
			flash( 'error', 'Site added, but not verified yet: ' . $e->getMessage() );
		}
		redirect( 'site', array( 'id' => $id ) );
	}

	private function post_site_verify(): void {
		$id = (int) ( $_POST['site_id'] ?? 0 );
		$this->tenancy->verify_site( $this->who, $id, LicenseVerifier::from_config() );
		flash( 'success', 'License verified.' );
		redirect( 'site', array( 'id' => $id ) );
	}

	private function post_site_remove(): void {
		$this->tenancy->remove_site( $this->who, (int) ( $_POST['site_id'] ?? 0 ) );
		flash( 'success', 'Site removed, with its Google connections.' );
		redirect( 'sites' );
	}

	private function post_bind(): void {
		$id     = (int) ( $_POST['site_id'] ?? 0 );
		$google = $this->google() ?? throw new CloudException( 'google_not_configured', 'Google is not configured on the server yet.', 503 );
		( new Properties( $this->pdo, $this->tenancy, $google ) )->bind( $this->who, $id, (string) ( $_POST['kind'] ?? '' ), (string) ( $_POST['ref'] ?? '' ) );
		flash( 'success', 'Connected.' );
		redirect( 'site', array( 'id' => $id ) );
	}

	private function post_unbind(): void {
		$id     = (int) ( $_POST['site_id'] ?? 0 );
		$google = $this->google() ?? throw new CloudException( 'google_not_configured', 'Google is not configured on the server yet.', 503 );
		( new Properties( $this->pdo, $this->tenancy, $google ) )->unbind( $this->who, $id, (int) ( $_POST['gproperty_id'] ?? 0 ) );
		flash( 'success', 'Disconnected.' );
		redirect( 'site', array( 'id' => $id ) );
	}

	private function post_token_create(): void {
		Tenancy::require_manage( $this->who );
		$account = (int) ( $_POST['account_id'] ?? 0 );
		if ( $account !== $this->who->agency_id && ! $this->who->can_read( $account ) ) {
			throw new CloudException( 'forbidden', 'Choose your agency or one of its clients.', 403 );
		}
		$name = trim( (string) ( $_POST['name'] ?? '' ) );
		$_SESSION['new_token'] = Principal::create_token( $this->pdo, $account, '' !== $name ? $name : 'Token', $this->who->id );
		Audit::log( $this->pdo, $this->who, 'token.create', $account === $this->who->agency_id ? null : $account, null, $name );
		redirect( 'connect' );
	}

	private function post_token_revoke(): void {
		Tenancy::require_manage( $this->who );
		$ids  = array_merge( array( $this->who->agency_id ), $this->who->client_ids );
		$in   = implode( ',', array_fill( 0, count( $ids ), '?' ) );
		$stmt = $this->pdo->prepare( "UPDATE api_tokens SET revoked_at = UTC_TIMESTAMP() WHERE id = ? AND revoked_at IS NULL AND account_id IN ($in)" );
		$stmt->execute( array_merge( array( (int) ( $_POST['token_id'] ?? 0 ) ), $ids ) );
		if ( $stmt->rowCount() ) {
			Audit::log( $this->pdo, $this->who, 'token.revoke', null, null, (string) (int) $_POST['token_id'] );
			flash( 'success', 'Token revoked. Anything using it stops working now.' );
		}
		redirect( 'connect' );
	}
}
