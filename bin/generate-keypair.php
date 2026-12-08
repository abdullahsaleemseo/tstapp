<?php
/**
 * Creates the Ed25519 signing keypair.
 *
 *   php bin/generate-keypair.php            writes keys/private.key and keys/public.key
 *   php bin/generate-keypair.php --dir=PATH writes the pair into PATH instead
 *   php bin/generate-keypair.php --force    replaces an existing pair (every
 *                                           installed plugin must then get the new public key)
 */
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}
if ( ! function_exists( 'sodium_crypto_sign_keypair' ) ) {
	fwrite( STDERR, "PHP's sodium extension is required.\n" );
	exit( 1 );
}

$dir   = dirname( __DIR__ ) . '/keys';
foreach ( $argv as $a ) {
	if ( str_starts_with( $a, '--dir=' ) ) {
		$dir = rtrim( substr( $a, 6 ), '/' );
	}
}
$priv  = $dir . '/private.key';
$pub   = $dir . '/public.key';
$force = in_array( '--force', $argv, true );

if ( ( is_file( $priv ) || is_file( $pub ) ) && ! $force ) {
	fwrite( STDERR, "Keys already exist in $dir. Use --force to replace them.\n" );
	exit( 1 );
}
if ( ! is_dir( $dir ) && ! mkdir( $dir, 0700, true ) ) {
	fwrite( STDERR, "Could not create $dir\n" );
	exit( 1 );
}

$pair   = sodium_crypto_sign_keypair();
$secret = sodium_crypto_sign_secretkey( $pair );
$public = sodium_crypto_sign_publickey( $pair );

$old = umask( 0077 );
file_put_contents( $priv, base64_encode( $secret ) . "\n" );
umask( $old );
chmod( $priv, 0600 );
file_put_contents( $pub, base64_encode( $public ) . "\n" );
chmod( $pub, 0644 );
sodium_memzero( $secret );

$b64 = base64_encode( $public );
$kid = substr( hash( 'sha256', $public ), 0, 16 );
echo "Private key: $priv (chmod 600, keep secret, never commit)\n";
echo "Public key:  $pub\n\n";
echo "Public key (base64): $b64\n";
echo "Key id (kid):        $kid\n\n";
echo "Embed in the plugin, for example:\n";
echo "  const TST_LICENSE_PUBLIC_KEY = '$b64';\n";
