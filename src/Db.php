<?php
declare(strict_types=1);

namespace TstLicense;

use PDO;

final class Db {
	private static ?PDO $pdo = null;

	public static function pdo(): PDO {
		if ( null === self::$pdo ) {
			$c   = config()['db'];
			$dsn = sprintf(
				'mysql:host=%s;port=%d;dbname=%s;charset=%s',
				$c['host'],
				(int) ( $c['port'] ?? 3306 ),
				$c['name'],
				$c['charset'] ?? 'utf8mb4'
			);
			self::$pdo = new PDO(
				$dsn,
				$c['user'],
				$c['pass'],
				array(
					PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
					PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
					PDO::ATTR_EMULATE_PREPARES   => false,
				)
			);
			// All dates in the database are UTC.
			self::$pdo->exec( "SET time_zone = '+00:00'" );
		}
		return self::$pdo;
	}
}
