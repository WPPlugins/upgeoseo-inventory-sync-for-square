<?php

namespace UPGeoSEO\Square\Cli;

use WP_CLI;

defined( 'ABSPATH' ) || exit;

final class WpCliOutput implements Output {

	public function line( string $message ): void {
		WP_CLI::log( $message );
	}

	public function warning( string $message ): void {
		WP_CLI::warning( $message );
	}

	public function success( string $message ): void {
		WP_CLI::success( $message );
	}

	public function error( string $message ): void {
		WP_CLI::error( $message );
	}

	/**
	 * @param array<int, array<string, mixed>> $rows   Rows.
	 * @param string[]                         $fields Columns, in order.
	 */
	public function table( array $rows, array $fields ): void {
		\WP_CLI\Utils\format_items( 'table', $rows, $fields );
	}
}
