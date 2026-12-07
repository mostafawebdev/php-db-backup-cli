<?php
/**
 * Command line: run, verify, list, rotate.
 *
 * Settings come from flags first, then environment variables, then defaults, so a
 * cron job can keep credentials in the environment and out of the command line.
 */

declare( strict_types = 1 );

namespace Dumpkit;

final class Cli {

	/**
	 * @param string[] $argv Arguments after the script name.
	 * @return int Exit code.
	 */
	public static function run( array $argv ): int {
		$command = $argv[0] ?? 'help';
		$options = self::parse( array_slice( $argv, 1 ) );

		switch ( $command ) {
			case 'run':
				return self::command_run( $options );
			case 'verify':
				return self::command_verify( $options );
			case 'list':
				return self::command_list( $options );
			case 'rotate':
				return self::command_rotate( $options );
			case 'help':
			case '--help':
			case '-h':
				fwrite( STDOUT, self::usage() );
				return 0;
			default:
				fwrite( STDERR, 'Unknown command: ' . $command . "\n\n" . self::usage() );
				return 2;
		}
	}

	/**
	 * @return string
	 */
	public static function usage(): string {
		return <<<'TXT'
dbbackup: dump, compress, verify, rotate and upload a MySQL backup.

  dbbackup run      Take a backup and do the whole sequence.
  dbbackup verify   Re-check the newest backups, or a named file.
  dbbackup list     Show the backups on disk, newest first.
  dbbackup rotate   Apply retention without taking a new backup.

Common options:
  --dir <path>          Where backups live. Default ./backups, or $BACKUP_DIR.
  --database <name>     Database to dump. Default $BACKUP_DATABASE.
  --keep-daily <n>      Daily copies to keep. Default 7, or $BACKUP_KEEP_DAILY.
  --keep-weekly <n>     Weekly copies to keep. Default 4, or $BACKUP_KEEP_WEEKLY.

run options:
  --host --port --user --password   MySQL connection. Password defaults to $BACKUP_PASSWORD.
  --dump-command <cmd>  Replace mysqldump with any command that writes SQL to stdout.
  --no-upload           Skip the S3 upload even when storage is configured.
  --upload              Upload after verifying. Configured with:
                        $S3_ENDPOINT $S3_REGION $S3_BUCKET $S3_KEY $S3_SECRET $S3_PREFIX
  --dry-run             Do everything except upload and delete.

verify options:
  --file <path>         Check one file instead of the newest few.
  --all                 Check every backup in the directory.

Exit codes: 0 success, 1 a backup failed or verified badly, 2 bad usage.
TXT;
	}

	/**
	 * @param string[] $args Raw arguments.
	 * @return array<string,mixed>
	 */
	public static function parse( array $args ): array {
		$options = array();
		$count   = count( $args );

		for ( $i = 0; $i < $count; $i++ ) {
			$arg = $args[ $i ];

			if ( 0 !== strpos( $arg, '--' ) ) {
				continue;
			}

			$name  = substr( $arg, 2 );
			$value = true;

			if ( false !== strpos( $name, '=' ) ) {
				list( $name, $value ) = explode( '=', $name, 2 );
			} elseif ( isset( $args[ $i + 1 ] ) && 0 !== strpos( $args[ $i + 1 ], '--' ) ) {
				$value = $args[ $i + 1 ];
				$i++;
			}

			$options[ $name ] = $value;
		}

		return $options;
	}

	/**
	 * Flag, then environment, then default.
	 *
	 * @param array<string,mixed> $options Options.
	 * @param string              $flag    Flag name.
	 * @param string              $env     Environment variable.
	 * @param string              $default Default.
	 * @return string
	 */
	public static function setting( array $options, string $flag, string $env, string $default = '' ): string {
		if ( isset( $options[ $flag ] ) && is_string( $options[ $flag ] ) ) {
			return $options[ $flag ];
		}

		$value = getenv( $env );

		return false === $value || '' === $value ? $default : $value;
	}

