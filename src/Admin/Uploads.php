<?php
declare(strict_types=1);

namespace TstLicense\Admin;

/**
 * Payment screenshots: checked by content (not by name or browser type),
 * stored under a random name outside public_html, and served only to a
 * signed-in admin.
 */
final class Uploads {
	public const TYPES = array(
		'image/png'       => 'png',
		'image/jpeg'      => 'jpg',
		'image/webp'      => 'webp',
		'application/pdf' => 'pdf',
	);

	/**
	 * Stores an entry of $_FILES. Returns the stored file name, or null when
	 * no file was chosen. Throws \InvalidArgumentException for a bad file.
	 */
	public static function store( ?array $file ): ?string {
		if ( null === $file || UPLOAD_ERR_NO_FILE === ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) ) {
			return null;
		}
		$max = (int) admin_config()['max_upload_mb'] * 1024 * 1024;
		if ( UPLOAD_ERR_INI_SIZE === $file['error'] || UPLOAD_ERR_FORM_SIZE === $file['error'] || (int) $file['size'] > $max ) {
			throw new \InvalidArgumentException( 'The screenshot is larger than ' . admin_config()['max_upload_mb'] . ' MB.' );
		}
		if ( UPLOAD_ERR_OK !== $file['error'] || ! is_uploaded_file( (string) $file['tmp_name'] ) ) {
			throw new \InvalidArgumentException( 'The upload failed. Try again.' );
		}
		$tmp  = (string) $file['tmp_name'];
		$mime = self::sniff( $tmp );
		if ( null === $mime ) {
			throw new \InvalidArgumentException( 'Upload a PNG, JPG, WebP or PDF file.' );
		}
		if ( 'application/pdf' !== $mime && false === @getimagesize( $tmp ) ) {
			throw new \InvalidArgumentException( 'The image could not be read.' );
		}
		$dir = rtrim( (string) admin_config()['upload_dir'], '/' );
		if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0700, true ) ) {
			throw new \RuntimeException( "Upload folder missing and not creatable: $dir" );
		}
		$name = bin2hex( random_bytes( 16 ) ) . '.' . self::TYPES[ $mime ];
		if ( ! move_uploaded_file( $tmp, "$dir/$name" ) ) {
			throw new \RuntimeException( "Could not move the upload into $dir" );
		}
		@chmod( "$dir/$name", 0600 );
		return $name;
	}

	/** Absolute path of a stored file, or null when the name is not one of ours. */
	public static function path( ?string $name ): ?string {
		if ( null === $name || 1 !== preg_match( '/^[a-f0-9]{32}\.(png|jpg|webp|pdf)$/', $name ) ) {
			return null;
		}
		$path = rtrim( (string) admin_config()['upload_dir'], '/' ) . '/' . $name;
		return is_file( $path ) ? $path : null;
	}

	public static function send( string $path ): never {
		$ext  = pathinfo( $path, PATHINFO_EXTENSION );
		$mime = array_search( $ext, self::TYPES, true ) ?: 'application/octet-stream';
		header( 'Content-Type: ' . $mime );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'Content-Disposition: inline; filename="payment-proof.' . $ext . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		header( "Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox" );
		header( 'Cache-Control: private, no-store' );
		readfile( $path );
		exit;
	}

	private static function sniff( string $path ): ?string {
		$mime = null;
		if ( class_exists( \finfo::class ) ) {
			$mime = ( new \finfo( FILEINFO_MIME_TYPE ) )->file( $path ) ?: null;
		} else {
			$head = (string) file_get_contents( $path, false, null, 0, 12 );
			$mime = match ( true ) {
				str_starts_with( $head, "\x89PNG\r\n\x1a\n" )                         => 'image/png',
				str_starts_with( $head, "\xFF\xD8\xFF" )                              => 'image/jpeg',
				str_starts_with( $head, 'RIFF' ) && 'WEBP' === substr( $head, 8, 4 ) => 'image/webp',
				str_starts_with( $head, '%PDF-' )                                     => 'application/pdf',
				default                                                               => null,
			};
		}
		return isset( self::TYPES[ $mime ] ) ? $mime : null;
	}
}
