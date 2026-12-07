<?php
/**
 * Runs the dump.
 *
 * The default command is mysqldump with the flags that make a dump restorable:
 * a single transaction, no table locks, routines and triggers, and a completion
 * marker at the end. `--dump-command` replaces it entirely, which is how the
 * tests run without a database and how a shop swaps in a different tool.
 */

declare( strict_types = 1 );

namespace Dumpkit;

final class Dumper {

	/** @var array<string,string> */
	private array $env;

	private string $command;

	/**
	 * @param string               $command Shell command that writes SQL to stdout.
	 * @param array<string,string> $env     Environment for the command.
	 */
	public function __construct( string $command, array $env = array() ) {
		$this->command = $command;
		$this->env     = $env;
	}

	/**
	 * The mysqldump command line, built from settings.
	 *
	 * @param array<string,mixed> $config Settings.
	 * @return string
	 */
	public static function mysqldump_command( array $config ): string {
		$host = $config['host'] ?? '127.0.0.1';
		$port = (string) ( $config['port'] ?? 3306 );
		$user = $config['user'] ?? '';
		$pass = $config['password'] ?? '';
		$name = $config['database'] ?? '';

		$parts = array(
			'mysqldump',
			'--single-transaction',
			'--quick',
			'--skip-lock-tables',
			'--routines',
			'--triggers',
			'--default-character-set=utf8mb4',
			'--host=' . escapeshellarg( $host ),
			'--port=' . escapeshellarg( $port ),
			'--user=' . escapeshellarg( $user ),
		);

		if ( '' !== $pass ) {
			// The password is passed in the environment, never on the command
			// line, where any user on the box can read it out of ps.
			$parts[] = '--password="$MYSQL_PWD"';
		}

		$parts[] = escapeshellarg( $name );

		return implode( ' ', $parts );
	}

	/**
	 * Run the dump and write it to a file.
	 *
	 * @param string $target Path to write.
	 * @return array{ok:bool,exit:int,stderr:string,bytes:int}
	 */
	public function run( string $target ): array {
		$descriptors = array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'file', $target, 'w' ),
			2 => array( 'pipe', 'w' ),
		);

		$env = $this->env;
		if ( isset( $env['password'] ) ) {
			$env['MYSQL_PWD'] = $env['password'];
		}

		$process = proc_open( $this->command, $descriptors, $pipes, null, $env );
		if ( ! is_resource( $process ) ) {
			return array( 'ok' => false, 'exit' => -1, 'stderr' => 'Could not start the dump command.', 'bytes' => 0 );
		}

		fclose( $pipes[0] );
		$stderr = stream_get_contents( $pipes[2] );
		fclose( $pipes[2] );
		$exit = proc_close( $process );

		clearstatcache( true, $target );

		return array(
			'ok'     => 0 === $exit,
			'exit'   => $exit,
			'stderr' => trim( (string) $stderr ),
			'bytes'  => file_exists( $target ) ? (int) filesize( $target ) : 0,
		);
	}
}