	/**
	 * @param array<string,mixed> $options Options.
	 * @return int
	 */
	private static function command_run( array $options ): int {
		$dir  = rtrim( self::setting( $options, 'dir', 'BACKUP_DIR', 'backups' ), '/' );
		$name = self::setting( $options, 'database', 'BACKUP_DATABASE' );

		if ( '' === $name ) {
			fwrite( STDERR, "No database named. Pass --database or set BACKUP_DATABASE.\n" );
			return 2;
		}

		if ( ! is_dir( $dir ) && ! mkdir( $dir, 0755, true ) && ! is_dir( $dir ) ) {
			fwrite( STDERR, 'Could not create ' . $dir . "\n" );
			return 1;
		}

		$dry_run = isset( $options['dry-run'] );

		$config = array(
			'host'     => self::setting( $options, 'host', 'BACKUP_HOST', '127.0.0.1' ),
			'port'     => self::setting( $options, 'port', 'BACKUP_PORT', '3306' ),
			'user'     => self::setting( $options, 'user', 'BACKUP_USER', '' ),
			'password' => self::setting( $options, 'password', 'BACKUP_PASSWORD', '' ),
			'database' => $name,
		);

		$command = isset( $options['dump-command'] ) && is_string( $options['dump-command'] )
			? $options['dump-command']
			: Dumper::mysqldump_command( $config );

		$now      = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		$sql_path = $dir . '/' . $name . '.sql';
		$target   = $dir . '/' . Archive::name( $name, $now );

		fwrite( STDOUT, 'Dumping ' . $name . ' to ' . $target . "\n" );

		$dump = ( new Dumper( $command, $config ) )->run( $sql_path );

		if ( ! $dump['ok'] ) {
			@unlink( $sql_path );
			fwrite( STDERR, 'The dump failed (exit ' . $dump['exit'] . '): ' . $dump['stderr'] . "\n" );
			return 1;
		}

		fwrite( STDOUT, '  raw dump: ' . Bytes::format( $dump['bytes'] ) . "\n" );

		$compressed = Archive::compress( $sql_path, $target );
		@unlink( $sql_path );

		if ( ! $compressed['ok'] ) {
			fwrite( STDERR, "Could not compress the dump.\n" );
			return 1;
		}

		fwrite( STDOUT, '  compressed: ' . Bytes::format( $compressed['bytes'] ) . "\n" );

		$result = Verifier::verify( $target );

		if ( ! $result['ok'] ) {
			fwrite( STDERR, "The dump did not verify:\n" );
			foreach ( $result['problems'] as $problem ) {
				fwrite( STDERR, '  - ' . $problem . "\n" );
			}
			return 1;
		}

		fwrite( STDOUT, '  verified: ' . $result['tables'] . " tables\n" );

		$checksum = Archive::checksum( $target );
		Archive::write_checksum( $target, $checksum );
		Archive::append_manifest(
			$dir . '/manifest.jsonl',
			array(
				'file'     => basename( $target ),
				'taken_at' => $now->format( 'c' ),
				'bytes'    => $compressed['bytes'],
				'tables'   => $result['tables'],
				'sha256'   => $checksum,
			)
		);

		fwrite( STDOUT, '  sha256: ' . $checksum . "\n" );

		$s3 = new S3(
			array(
				'endpoint' => self::setting( $options, 's3-endpoint', 'S3_ENDPOINT', 'https://s3.amazonaws.com' ),
				'region'   => self::setting( $options, 's3-region', 'S3_REGION', 'us-east-1' ),
				'bucket'   => self::setting( $options, 's3-bucket', 'S3_BUCKET', '' ),
				'key'      => self::setting( $options, 's3-key', 'S3_KEY', '' ),
				'secret'   => self::setting( $options, 's3-secret', 'S3_SECRET', '' ),
				'prefix'   => self::setting( $options, 's3-prefix', 'S3_PREFIX', '' ),
			)
		);

		$upload = isset( $options['upload'] ) || $s3->configured();

		if ( $upload && ! isset( $options['no-upload'] ) ) {
			if ( $dry_run ) {
				fwrite( STDOUT, "  would upload to s3://" . $s3->object_key( basename( $target ) ) . " (dry run)\n" );
			} else {
				$sent = $s3->put( $target, basename( $target ) );
				if ( ! $sent['ok'] ) {
					fwrite( STDERR, 'The upload failed (status ' . $sent['status'] . '): ' . $sent['message'] . "\n" );
					return 1;
				}
				fwrite( STDOUT, '  uploaded: s3://' . $s3->object_key( basename( $target ) ) . "\n" );
			}
		}

		$plan = Rotator::plan( self::backups( $dir ), (int) self::setting( $options, 'keep-daily', 'BACKUP_KEEP_DAILY', '7' ), (int) self::setting( $options, 'keep-weekly', 'BACKUP_KEEP_WEEKLY', '4' ) );

		if ( $dry_run ) {
			fwrite( STDOUT, '  would delete: ' . ( $plan['delete'] ? implode( ', ', array_map( 'basename', $plan['delete'] ) ) : 'nothing' ) . " (dry run)\n" );
		} else {
			$deleted = Rotator::apply( $plan );
			fwrite( STDOUT, '  rotated: kept ' . count( $plan['keep'] ) . ', deleted ' . count( $deleted ) . "\n" );
		}

		return 0;
	}

