<?php
/**
 * Retention: keep the last N daily backups and the last N weekly ones, delete the
 * rest.
 *
 * "Weekly" means the newest backup in each ISO week. That way a shop that takes
 * hourly backups does not lose the weekly ones just because it also has seven
 * dailies, and a week with a single backup keeps that one.
 */

declare( strict_types = 1 );

namespace Dumpkit;

final class Rotator {

	/**
	 * Decide what to keep.
	 *
	 * @param string[] $files       Paths, in any order.
	 * @param int      $keep_daily  How many daily backups to keep.
	 * @param int      $keep_weekly How many weekly backups to keep.
	 * @return array{keep:string[],delete:string[]}
	 */
	public static function plan( array $files, int $keep_daily = 7, int $keep_weekly = 4 ): array {
		$dated = array();

		foreach ( $files as $file ) {
			$at = Archive::timestamp( $file );
			if ( null === $at ) {
				continue;
			}
			$dated[ $file ] = $at;
		}

		// Newest first, which is the order the two passes below want.
		uasort(
			$dated,
			static function ( \DateTimeImmutable $a, \DateTimeImmutable $b ): int {
				return $b <=> $a;
			}
		);

		$keep = array();

		$daily = 0;
		foreach ( $dated as $file => $at ) {
			if ( $daily < $keep_daily ) {
				$keep[ $file ] = true;
				$daily++;
			}
		}

		$weeks = array();
		foreach ( $dated as $file => $at ) {
			$week = $at->format( 'o-W' );
			if ( isset( $weeks[ $week ] ) ) {
				continue;
			}

			$weeks[ $week ] = $file;
			if ( count( $weeks ) <= $keep_weekly ) {
				$keep[ $file ] = true;
			}
		}

		$delete = array();
		foreach ( $dated as $file => $at ) {
			if ( ! isset( $keep[ $file ] ) ) {
				$delete[] = $file;
			}
		}

		$keep_files = array_keys( $keep );
		sort( $keep_files );
		sort( $delete );

		return array( 'keep' => $keep_files, 'delete' => $delete );
	}

	/**
	 * Apply a plan, removing each file and its checksum sidecar.
	 *
	 * @param array{keep:string[],delete:string[]} $plan Plan.
	 * @return string[] Files actually deleted.
	 */
	public static function apply( array $plan ): array {
		$deleted = array();

		foreach ( $plan['delete'] as $file ) {
			if ( ! is_file( $file ) ) {
				continue;
			}

			if ( @unlink( $file ) ) {
				$deleted[] = $file;
			}

			if ( is_file( $file . '.sha256' ) ) {
				@unlink( $file . '.sha256' );
			}
		}

		return $deleted;
	}
}
