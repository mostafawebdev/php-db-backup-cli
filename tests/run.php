<?php
/**
 * The whole suite. No PHPUnit, no composer: run it with `php tests/run.php`.
 *
 * It covers the four things that actually break a backup job: the dump is
 * incomplete, retention deletes something it should have kept, the upload is
 * signed wrong, and the command line reports success when a step failed.
 */

declare( strict_types = 1 );

require_once __DIR__ . '/../src/bootstrap.php';

use Dumpkit\Archive;
use Dumpkit\Bytes;
use Dumpkit\Cli;
use Dumpkit\Rotator;
use Dumpkit\S3;
use Dumpkit\Verifier;

$checks = 0;
$failed = 0;

/**
 * @param bool   $condition What must hold.
 * @param string $label     What is being checked.
 * @param string $detail    Shown when it fails.
 * @return void
 */
function check( bool $condition, string $label, string $detail = '' ): void {
	global $checks, $failed;

	$checks++;

	if ( $condition ) {
		return;
	}

	$failed++;
	echo 'FAIL  ' . $label . ( '' !== $detail ? ' -- ' . $detail : '' ) . "\n";
}

/**
 * @param mixed $expected Expected value.
 * @param mixed $actual   Actual value.
 * @param string $label   Label.
 * @return void
 */
function same( $expected, $actual, string $label ): void {
	check(
		$expected === $actual,
		$label,
		'expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true )
	);
}

/**
 * @return string
 */
function scratch(): string {
	$dir = sys_get_temp_dir() . '/dbbackup-test-' . bin2hex( random_bytes( 4 ) );
	mkdir( $dir, 0755, true );

	return $dir;
}

/**
 * A dump that looks like mysqldump output.
 *
 * @param int $tables How many tables.
 * @param bool $complete Whether to include the completion marker.
 * @return string
 */
function dump_sql( int $tables = 2, bool $complete = true ): string {
	$sql = "-- MySQL dump 10.13\n\n";

	for ( $i = 1; $i <= $tables; $i++ ) {
		$sql .= "DROP TABLE IF EXISTS `t{$i}`;\n";
		$sql .= "CREATE TABLE `t{$i}` (\n  `id` int NOT NULL\n);\n";
		$sql .= "INSERT INTO `t{$i}` VALUES (1),(2),(3);\n";
	}

	if ( $complete ) {
		$sql .= "\n-- Dump completed on 2026-01-01  3:04:05\n";
	}

	return $sql;
}

/**
 * @param string $path File.
 * @param string $sql  Contents.
 * @return void
 */
function write_gz( string $path, string $sql ): void {
	$handle = gzopen( $path, 'wb9' );
	gzwrite( $handle, $sql );
	gzclose( $handle );
}

// ---------------------------------------------------------------------------
// Sizes
// ---------------------------------------------------------------------------

same( '0 B', Bytes::format( 0 ), 'zero bytes' );
same( '512 B', Bytes::format( 512 ), 'bytes stay whole numbers' );
same( '1.0 KB', Bytes::format( 1024 ), 'kilobytes' );
same( '1.5 MB', Bytes::format( 1024 * 1024 * 1.5 ), 'megabytes' );
same( '2.0 GB', Bytes::format( 2 * 1024 ** 3 ), 'gigabytes' );

// ---------------------------------------------------------------------------
// Names
// ---------------------------------------------------------------------------

$at = new DateTimeImmutable( '2026-03-04 05:06:07', new DateTimeZone( 'UTC' ) );
same( 'shop-20260304T050607Z.sql.gz', Archive::name( 'shop', $at ), 'file name carries the UTC time' );
same( 'my_shop-20260304T050607Z.sql.gz', Archive::name( 'my/shop', $at ), 'unsafe characters are replaced' );

$parsed = Archive::timestamp( 'shop-20260304T050607Z.sql.gz' );
check( null !== $parsed, 'a backup name parses' );
same( '2026-03-04 05:06:07', $parsed ? $parsed->format( 'Y-m-d H:i:s' ) : '', 'parsed time matches the name' );
same( null, Archive::timestamp( 'shop-latest.sql.gz' ), 'a name without a timestamp does not parse' );
same( null, Archive::timestamp( 'notes.sql.gz' ), 'an unrelated gzip is not a backup' );

// ---------------------------------------------------------------------------
// Compression and checksums
// ---------------------------------------------------------------------------

$dir = scratch();

