<?php

namespace UPGeoSEO\Square\Cli;

defined( 'ABSPATH' ) || exit;

interface Output {

	public function line( string $message ): void;

	public function warning( string $message ): void;

	public function success( string $message ): void;

	public function error( string $message ): void;

	/**
	 * @param array<int, array<string, mixed>> $rows   Rows.
	 * @param string[]                         $fields Columns, in order.
	 */
	public function table( array $rows, array $fields ): void;
}
