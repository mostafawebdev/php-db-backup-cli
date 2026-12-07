<?php
/**
 * A single PUT to S3-compatible storage, signed with Signature Version 4.
 *
 * Deliberately not the AWS SDK: this needs one request, and the SDK pulls in a
 * dependency tree that a backup cron job should not have to install. The signing
 * key is derived per region and per day, and the payload is sent hashed, so a
 * truncated upload fails at the server instead of landing as a short object.
 */

declare( strict_types = 1 );

namespace Dumpkit;

final class S3 {

	private string $endpoint;
	private string $region;
	private string $bucket;
	private string $key_id;
	private string $secret;
	private string $prefix;

	/**
	 * @param array<string,string> $config Settings: endpoint, region, bucket, key, secret, prefix.
	 */
	public function __construct( array $config ) {
		$this->endpoint = rtrim( $config['endpoint'] ?? 'https://s3.amazonaws.com', '/' );
		$this->region   = $config['region'] ?? 'us-east-1';
		$this->bucket   = $config['bucket'] ?? '';
		$this->key_id   = $config['key'] ?? '';
		$this->secret   = $config['secret'] ?? '';
		$this->prefix   = trim( $config['prefix'] ?? '', '/' );
	}

	/**
	 * @return bool
	 */
	public function configured(): bool {
		return '' !== $this->bucket && '' !== $this->key_id && '' !== $this->secret;
	}

	/**
	 * @param string $name Object name, relative to the prefix.
	 * @return string
	 */
	public function object_key( string $name ): string {
		return '' === $this->prefix ? $name : $this->prefix . '/' . $name;
	}

	/**
	 * Upload one file.
	 *
	 * @param string             $path File to send.
	 * @param string             $name Object name.
	 * @param \DateTimeImmutable $now  Time used for signing, injectable for tests.
	 * @return array{ok:bool,status:int,message:string}
	 */
	public function put( string $path, string $name, ?\DateTimeImmutable $now = null ): array {
		if ( ! $this->configured() ) {
			return array( 'ok' => false, 'status' => 0, 'message' => 'S3 is not configured.' );
		}

		if ( ! is_file( $path ) ) {
			return array( 'ok' => false, 'status' => 0, 'message' => 'No such file: ' . $path );
		}

		$body    = (string) file_get_contents( $path );
		$payload = hash( 'sha256', $body );
		$key     = $this->object_key( $name );
		$url     = $this->endpoint . '/' . $this->bucket . '/' . $key;

		$headers = $this->sign( 'PUT', $url, $body, $now );

		$context = stream_context_create(
			array(
				'http' => array(
					'method'        => 'PUT',
					'header'        => $headers,
					'content'       => $body,
					'ignore_errors' => true,
					'timeout'       => 120,
				),
			)
		);

		$response = @file_get_contents( $url, false, $context );
		$status   = 0;
		$message  = '';

		foreach ( $http_response_header ?? array() as $line ) {
			if ( preg_match( '#^HTTP/\S+\s+(\d{3})#', $line, $match ) ) {
				$status = (int) $match[1];
			}
		}

		if ( false === $response ) {
			$error   = error_get_last();
			$message = $error['message'] ?? 'The upload failed.';
		} elseif ( $status >= 300 ) {
			$message = substr( strip_tags( (string) $response ), 0, 300 );
		}

		return array(
			'ok'      => $status >= 200 && $status < 300,
			'status'  => $status,
			'message' => $message,
		);
	}

	/**
	 * Build the signed headers.
	 *
	 * @param string             $method HTTP method.
	 * @param string             $url    Full URL.
	 * @param string             $body   Request body.
	 * @param \DateTimeImmutable $now    Signing time.
	 * @return string[] Header lines.
	 */
	public function sign( string $method, string $url, string $body, ?\DateTimeImmutable $now = null ): array {
		$now = $now ?? new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );

		$parts  = parse_url( $url );
		$host   = ( $parts['host'] ?? '' ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
		$path   = $parts['path'] ?? '/';
		$query  = $parts['query'] ?? '';

		$amz_date = $now->format( 'Ymd\THis\Z' );
		$day      = $now->format( 'Ymd' );
		$scope    = $day . '/' . $this->region . '/s3/aws4_request';

		$payload_hash = hash( 'sha256', $body );

		$canonical_headers = "host:" . $host . "\n"
			. "x-amz-content-sha256:" . $payload_hash . "\n"
			. "x-amz-date:" . $amz_date . "\n";

		$signed_headers = 'host;x-amz-content-sha256;x-amz-date';

		$canonical_request = implode(
			"\n",
			array(
				$method,
				self::canonical_uri( $path ),
				self::canonical_query( $query ),
				$canonical_headers,
				$signed_headers,
				$payload_hash,
			)
		);

		$string_to_sign = implode(
			"\n",
			array(
				'AWS4-HMAC-SHA256',
				$amz_date,
				$scope,
				hash( 'sha256', $canonical_request ),
			)
		);

		$signature = hash_hmac( 'sha256', $string_to_sign, $this->signing_key( $day ) );

		return array(
			'Host: ' . $host,
			'x-amz-content-sha256: ' . $payload_hash,
			'x-amz-date: ' . $amz_date,
			'Authorization: AWS4-HMAC-SHA256 Credential=' . $this->key_id . '/' . $scope
				. ', SignedHeaders=' . $signed_headers
				. ', Signature=' . $signature,
		);
	}

	/**
	 * The derived signing key: date, then region, then service, then "aws4_request".
	 *
	 * @param string $day Date in Ymd.
	 * @return string Raw key.
	 */
	public function signing_key( string $day, ?string $service = null ): string {
		$service = $service ?? 's3';
		$key     = hash_hmac( 'sha256', $day, 'AWS4' . $this->secret, true );
		$key     = hash_hmac( 'sha256', $this->region, $key, true );
		$key     = hash_hmac( 'sha256', $service, $key, true );

		return hash_hmac( 'sha256', 'aws4_request', $key, true );
	}

	/**
	 * @param string $path Path.
	 * @return string
	 */
	public static function canonical_uri( string $path ): string {
		if ( '' === $path ) {
			return '/';
		}

		$segments = explode( '/', $path );
		$encoded  = array_map(
			static function ( string $segment ): string {
				return rawurlencode( $segment );
			},
			$segments
		);

		return implode( '/', $encoded );
	}

	/**
	 * @param string $query Query string.
	 * @return string
	 */
	public static function canonical_query( string $query ): string {
		if ( '' === $query ) {
			return '';
		}

		$pairs = array();
		foreach ( explode( '&', $query ) as $pair ) {
			if ( '' === $pair ) {
				continue;
			}

			$bits  = explode( '=', $pair, 2 );
			$name  = rawurlencode( rawurldecode( $bits[0] ) );
			$value = rawurlencode( rawurldecode( $bits[1] ?? '' ) );

			$pairs[] = array( $name, $value );
		}

		usort(
			$pairs,
			static function ( array $a, array $b ): int {
				return $a[0] === $b[0] ? strcmp( $a[1], $b[1] ) : strcmp( $a[0], $b[0] );
			}
		);

		return implode(
			'&',
			array_map(
				static function ( array $pair ): string {
					return $pair[0] . '=' . $pair[1];
				},
				$pairs
			)
		);
	}
}