file_put_contents( $dir . '/dump.sql', dump_sql( 3 ) );
$compressed = Archive::compress( $dir . '/dump.sql', $dir . '/dump.sql.gz' );
check( $compressed['ok'], 'compression succeeds' );
check( $compressed['bytes'] > 0, 'the compressed file is not empty' );
check( $compressed['bytes'] < filesize( $dir . '/dump.sql' ), 'compression actually shrinks the dump' );
check( 0 === strpos( (string) file_get_contents( $dir . '/dump.sql.gz' ), "\x1f\x8b" ), 'the output starts with the gzip magic bytes' );

$checksum = Archive::checksum( $dir . '/dump.sql.gz' );
same( 64, strlen( $checksum ), 'the checksum is a sha256 digest' );
Archive::write_checksum( $dir . '/dump.sql.gz', $checksum );
$sidecar = (string) file_get_contents( $dir . '/dump.sql.gz.sha256' );
check( 0 === strpos( $sidecar, $checksum ), 'the sidecar starts with the digest' );
check( false !== strpos( $sidecar, 'dump.sql.gz' ), 'the sidecar names the file, so sha256sum -c works' );

// ---------------------------------------------------------------------------
// Verification
// ---------------------------------------------------------------------------

$result = Verifier::verify( $dir . '/dump.sql.gz' );
check( $result['ok'], 'a complete dump verifies', implode( ' ', $result['problems'] ) );
same( 3, $result['tables'], 'verification counts the tables' );

$no_marker = $dir . '/no-marker.sql.gz';
write_gz( $no_marker, dump_sql( 2, false ) );
$result = Verifier::verify( $no_marker );
check( ! $result['ok'], 'a dump without the completion marker fails' );
check( in_array( 'The dump has no completion marker, so it probably stopped early.', $result['problems'], true ), 'the missing marker is named' );

$empty = $dir . '/empty.sql.gz';
file_put_contents( $empty, '' );
$result = Verifier::verify( $empty );
check( ! $result['ok'], 'an empty file fails' );
check( in_array( 'The file is empty.', $result['problems'], true ), 'the empty file is named' );

$not_sql = $dir . '/not-sql.sql.gz';
write_gz( $not_sql, "-- Dump completed on 2026-01-01\n" );
$result = Verifier::verify( $not_sql );
check( ! $result['ok'], 'a dump with no tables fails' );
check( in_array( 'The dump contains no CREATE TABLE statement.', $result['problems'], true ), 'the missing tables are named' );

// Truncation: cut the gzip stream in half and make sure that is caught. This is
// the failure that matters, because half a dump still opens.
$truncated = $dir . '/truncated.sql.gz';
$whole     = (string) file_get_contents( $dir . '/dump.sql.gz' );
file_put_contents( $truncated, substr( $whole, 0, (int) ( strlen( $whole ) / 2 ) ) );
$result = Verifier::verify( $truncated );
check( ! $result['ok'], 'a truncated dump fails' );

$missing = Verifier::verify( $dir . '/nothing-here.sql.gz' );
check( ! $missing['ok'], 'a missing file fails' );

// A dump big enough to span more than one read chunk must still verify: the
// completion marker lives in the last chunk, not the first.
$large = $dir . '/large.sql.gz';
write_gz( $large, dump_sql( 1 ) . str_repeat( "-- padding for the chunk boundary\n", 40000 ) . "-- Dump completed on 2026-01-01\n" );
$result = Verifier::verify( $large );
check( $result['ok'], 'a multi-chunk dump verifies', implode( ' ', $result['problems'] ) );

// ---------------------------------------------------------------------------
// Retention
// ---------------------------------------------------------------------------

/**
 * @param int $days How many days of backups.
 * @param int $per_day Backups per day.
 * @return string[]
 */
function make_backups( int $days, int $per_day = 1 ): array {
	$files = array();
	$start = new DateTimeImmutable( '2026-01-01 02:00:00', new DateTimeZone( 'UTC' ) );

	for ( $d = 0; $d < $days; $d++ ) {
		for ( $h = 0; $h < $per_day; $h++ ) {
			$at      = $start->modify( '+' . $d . ' days' )->modify( '+' . ( $h * 12 ) . ' hours' );
			$files[] = '/backups/shop-' . $at->format( 'Ymd\THis\Z' ) . '.sql.gz';
		}
	}

	return $files;
}

