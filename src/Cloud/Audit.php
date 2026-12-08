<?php
declare(strict_types=1);

namespace TstLicense\Cloud;

use PDO;

final class Audit {
	public static function log( PDO $pdo, ?Principal $who, string $action, ?int $client_id = null, ?int $site_id = null, string $detail = '' ): void {
		try {
			$pdo->prepare( 'INSERT INTO cloud_audit (agency_id, client_id, user_id, token_id, action, site_id, detail) VALUES (?, ?, ?, ?, ?, ?, ?)' )->execute(
				array(
					$who?->agency_id,
					$client_id,
					'user' === $who?->kind ? $who->id : null,
					'token' === $who?->kind ? $who->id : null,
					substr( $action, 0, 60 ),
					$site_id,
					mb_substr( $detail, 0, 255 ),
				)
			);
		} catch ( \Throwable $e ) {
			\TstLicense\log_error( 'audit: ' . $e->getMessage() );
		}
	}
}
