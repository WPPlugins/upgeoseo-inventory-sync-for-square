<?php

namespace UPGeoSEO\Square\Log;

use UPGeoSEO\Square\Connection\ConnectionStore;
use UPGeoSEO\Square\Settings;

defined( 'ABSPATH' ) || exit;

final class CallLog {

	const SOURCE = 'upgeoseo-inventory-sync-for-square';

	const ACTION = 'upgeoseo_sq_api_call';

	const SQUARE = 'square';

	const BACKEND = 'backend';

	const BODY_LIMIT = 8192;

	const MESSAGE_LIMIT = 300;

	public static function hook(): void {
		add_action( self::ACTION, array( self::class, 'record' ) );
	}

	/**
	 * @param mixed $call The call, as the clients pass it: service, method, path, status, kind, code, message,
	 *                    duration_ms, request_body, response_body.
	 */
	public static function record( $call ): void {
		if ( ! is_array( $call ) || ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		$call    = self::normalize( $call );
		$where   = Context::current();
		$message = sprintf(
			'%1$s %2$s %3$s %4$d %5$s%6$s %7$d ms',
			$call['service'],
			$call['method'],
			$call['path'],
			$call['status'],
			$call['kind'],
			'' === $call['code'] ? '' : ' ' . $call['code'],
			$call['duration_ms']
		) . self::suffix( $where );
		$context = array(
			'source'        => self::SOURCE,
			'service'       => $call['service'],
			'method'        => $call['method'],
			'path'          => $call['path'],
			'status'        => $call['status'],
			'kind'          => $call['kind'],
			'code'          => $call['code'],
			'duration_ms'   => $call['duration_ms'],
			'job'           => $where['job'],
			'order_id'      => $where['order_id'],
			'error_message' => 'ok' === $call['kind'] ? '' : $call['message'],
		);

		$logger = wc_get_logger();
		$logger->log( 'ok' === $call['kind'] ? 'info' : 'error', $message, $context );
		if ( self::SQUARE === $call['service'] && Settings::log_bodies() ) {
			$logger->log(
				'debug',
				$message . ' bodies',
				$context + array(
					'request_body'  => self::cut( self::redact( (string) ( $call['request_body'] ?? '' ) ) ),
					'response_body' => self::cut( self::redact( (string) ( $call['response_body'] ?? '' ) ) ),
				)
			);
		}
	}

	/**
	 * @param string               $level   Log level: info, warning or error.
	 * @param array<string, mixed> $extra   More context.
	 */
	public static function decision( string $level, string $message, array $extra = array() ): void {
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		$where = Context::current();
		wc_get_logger()->log(
			$level,
			self::redact( $message ) . self::suffix( $where ),
			array(
				'source'   => self::SOURCE,
				'job'      => $where['job'],
				'order_id' => $where['order_id'],
			) + $extra
		);
	}

	public static function redact( string $text ): string {
		if ( '' === $text ) {
			return $text;
		}
		$token = ConnectionStore::token();
		if ( null !== $token && '' !== $token['token'] ) {
			$text = str_replace( $token['token'], '••••' . substr( $token['token'], -4 ), $text );
		}
		$secret = ConnectionStore::secret();
		if ( null !== $secret && '' !== $secret ) {
			$text = str_replace( $secret, '••••', $text );
		}
		return $text;
	}

	/**
	 * @param array<mixed> $call The call.
	 * @return array{service: string, method: string, path: string, status: int, kind: string, code: string, message: string, duration_ms: int, request_body: mixed, response_body: mixed}
	 */
	public static function normalize( array $call ): array {
		$message = self::redact( isset( $call['message'] ) && is_scalar( $call['message'] ) ? (string) $call['message'] : '' );
		return array(
			'service'       => self::BACKEND === ( $call['service'] ?? '' ) ? self::BACKEND : self::SQUARE,
			'method'        => isset( $call['method'] ) && is_string( $call['method'] ) ? $call['method'] : '',
			'path'          => isset( $call['path'] ) && is_string( $call['path'] ) ? $call['path'] : '',
			'status'        => isset( $call['status'] ) ? (int) $call['status'] : 0,
			'kind'          => isset( $call['kind'] ) && is_string( $call['kind'] ) ? $call['kind'] : '',
			'code'          => isset( $call['code'] ) && is_string( $call['code'] ) ? $call['code'] : '',
			'message'       => mb_substr( $message, 0, self::MESSAGE_LIMIT ),
			'duration_ms'   => isset( $call['duration_ms'] ) ? (int) $call['duration_ms'] : 0,
			'request_body'  => $call['request_body'] ?? '',
			'response_body' => $call['response_body'] ?? '',
		);
	}

	/**
	 * @param array{job: string, order_id: int} $where The context.
	 */
	private static function suffix( array $where ): string {
		if ( $where['order_id'] > 0 ) {
			return sprintf( ' (%1$s, order %2$d)', '' === $where['job'] ? 'call' : $where['job'], $where['order_id'] );
		}
		return '' === $where['job'] ? '' : ' (' . $where['job'] . ')';
	}

	private static function cut( string $text ): string {
		if ( strlen( $text ) <= self::BODY_LIMIT ) {
			return $text;
		}
		return function_exists( 'mb_strcut' ) ? mb_strcut( $text, 0, self::BODY_LIMIT, 'UTF-8' ) : self::cut_bytes( $text, self::BODY_LIMIT );
	}

	public static function cut_bytes( string $text, int $limit ): string {
		if ( strlen( $text ) <= $limit ) {
			return $text;
		}
		return (string) preg_replace( '/(?:[\xC0-\xDF]|[\xE0-\xEF][\x80-\xBF]?|[\xF0-\xF7][\x80-\xBF]{0,2})$/', '', substr( $text, 0, $limit ) );
	}
}