// Thirty daily backups: the seven newest are the dailies, and the weekly pass
// only adds the weeks those seven do not already cover, which is the point of
// running both passes instead of one.
$plan = Rotator::plan( make_backups( 30 ), 7, 4 );
same( 9, count( $plan['keep'] ), 'seven dailies plus the two older weeks they do not cover are kept' );
same( 21, count( $plan['delete'] ), 'the rest are deleted' );
check( in_array( '/backups/shop-20260118T020000Z.sql.gz', $plan['keep'], true ), 'the week before last is kept as a weekly' );
check( in_array( '/backups/shop-20260111T020000Z.sql.gz', $plan['keep'], true ), 'the oldest weekly is kept' );
check( in_array( '/backups/shop-20260104T020000Z.sql.gz', $plan['delete'], true ), 'a week beyond the weekly limit is deleted' );
check( ! in_array( '/backups/shop-20260130T020000Z.sql.gz', $plan['delete'], true ), 'the newest backup is never deleted' );
check( in_array( '/backups/shop-20260130T020000Z.sql.gz', $plan['keep'], true ), 'the newest backup is kept' );
check( in_array( '/backups/shop-20260124T020000Z.sql.gz', $plan['keep'], true ), 'the seventh newest is kept' );
check( in_array( '/backups/shop-20260101T020000Z.sql.gz', $plan['delete'], true ), 'the oldest daily is deleted once it is not a weekly' );
same( 30, count( $plan['keep'] ) + count( $plan['delete'] ), 'every file is either kept or deleted' );

// Four backups a day: the daily limit counts files, not days, and the weekly
// pass still keeps one file per week beyond that window.
$plan = Rotator::plan( make_backups( 30, 4 ), 7, 4 );
same( 10, count( $plan['keep'] ), 'four backups a day keep the seven newest files plus three older weeks' );
same( count( $plan['keep'] ), count( array_unique( $plan['keep'] ) ), 'no file is counted twice' );
check( in_array( '/backups/shop-20260130T140000Z.sql.gz', $plan['keep'], true ), 'the newest file is kept' );

$plan = Rotator::plan( make_backups( 3 ), 7, 4 );
same( 3, count( $plan['keep'] ), 'fewer backups than the daily limit are all kept' );
same( 0, count( $plan['delete'] ), 'nothing is deleted when there is nothing to delete' );

$plan = Rotator::plan( array( '/backups/shop-20260101T020000Z.sql.gz', '/backups/notes.txt', '/backups/shop-latest.sql.gz' ), 7, 4 );
same( 1, count( $plan['keep'] ), 'only files that parse as backups are considered' );
same( 0, count( $plan['delete'] ), 'files that are not backups are left alone' );

// Retention keeps a week even when that week has only one backup, which is what
// a shop that backs up on weekdays needs.
$sparse = array();
foreach ( array( '2026-01-05', '2026-01-12', '2026-01-19', '2026-01-26', '2026-02-02' ) as $day ) {
	$sparse[] = '/backups/shop-' . str_replace( '-', '', $day ) . 'T020000Z.sql.gz';
}
$plan = Rotator::plan( $sparse, 1, 4 );
check( in_array( '/backups/shop-20260112T020000Z.sql.gz', $plan['keep'], true ), 'a week with one backup keeps it' );

$plan = Rotator::plan( make_backups( 10 ), 0, 0 );
same( 0, count( $plan['keep'] ), 'a zero limit keeps nothing' );
same( 10, count( $plan['delete'] ), 'a zero limit deletes everything' );

// ---------------------------------------------------------------------------
// Signing
// ---------------------------------------------------------------------------

$s3 = new S3(
	array(
		'endpoint' => 'https://s3.eu-west-1.amazonaws.com',
		'region'   => 'eu-west-1',
		'bucket'   => 'shop-backups',
		'key'      => 'AKIDEXAMPLE',
		'secret'   => 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY',
		'prefix'   => 'shop',
	)
);

check( $s3->configured(), 'storage counts as configured when bucket and keys are set' );
same( 'shop/shop-20260101T020000Z.sql.gz', $s3->object_key( 'shop-20260101T020000Z.sql.gz' ), 'the prefix is applied to the object name' );
same( 'shop-20260101T020000Z.sql.gz', ( new S3( array( 'bucket' => 'b', 'key' => 'k', 'secret' => 's' ) ) )->object_key( 'shop-20260101T020000Z.sql.gz' ), 'an empty prefix leaves the name alone' );
check( ! ( new S3( array( 'bucket' => '', 'key' => 'k', 'secret' => 's' ) ) )->configured(), 'storage without a bucket is not configured' );