	/**
	 * @param array<string,mixed> $options Options.
	 * @return int
	 */
	private static function command_verify( array $options ): int {
		$dir   = rtrim( self::setting( $options, 'dir', 'BACKUP_DIR', 'backups' ), '/' );
		$files = array();

		if ( isset( $options['file'] ) && is_string( $options['file'] ) ) {
			$files = array( $options['file'] );
		} else {
			$all   = self::backups( $dir );
			$files = isset( $options['all'] ) ? $all : array_slice( $all, 0, 3 );
		}

		if ( empty( $files ) ) {
			fwrite( STDERR, "No backups found in " . $dir . "\n" );
			return 1;
		}

		$failed = 0;

		foreach ( $files as $file ) {
			$result = Verifier::verify( $file );

			if ( $result['ok'] ) {
				fwrite( STDOUT, 'ok    ' . basename( $file ) . ' (' . $result['tables'] . ' tables, ' . Bytes::format( $result['bytes'] ) . ")\n" );
			} else {
				$failed++;
				fwrite( STDOUT, 'FAIL  ' . basename( $file ) . ': ' . implode( ' ', $result['problems'] ) . "\n" );
			}
		}

		fwrite( STDOUT, count( $files ) . ' checked, ' . $failed . " failed\n" );

		return $failed > 0 ? 1 : 0;
	}

	/**
	 * @param array<string,mixed> $options Options.
	 * @return int
	 */
	private static function command_list( array $options ): int {
		$dir   = rtrim( self::setting( $options, 'dir', 'BACKUP_DIR', 'backups' ), '/' );
		$files = self::backups( $dir );

		if ( empty( $files ) ) {
			fwrite( STDOUT, "No backups in " . $dir . "\n" );
			return 0;
		}

		foreach ( $files as $file ) {
			$at = Archive::timestamp( $file );

			fwrite(
				STDOUT,
				sprintf(
					"%-28s %10s  %s\n",
					basename( $file ),
					Bytes::format( (int) filesize( $file ) ),
					$at ? $at->format( 'Y-m-d H:i' ) . ' UTC' : 'unrecognised name'
				)
			);
		}

		return 0;
	}

	/**
	 * @param array<string,mixed> $options Options.
	 * @return int
	 */
	private static function command_rotate( array $options ): int {
		$dir  = rtrim( self::setting( $options, 'dir', 'BACKUP_DIR', 'backups' ), '/' );
		$plan = Rotator::plan(
			self::backups( $dir ),
			(int) self::setting( $options, 'keep-daily', 'BACKUP_KEEP_DAILY', '7' ),
			(int) self::setting( $options, 'keep-weekly', 'BACKUP_KEEP_WEEKLY', '4' )
		);

		if ( isset( $options['dry-run'] ) ) {
			fwrite( STDOUT, 'Would delete ' . count( $plan['delete'] ) . " files:\n" );
			foreach ( $plan['delete'] as $file ) {
				fwrite( STDOUT, '  ' . basename( $file ) . "\n" );
			}
			return 0;
		}

		$deleted = Rotator::apply( $plan );
		fwrite( STDOUT, 'Kept ' . count( $plan['keep'] ) . ', deleted ' . count( $deleted ) . "\n" );

		return 0;
	}

	/**
	 * Backup files in a directory, newest first.
	 *
	 * @param string $dir Directory.
	 * @return string[]
	 */
	public static function backups( string $dir ): array {
		if ( ! is_dir( $dir ) ) {
			return array();
		}

		$files = glob( $dir . '/*' . Archive::SUFFIX ) ?: array();

		usort(
			$files,
			static function ( string $a, string $b ): int {
				$left  = Archive::timestamp( $a );
				$right = Archive::timestamp( $b );

				if ( null === $left || null === $right ) {
					return strcmp( $b, $a );
				}

				return $right <=> $left;
			}
		);

		return $files;
	}
}
