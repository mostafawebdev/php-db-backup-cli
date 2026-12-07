<?php
/**
 * Human-readable sizes, and nothing else.
 */

declare( strict_types = 1 );

namespace Dumpkit;

final class Bytes {

	/**
	 * @param int|float $bytes Size in bytes.
	 * @param int       $precision Decimals for the unit.
	 * @return string
	 */
	public static function format( $bytes, int $precision = 1 ): string {
		$bytes = (float) $bytes;
		$units = array( 'B', 'KB', 'MB', 'GB', 'TB' );

		$power = $bytes > 0 ? (int) floor( log( $bytes, 1024 ) ) : 0;
		$power = min( $power, count( $units ) - 1 );

		$value = $bytes / ( 1024 ** $power );

		return ( 0 === $power ? (string) (int) $value : number_format( $value, $precision ) ) . ' ' . $units[ $power ];
	}
}