// The documented SigV4 derivation: the signing key for this secret, date, region
// and service is a published value, so a change in the derivation shows up here.
$signer = new S3(
	array(
		'endpoint' => 'https://iam.amazonaws.com',
		'region'   => 'us-east-1',
		'bucket'   => 'shop-backups',
		'key'      => 'AKIDEXAMPLE',
		'secret'   => 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY',
	)
);
$derived = bin2hex( $signer->signing_key( '20150830', 'iam' ) );
same( 'c4afb1cc5771d871763a393e44b703571b55cc28424d1a5e86da6ed3c154a4b9', $derived, 'the signing key matches the documented derivation' );

$time    = new DateTimeImmutable( '2026-01-01 02:00:00', new DateTimeZone( 'UTC' ) );
$headers = $s3->sign( 'PUT', 'https://s3.eu-west-1.amazonaws.com/shop-backups/shop/shop-20260101T020000Z.sql.gz', 'body', $time );
$joined  = implode( "\n", $headers );

check( false !== strpos( $joined, 'Credential=AKIDEXAMPLE/20260101/eu-west-1/s3/aws4_request' ), 'the credential scope names the day, region and service' );
check( false !== strpos( $joined, 'SignedHeaders=host;x-amz-content-sha256;x-amz-date' ), 'the signed headers are listed' );
check( (bool) preg_match( '/Signature=[0-9a-f]{64}$/m', $joined ), 'the signature is 64 hex characters' );
check( false !== strpos( $joined, 'x-amz-date: 20260101T020000Z' ), 'the date header uses the signing time' );
same( hash( 'sha256', 'body' ), (string) ( preg_match( '/x-amz-content-sha256: ([0-9a-f]+)/', $joined, $m ) ? $m[1] : '' ), 'the payload hash is the hash of the body' );

$again = $s3->sign( 'PUT', 'https://s3.eu-west-1.amazonaws.com/shop-backups/shop/shop-20260101T020000Z.sql.gz', 'body', $time );
same( $headers, $again, 'signing the same request twice gives the same signature' );

$other = $s3->sign( 'PUT', 'https://s3.eu-west-1.amazonaws.com/shop-backups/shop/other.sql.gz', 'body', $time );
check( $headers !== $other, 'a different object name changes the signature' );
$other_body = $s3->sign( 'PUT', 'https://s3.eu-west-1.amazonaws.com/shop-backups/shop/shop-20260101T020000Z.sql.gz', 'different', $time );
check( $headers !== $other_body, 'a different body changes the signature' );

same( '/shop/shop-20260101T020000Z.sql.gz', S3::canonical_uri( '/shop/shop-20260101T020000Z.sql.gz' ), 'a plain path is unchanged' );
same( '/shop/a%20b.sql.gz', S3::canonical_uri( '/shop/a b.sql.gz' ), 'spaces are percent-encoded' );
same( '/', S3::canonical_uri( '' ), 'an empty path becomes the root' );
same( 'a=1&b=2', S3::canonical_query( 'b=2&a=1' ), 'query parameters are sorted' );
same( '', S3::canonical_query( '' ), 'an empty query stays empty' );
same( 'prefix=a%2Fb', S3::canonical_query( 'prefix=a/b' ), 'a slash in a value is encoded, not left raw' );

// ---------------------------------------------------------------------------
// The command line, end to end
// ---------------------------------------------------------------------------

$dir = scratch();

// A stand-in for mysqldump: prints a dump, then exits 0. The fixture lives in
// the scratch directory so a test run never leaves files in the repository.
file_put_contents( $dir . '/fixture.sql', dump_sql( 4 ) );
file_put_contents( $dir . '/fake-dump.sh', "#!/bin/sh\ncat " . escapeshellarg( $dir . '/fixture.sql' ) . "\n" );
chmod( $dir . '/fake-dump.sh', 0755 );

$code = Cli::run( array( 'run', '--dir', $dir . '/backups', '--database', 'shop', '--dump-command', $dir . '/fake-dump.sh', '--keep-daily', '7', '--keep-weekly', '4', '--no-upload' ) );
same( 0, $code, 'a good run exits 0' );

$files = glob( $dir . '/backups/*.sql.gz' );
same( 1, count( $files ), 'the run leaves one backup' );
check( is_file( $files[0] . '.sha256' ), 'the run writes a checksum sidecar' );
check( is_file( $dir . '/backups/manifest.jsonl' ), 'the run writes a manifest' );
check( ! is_file( $dir . '/backups/shop.sql' ), 'the uncompressed dump is removed' );

