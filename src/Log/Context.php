<?php

namespace UPGeoSEO\Square\Log;

defined( 'ABSPATH' ) || exit;

final class Context {

	/**
	 * @var array<int, array{job: string, order_id: int}>
	 */
	private static $stack = array();

	/**
	 * @template T
	 * @param string          $job      Job: full, counts, match, write or settle.
	 * @param callable(): T   $callback The work.
	 * @return T
	 */
	public static function with( string $job, int $order_id, callable $callback ) {
		self::$stack[] = array(
			'job'      => $job,
			'order_id' => $order_id,
		);
		try {
			return $callback();
		} finally {
			array_pop( self::$stack );
		}
	}

	/**
	 * @return array{job: string, order_id: int}
	 */
	public static function current(): array {
		$last = end( self::$stack );
		return false === $last ? array(
			'job'      => '',
			'order_id' => 0,
		) : $last;
	}
}
