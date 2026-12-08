<?php
declare(strict_types=1);

namespace TstLicense;

/**
 * A request that ends with a (signed) error response.
 */
final class ApiException extends \RuntimeException {
	public function __construct(
		public readonly string $errorCode,
		string $message,
		public readonly int $httpStatus = 400,
		public readonly array $extra = array()
	) {
		parent::__construct( $message );
	}
}