$entry = json_decode( (string) file_get_contents( $dir . '/backups/manifest.jsonl' ), true );
same( basename( $files[0] ), $entry['file'] ?? '', 'the manifest names the backup' );
same( 4, $entry['tables'] ?? 0, 'the manifest records the table count' );
same( Archive::checksum( $files[0] ), $entry['sha256'] ?? '', 'the manifest records the checksum' );

$code = Cli::run( array( 'verify', '--dir', $dir . '/backups' ) );
same( 0, $code, 'verify exits 0 on a good backup' );

// A dump command that fails must not leave a file behind, and must exit 1.
$code = Cli::run( array( 'run', '--dir', $dir . '/bad', '--database', 'shop', '--dump-command', 'sh -c "echo broken >&2; exit 3"', '--no-upload' ) );
same( 1, $code, 'a failing dump exits 1' );
same( 0, count( glob( $dir . '/bad/*.sql.gz' ) ), 'a failing dump leaves no backup' );
check( ! is_file( $dir . '/bad/shop.sql' ), 'a failing dump leaves no partial file' );

// A dump that stops early must be caught before it is kept.
file_put_contents( $dir . '/half-dump.sh', "#!/bin/sh\nprintf '%s' " . escapeshellarg( "-- MySQL dump\nCREATE TABLE `t1` (id int);\n" ) . "\n" );
chmod( $dir . '/half-dump.sh', 0755 );
$code = Cli::run( array( 'run', '--dir', $dir . '/half', '--database', 'shop', '--dump-command', $dir . '/half-dump.sh', '--no-upload' ) );
same( 1, $code, 'a dump without a completion marker fails the run' );
check( is_file( $dir . '/half/shop.sql' ) === false, 'the unverified dump is not kept as a backup' );

// Retention applies after a run.
$many = $dir . '/many';
mkdir( $many, 0755, true );
foreach ( make_backups( 12 ) as $fake ) {
	write_gz( $many . '/' . basename( $fake ), dump_sql( 1 ) );
}
$code = Cli::run( array( 'run', '--dir', $many, '--database', 'shop', '--dump-command', $dir . '/fake-dump.sh', '--keep-daily', '3', '--keep-weekly', '2', '--no-upload' ) );
same( 0, $code, 'a run with old backups exits 0' );
check( count( glob( $many . '/*.sql.gz' ) ) <= 5, 'retention trimmed the old backups' );
check( count( glob( $many . '/*.sql.gz' ) ) >= 3, 'retention kept the daily copies' );

$code = Cli::run( array( 'rotate', '--dir', $many, '--keep-daily', '1', '--keep-weekly', '0', '--dry-run' ) );
same( 0, $code, 'a dry run exits 0' );
$before = count( glob( $many . '/*.sql.gz' ) );
$code   = Cli::run( array( 'rotate', '--dir', $many, '--keep-daily', '1', '--keep-weekly', '0' ) );
same( 0, $code, 'rotate exits 0' );
same( 1, count( glob( $many . '/*.sql.gz' ) ), 'rotate keeps exactly one file' );
check( $before > 1, 'rotate had something to delete' );

$code = Cli::run( array( 'list', '--dir', $many ) );
same( 0, $code, 'list exits 0' );

$code = Cli::run( array( 'run', '--dir', $dir . '/nodatabase' ) );
same( 2, $code, 'a run without a database name is a usage error' );

$code = Cli::run( array( 'nonsense' ) );
same( 2, $code, 'an unknown command is a usage error' );

// Options parse the way cron jobs write them.
$options = Cli::parse( array( '--dir', '/backups', '--keep-daily=3', '--dry-run', '--database', 'shop' ) );
same( '/backups', $options['dir'] ?? '', 'a flag takes the next argument as its value' );
same( '3', $options['keep-daily'] ?? '', 'a flag accepts --name=value' );
same( true, $options['dry-run'] ?? null, 'a flag with no value is a boolean' );
same( 'shop', $options['database'] ?? '', 'flags keep their order' );

// The password never appears on the command line.
$command = Dumpkit\Dumper::mysqldump_command( array( 'database' => 'shop', 'user' => 'backup', 'password' => 'hunter2' ) );
check( false === strpos( $command, 'hunter2' ), 'the password is not in the command line' );
check( false !== strpos( $command, '--password="$MYSQL_PWD"' ), 'the password is read from the environment' );
check( false !== strpos( $command, '--single-transaction' ), 'the dump runs in one transaction' );
check( false !== strpos( $command, '--routines' ), 'the dump includes routines' );

// ---------------------------------------------------------------------------

echo "\n{$checks} checks, {$failed} failed\n";

exit( $failed > 0 ? 1 : 0 );
