<?php

namespace UPGeoSEO\Square;

defined( 'ABSPATH' ) || exit;

final class Config {

	const BACKEND_URL = 'https://square.upgeoseo.com/api/square/v1';

	const BACKEND_URL_CONSTANT = 'UPGEOSEO_SQ_BACKEND_URL';

	const ENVIRONMENT_CONSTANT = 'UPGEOSEO_SQ_ENVIRONMENT';

	const PRODUCTION = 'production';

	const SANDBOX = 'sandbox';

	public static function backend_url(): string {
		$development = self::development_backend_url();
		return null === $development ? self::BACKEND_URL : $development;
	}

	public static function is_development_backend(): bool {
		return null !== self::development_backend_url();
	}

	public static function environment(): string {
		if ( defined( self::ENVIRONMENT_CONSTANT ) && self::SANDBOX === constant( self::ENVIRONMENT_CONSTANT ) ) {
			return self::SANDBOX;
		}
		return self::PRODUCTION;
	}

	private static function development_backend_url(): ?string {
		if ( ! defined( self::BACKEND_URL_CONSTANT ) ) {
			return null;
		}
		$url = constant( self::BACKEND_URL_CONSTANT );
		if ( ! is_string( $url ) || ! in_array( wp_parse_url( $url, PHP_URL_SCHEME ), array( 'http', 'https' ), true ) ) {
			return null;
		}
		return untrailingslashit( $url );
	}
}
