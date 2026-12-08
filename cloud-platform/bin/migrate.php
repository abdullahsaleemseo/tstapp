<?php
/**
 * Database migrations for the TST MCP cloud platform (app.trickysofttech.com).
 *
 *   php bin/migrate.php            apply every pending migration (quiet when none)
 *   php bin/migrate.php --status   list applied and pending migrations
 *
 * Safe to run every minute from ~/deploy-cloud.sh: it takes a MySQL named lock,
 * so two runs never overlap, and does nothing when the database is up to date.
 *
 * - A fresh, empty database gets sql/schema.sql (the cloned license tables,
 *   admin tables included), recorded as 001_schema and 002_admin_panel.
 * - Then every sql/migrations/NNN_*.sql not yet in schema_migrations is
 *   applied in order and recorded.
 */
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}
require dirname( __DIR__ ) . '/src/bootstrap.php';

use TstLicense\Db;

use function TstLicense\log_error;

/** Splits a .sql file into statements (our files: one statement per `;` at line end). */
function tst_sql_statements( string $sql ): array {
	$sql   = preg_replace( '/^\s*--.*$/m', '', $sql ) ?? '';
	$parts = preg_split( '/;\s*$/m', $sql ) ?: array();
	return array_values( array_filter( array_map( 'trim', $parts ), static fn( $s ) => '' !== $s ) );
}

function tst_run_file( PDO $pdo, string $file ): void {
	foreach ( tst_sql_statements( (string) file_get_contents( $file ) ) as $statement ) {
		$pdo->exec( $statement );
	}
}

$status_only = in_array( '--status', $argv, true );
$root        = dirname( __DIR__ );

try {
	$pdo = Db::pdo();
	if ( 1 !== (int) $pdo->query( "SELECT GET_LOCK('tst_cloud_migrate', 0)" )->fetchColumn() ) {
		exit( 0 ); // Another run is busy.
	}

	$pdo->exec(
		'CREATE TABLE IF NOT EXISTS schema_migrations (
			name       VARCHAR(190) NOT NULL,
			applied_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (name)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
	);
	$applied = $pdo->query( 'SELECT name FROM schema_migrations' )->fetchAll( PDO::FETCH_COLUMN );
	$record  = $pdo->prepare( 'INSERT INTO schema_migrations (name) VALUES (?)' );

	// Baseline: the cloned license-server schema.
	if ( $status_only && in_array( '001_schema', $applied, true ) ) {
		echo "applied  001_schema (sql/schema.sql)\n";
	}
	if ( ! in_array( '001_schema', $applied, true ) ) {
		$has_licenses = (bool) $pdo->query( "SHOW TABLES LIKE 'licenses'" )->fetchColumn();
		if ( $status_only ) {
			echo "pending  001_schema (sql/schema.sql)\n";
		} else {
			if ( ! $has_licenses ) {
				tst_run_file( $pdo, $root . '/sql/schema.sql' );
				echo "applied  001_schema\n";
			}
			// schema.sql already contains the admin panel tables.
			$record->execute( array( '001_schema' ) );
			$record->execute( array( '002_admin_panel' ) );
			$applied[] = '001_schema';
			$applied[] = '002_admin_panel';
		}
	}

	$files = glob( $root . '/sql/migrations/[0-9][0-9][0-9]_*.sql' ) ?: array();
	sort( $files, SORT_STRING );
	foreach ( $files as $file ) {
		$name = basename( $file, '.sql' );
		if ( in_array( $name, $applied, true ) ) {
			if ( $status_only ) {
				echo "applied  {$name}\n";
			}
			continue;
		}
		if ( $status_only ) {
			echo "pending  {$name}\n";
			continue;
		}
		tst_run_file( $pdo, $file ); // MySQL DDL auto-commits: keep each migration idempotent.
		$record->execute( array( $name ) );
		echo "applied  {$name}\n";
	}
	$pdo->query( "SELECT RELEASE_LOCK('tst_cloud_migrate')" );
} catch ( \Throwable $e ) {
	log_error( 'migrate: ' . $e->getMessage() );
	fwrite( STDERR, 'migrate failed: ' . $e->getMessage() . "\n" );
	exit( 1 );
}
