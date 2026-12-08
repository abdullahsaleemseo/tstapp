<?php
/**
 * Deploy check for app.trickysofttech.com: GET /health.php
 *
 * Shows which commit is live (so you can see the per-minute deploy landed),
 * PHP version, whether the database answers, and the migration count.
 * No secrets and no error details are ever printed.
 */
declare(strict_types=1);

header( 'Content-Type: application/json; charset=utf-8' );
header( 'Cache-Control: no-store' );
header( 'X-Robots-Tag: noindex, nofollow' );

$tst_ls_root = is_file( __DIR__ . '/app-root.php' ) ? require __DIR__ . '/app-root.php' : dirname( __DIR__ );
$tst_ls_root = rtrim( (string) $tst_ls_root, '/' );

/** Commit and branch of the git checkout that holds this app. */
function tst_health_git( string $dir ): array {
	for ( $i = 0; $i < 4 && ! is_dir( $dir . '/.git' ); $i++ ) {
		$dir = dirname( $dir );
	}
	$git  = $dir . '/.git';
	$head = is_file( $git . '/HEAD' ) ? trim( (string) file_get_contents( $git . '/HEAD' ) ) : '';
	if ( '' === $head ) {
		return array( 'branch' => null, 'commit' => null );
	}
	if ( ! str_starts_with( $head, 'ref: ' ) ) {
		return array( 'branch' => null, 'commit' => substr( $head, 0, 12 ) );
	}
	$ref    = substr( $head, 5 );
	$commit = is_file( $git . '/' . $ref ) ? trim( (string) file_get_contents( $git . '/' . $ref ) ) : '';
	if ( '' === $commit && is_file( $git . '/packed-refs' ) ) {
		foreach ( file( $git . '/packed-refs' ) ?: array() as $line ) {
			if ( str_ends_with( rtrim( $line ), ' ' . $ref ) ) {
				$commit = strtok( $line, ' ' );
				break;
			}
		}
	}
	return array(
		'branch' => preg_replace( '#^refs/heads/#', '', $ref ),
		'commit' => '' !== $commit ? substr( $commit, 0, 12 ) : null,
	);
}

$out = array(
	'ok'         => true,
	'app'        => 'tst-cloud-platform',
	'php'        => PHP_VERSION,
	'git'        => tst_health_git( $tst_ls_root ),
	'db'         => 'not_configured',
	'migrations' => null,
	'time'       => gmdate( 'c' ),
);

try {
	require $tst_ls_root . '/src/bootstrap.php';
	$pdo       = \TstLicense\Db::pdo();
	$out['db'] = 'ok';
	try {
		$out['migrations'] = (int) $pdo->query( 'SELECT COUNT(*) FROM schema_migrations' )->fetchColumn();
	} catch ( \Throwable $e ) {
		$out['migrations'] = 0;
	}
} catch ( \RuntimeException $e ) {
	$out['db'] = str_contains( $e->getMessage(), 'Missing config' ) ? 'not_configured' : 'error';
} catch ( \Throwable $e ) {
	$out['db'] = 'error';
}
$out['ok'] = 'ok' === $out['db'];

http_response_code( 200 );
echo json_encode( $out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n";
