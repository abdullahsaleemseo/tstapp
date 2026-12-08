<?php
declare(strict_types=1);

namespace TstLicense\Google;

final class CurlTransport implements Transport {
	public function __construct( private int $timeout = 20 ) {}

	public function request( string $method, string $url, array $headers = array(), ?string $body = null ): array {
		$ch    = curl_init( $url );
		$lines = array();
		foreach ( $headers as $name => $value ) {
			$lines[] = $name . ': ' . $value;
		}
		curl_setopt_array(
			$ch,
			array(
				CURLOPT_CUSTOMREQUEST  => $method,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_HTTPHEADER     => $lines,
				CURLOPT_TIMEOUT        => $this->timeout,
				CURLOPT_CONNECTTIMEOUT => 8,
				CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
				CURLOPT_SSL_VERIFYPEER => true,
				CURLOPT_SSL_VERIFYHOST => 2,
				CURLOPT_FOLLOWLOCATION => false,
			)
		);
		if ( null !== $body ) {
			curl_setopt( $ch, CURLOPT_POSTFIELDS, $body );
		}
		$response = curl_exec( $ch );
		$status   = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
		$error    = curl_error( $ch );
		curl_close( $ch );
		if ( false === $response ) {
			throw new GoogleException( 'network', 'Could not reach Google: ' . $error, 502 );
		}
		return array( 'status' => $status, 'body' => (string) $response );
	}
}
