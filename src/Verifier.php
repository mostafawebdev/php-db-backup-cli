<?php
/**
 * The part that turns "the backup ran" into "the backup is restorable".
 *
 * A dump that gzips is not necessarily a dump that restores. The checks here are
 * cheap and catch the three ways a backup is silently broken: the stream is
 * truncated, the file is empty, and the dump stopped halfway through a table.
 */

declare( strict_types = 1 );

namespace Dumpkit;

final class Verifier {

	/**
	 * @param string $path Compressed dump.
	 * @return array{ok:bool,problems:string[],tables:int,bytes:int}
	 */
	public static function verify( string $path ): array {
		$problems = array();

		if ( ! is_file( $path ) ) {
			return array( 'ok' => false, 'problems' => array( 'The file does not exist.' ), 'tables' => 0, 'bytes' => 0 );
		}

		$bytes = (int) filesize( $path );
		if ( 0 === $bytes ) {
			return array( 'ok' => false, 'problems' => array( 'The file is empty.' ), 'tables' => 0, 'bytes' => 0 );
		}

		$handle = gzopen( $path, 'rb' );
		if ( false === $handle ) {
			return array( 'ok' => false, 'problems' => array( 'The file is not a readable gzip stream.' ), 'tables' => 0, 'bytes' => $bytes );
		}

		$tables   = 0;
		$tail     = '';
		$readable = true;

		while ( ! gzeof( $handle ) ) {
			$chunk = gzread( $handle, 1 << 20 );
			if ( false === $chunk ) {
				$readable = false;
				break;
			}

			$tables += preg_match_all( '/^CREATE TABLE /m', $chunk );
			$tail    = substr( $tail . $chunk, -4096 );
		}

		gzclose( $handle );

		if ( ! $readable ) {
			$problems[] = 'The gzip stream is truncated or corrupt.';
		}

		if ( 0 === $tables ) {
			$problems[] = 'The dump contains no CREATE TABLE statement.';
		}

		if ( false === strpos( $tail, '-- Dump completed' ) && false === strpos( $tail, 'Dump completed on' ) ) {
			$problems[] = 'The dump has no completion marker, so it probably stopped early.';
		}

		return array(
			'ok'       => empty( $problems ),
			'problems' => $problems,
			'tables'   => $tables,
			'bytes'    => $bytes,
		);
	}
}
