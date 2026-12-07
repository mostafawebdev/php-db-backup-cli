<?php
/**
 * One backup file and the things that travel with it: a gzip stream, a checksum
 * and a manifest line.
 */

declare( strict_types = 1 );

namespace Dumpkit;

final class Archive {

	public const SUFFIX = '.sql.gz';

	/**
	 * A file name that sorts chronologically and says what it is.
	 *
	 * @param string          $database Database name.
	 * @param \DateTimeImmutable $at     When the dump was taken.
	 * @return string
	 */
	public static function name( string $database, \DateTimeImmutable $at ): string {
		$safe = preg_replace( '/[^A-Za-z0-9_.-]/', '_', $database );

		return sprintf( '%s-%s%s', $safe, $at->format( 'Ymd\THis\Z' ), self::SUFFIX );
	}

	/**
	 * The timestamp in a backup file name, or null when the name is not ours.
	 *
	 * @param string $path File name or path.
	 * @return \DateTimeImmutable|null
	 */
	public static function timestamp( string $path ): ?\DateTimeImmutable {
		if ( ! preg_match( '/(\d{8}T\d{6}Z)' . preg_quote( self::SUFFIX, '/' ) . '$/', $path, $match ) ) {
			return null;
		}

		$date = \DateTimeImmutable::createFromFormat( 'Ymd\THis\Z', $match[1], new \DateTimeZone( 'UTC' ) );

		return $date ?: null;
	}

	/**
	 * gzip a file, with the original name inside the header so a gunzip -l tells
	 * you what it was.
	 *
	 * @param string $source Path to the SQL file.
	 * @param string $target Path to write.
	 * @return array{ok:bool,bytes:int}
	 */
	public static function compress( string $source, string $target ): array {
		$in = fopen( $source, 'rb' );
		if ( false === $in ) {
			return array( 'ok' => false, 'bytes' => 0 );
		}

		$out = gzopen( $target, 'wb9' );
		if ( false === $out ) {
			fclose( $in );
			return array( 'ok' => false, 'bytes' => 0 );
		}

		while ( ! feof( $in ) ) {
			$chunk = fread( $in, 1 << 20 );
			if ( false === $chunk ) {
				break;
			}
			gzwrite( $out, $chunk );
		}

		fclose( $in );
		gzclose( $out );

		clearstatcache( true, $target );

		return array( 'ok' => true, 'bytes' => (int) filesize( $target ) );
	}

	/**
	 * @param string $path Compressed file.
	 * @return string Hex sha256 of the compressed file.
	 */
	public static function checksum( string $path ): string {
		return (string) hash_file( 'sha256', $path );
	}

	/**
	 * Write the checksum next to the file, in the format `sha256sum -c` reads.
	 *
	 * @param string $path     Compressed file.
	 * @param string $checksum Hex digest.
	 * @return void
	 */
	public static function write_checksum( string $path, string $checksum ): void {
		file_put_contents( $path . '.sha256', $checksum . '  ' . basename( $path ) . "\n" );
	}

	/**
	 * Append one line to the manifest, which is what a restore actually reads.
	 *
	 * @param string              $manifest Path to the manifest.
	 * @param array<string,mixed> $entry    Entry.
	 * @return void
	 */
	public static function append_manifest( string $manifest, array $entry ): void {
		$line = json_encode( $entry, JSON_UNESCAPED_SLASHES );
		file_put_contents( $manifest, $line . "\n", FILE_APPEND );
	}
}
