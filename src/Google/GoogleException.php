<?php
declare(strict_types=1);

namespace TstLicense\Google;

/** A Google API problem. $reason is a short code safe to show; details go to the log. */
final class GoogleException extends \RuntimeException {
	public function __construct( public readonly string $reason, string $message, public readonly int $httpStatus = 502 ) {
		parent::__construct( $message );
	}
}
