<?php

namespace UPGeoSEO\Square\Backend;

defined( 'ABSPATH' ) || exit;

final class Signature {

	const HEADER = 'X-UPGeoSEO-Signature';

	const SITE_HEADER = 'X-UPGeoSEO-Site';

	const WINDOW = 300;

	/**
	 * @param string $raw    Raw body; the empty string for GET and DELETE.
	 */
	public static function sign( string $secret, string $raw, int $time ): string {
		return 't=' . $time . ',v1=' . self::mac( $secret, $raw, $time );
	}

	/**
	 * @return array{t: int, v1: string}|null
	 */
	public static function parse( string $header ): ?array {
		if ( ! preg_match( '/^t=(\d{1,12}),v1=([0-9a-f]{64})$/', $header, $match ) ) {
			return null;
		}
		return array(
			't'  => (int) $match[1],
			'v1' => $match[2],
		);
	}

	/**
	 * @param array{t: int, v1: string} $parsed parse().
	 */
	public static function verify( string $secret, array $parsed, string $raw, int $now ): bool {
		if ( abs( $now - $parsed['t'] ) > self::WINDOW ) {
			return false;
		}
		return hash_equals( self::mac( $secret, $raw, $parsed['t'] ), $parsed['v1'] );
	}

	private static function mac( string $secret, string $raw, int $time ): string {
		return hash_hmac( 'sha256', $time . '.' . $raw, $secret );
	}
}
