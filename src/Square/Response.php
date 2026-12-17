<?php

namespace UPGeoSEO\Square\Square;

defined( 'ABSPATH' ) || exit;

final class Response {

	const OK            = 'ok';
	const UNAUTHORIZED  = 'unauthorized';
	const FORBIDDEN     = 'forbidden';
	const NOT_FOUND     = 'not_found';
	const INVALID       = 'invalid';
	const RATE_LIMITED  = 'rate_limited';
	const SERVER_ERROR  = 'server_error';
	const NETWORK       = 'network';
	const NOT_CONNECTED = 'not_connected';

	/**
	 * @var string
	 */
	private $kind;

	/**
	 * @var int
	 */
	private $status;

	/**
	 * @var array<mixed>
	 */
	private $body;

	/**
	 * @var string
	 */
	private $code;

	/**
	 * @var string
	 */
	private $message;

	/**
	 * @param array<mixed> $body    Decoded body.
	 */
	public function __construct( string $kind, int $status, array $body, string $code, string $message ) {
		$this->kind    = $kind;
		$this->status  = $status;
		$this->body    = $body;
		$this->code    = $code;
		$this->message = $message;
	}

	public static function not_connected(): self {
		return new self( self::NOT_CONNECTED, 0, array(), '', '' );
	}

	public static function kind_of( int $status ): string {
		if ( $status >= 200 && $status < 300 ) {
			return self::OK;
		}
		$kinds = array(
			401 => self::UNAUTHORIZED,
			403 => self::FORBIDDEN,
			404 => self::NOT_FOUND,
			429 => self::RATE_LIMITED,
		);
		if ( isset( $kinds[ $status ] ) ) {
			return $kinds[ $status ];
		}
		return $status >= 400 && $status < 500 ? self::INVALID : self::SERVER_ERROR;
	}

	public function kind(): string {
		return $this->kind;
	}

	public function is_ok(): bool {
		return self::OK === $this->kind;
	}

	public function status(): int {
		return $this->status;
	}

	/**
	 * @return array<mixed>
	 */
	public function body(): array {
		return $this->body;
	}

	public function code(): string {
		return $this->code;
	}

	public function message(): string {
		return $this->message;
	}

	/**
	 * @return array{kind: string, status: int, code: string, message: string}
	 */
	public function to_array(): array {
		return array(
			'kind'    => $this->kind,
			'status'  => $this->status,
			'code'    => $this->code,
			'message' => $this->message,
		);
	}
}
