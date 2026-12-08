<?php
declare(strict_types=1);

namespace TstLicense\Google;

use function TstLicense\config;

/** Authenticated JSON calls to Google APIs as the service account. */
final class GoogleClient {
	private static ?self $instance = null;

	public function __construct( private ServiceAccount $account, private Transport $transport ) {}

	/** Built from config google.* (transport 'fake' is for local tests only). */
	public static function from_config(): self {
		if ( null === self::$instance ) {
			$c         = (array) ( config()['google'] ?? array() );
			$transport = 'fake' === ( $c['transport'] ?? 'curl' ) ? new FakeTransport() : new CurlTransport();
			$account   = new ServiceAccount( (string) ( $c['service_account_json'] ?? '' ), $transport, (string) ( $c['cache_dir'] ?? TST_LS_ROOT . '/cache' ) );
			self::$instance = new self( $account, $transport );
		}
		return self::$instance;
	}

	/** For tests: replace the shared instance. */
	public static function set_instance( ?self $client ): void {
		self::$instance = $client;
	}

	public function email(): string {
		return $this->account->email();
	}

	public function get( string $url ): array {
		return $this->call( 'GET', $url, null );
	}

	public function post( string $url, array $body ): array {
		return $this->call( 'POST', $url, json_encode( $body, JSON_UNESCAPED_SLASHES ) ?: '{}' );
	}

	private function call( string $method, string $url, ?string $body ): array {
		$headers = array( 'Authorization' => 'Bearer ' . $this->account->access_token(), 'Accept' => 'application/json' );
		if ( null !== $body ) {
			$headers['Content-Type'] = 'application/json';
		}
		$response = $this->transport->request( $method, $url, $headers, $body );
		$data     = json_decode( $response['body'], true );
		if ( $response['status'] >= 200 && $response['status'] < 300 ) {
			return is_array( $data ) ? $data : array();
		}

		$message = is_array( $data ) ? (string) ( $data['error']['message'] ?? '' ) : '';
		\TstLicense\log_error( 'google ' . $method . ' ' . strtok( $url, '?' ) . ': HTTP ' . $response['status'] . ' ' . substr( $message, 0, 300 ) );
		throw match ( true ) {
			403 === $response['status'], 401 === $response['status'] => new GoogleException( 'no_access', 'The service account has no access to this property. Add it as a Viewer / restricted user.', 403 ),
			404 === $response['status'] => new GoogleException( 'not_found', 'Google could not find this property or URL.', 404 ),
			429 === $response['status'] => new GoogleException( 'quota', 'Google quota reached. Try again later.', 429 ),
			400 === $response['status'] => new GoogleException( 'bad_request', 'Google rejected the query: ' . substr( $message, 0, 200 ), 400 ),
			default => new GoogleException( 'google_error', 'Google API error. Try again later.', 502 ),
		};
	}
}
