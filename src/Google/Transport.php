<?php
declare(strict_types=1);

namespace TstLicense\Google;

/** Sends one HTTP request. Swappable so tests never call Google. */
interface Transport {
	/**
	 * @param array<string,string> $headers
	 * @return array{status:int,body:string}
	 */
	public function request( string $method, string $url, array $headers = array(), ?string $body = null ): array;
}
