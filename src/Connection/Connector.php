<?php

namespace UPGeoSEO\Square\Connection;

use UPGeoSEO\Square\Backend\Client;
use UPGeoSEO\Square\Backend\Response;
use UPGeoSEO\Square\Config;
use UPGeoSEO\Square\Settings;
use UPGeoSEO\Square\Square\Locations;
use UPGeoSEO\Square\Sync\Scheduler;

defined( 'ABSPATH' ) || exit;

final class Connector {

	const STATE_PREFIX = 'upgeoseo_sq_oauth_state_';

	const STATE_TTL = 600;

	const LOCK = 'upgeoseo_sq_check_lock';

	const LOCK_SECONDS = 10;

	const TOKEN_MIN_LIFE = DAY_IN_SECONDS;

	const TOKEN_MAX_AGE = DAY_IN_SECONDS;

	/**
	 * @return array<string, mixed>
	 */
	public static function start( int $user_id ): array {
		$signal_url = self::signal_url();
		if ( ! Config::is_development_backend() && ( ! self::is_https( home_url( '/' ) ) || ! self::is_https( $signal_url ) ) ) {
			return self::failure( 'https_required' );
		}

		if ( null === ConnectionStore::site_id() || null === ConnectionStore::secret() ) {
			$registered = self::register( $signal_url );
			if ( ! $registered['ok'] ) {
				return $registered;
			}
		}

		$state = bin2hex( random_bytes( 16 ) );
		set_transient( self::STATE_PREFIX . $user_id, $state, self::STATE_TTL );

		$response = self::client()->connect( $state );
		if ( Response::UNKNOWN_SITE === $response->kind() ) {
			$registered = self::register( $signal_url );
			if ( ! $registered['ok'] ) {
				return $registered;
			}
			$response = self::client()->connect( $state );
		}
		if ( ! $response->is_ok() ) {
			return self::backend_failure( $response );
		}

		$url = $response->string( 'authorize_url' );
		if ( ! self::is_backend_url( $url ) ) {
			return self::failure( 'foreign_authorize_url' );
		}
		return array(
			'ok'            => true,
			'authorize_url' => $url,
		);
	}

	/**
	 * @param string $state   The state in the return address.
	 * @return array<string, mixed>
	 */
	public static function complete( int $user_id, string $result, string $state, string $code ): array {
		$kept = get_transient( self::STATE_PREFIX . $user_id );
		delete_transient( self::STATE_PREFIX . $user_id );
		if ( ! is_string( $kept ) || '' === $kept || '' === $state || ! hash_equals( $kept, $state ) ) {
			return self::failure( 'state_mismatch' );
		}
		if ( 'connected' !== $result ) {
			return self::failure( 'access_denied' === $code ? 'cancelled' : 'square_refused', array( 'square_code' => sanitize_key( $code ) ) );
		}
		if ( null === ConnectionStore::secret() ) {
			return self::failure( 'needs_reconnect' );
		}

		$checked = self::check();
		if ( ! $checked['ok'] ) {
			return $checked;
		}
		if ( ConnectionStore::CONNECTED !== ConnectionStore::state() ) {
			return self::failure( 'not_connected' );
		}
		return self::success();
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function recheck(): array {
		if ( null === ConnectionStore::site_id() ) {
			return self::failure( 'not_connected' );
		}
		if ( null === ConnectionStore::secret() ) {
			return self::failure( 'needs_reconnect' );
		}
		if ( false !== get_transient( self::LOCK ) ) {
			return self::failure( 'too_soon' );
		}
		set_transient( self::LOCK, 1, self::LOCK_SECONDS );

		$checked = self::check();
		return $checked['ok'] ? self::success() : $checked;
	}

	/**
	 * @param bool $force Ask the backend even when the cache is fresh (after a 401 from Square).
	 * @return array{token: string, environment: string}|null
	 */
	public static function access_token( bool $force ): ?array {
		$cached = ConnectionStore::token();
		$now    = time();
		if ( ! $force && null !== $cached && $cached['expires_at'] - $now > self::TOKEN_MIN_LIFE && $now - $cached['fetched_at'] < self::TOKEN_MAX_AGE ) {
			return self::token_pair( $cached );
		}
		if ( null === ConnectionStore::secret() || ConnectionStore::CONNECTED !== ConnectionStore::state() ) {
			return null;
		}

		$response = self::client()->token();
		switch ( $response->kind() ) {
			case Response::OK:
				$token      = $response->string( 'access_token' );
				$expires_at = strtotime( $response->string( 'expires_at' ) );
				if ( '' === $token || false === $expires_at ) {
					return null;
				}
				$environment = Config::SANDBOX === $response->string( 'environment' ) ? Config::SANDBOX : Config::PRODUCTION;
				ConnectionStore::save_token( $token, $expires_at, $environment );
				return array(
					'token'       => $token,
					'environment' => $environment,
				);
			case Response::REVOKED:
				ConnectionStore::mark( ConnectionStore::REVOKED );
				return null;
			case Response::NOT_CONNECTED:
				ConnectionStore::mark( ConnectionStore::PENDING );
				return null;
			case Response::UNKNOWN_SITE:
				ConnectionStore::mark( ConnectionStore::NEEDS_RECONNECT, 'unknown_site' );
				return null;
			default:
				return ! $force && null !== $cached && $cached['expires_at'] > $now ? self::token_pair( $cached ) : null;
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function disconnect( bool $local_only ): array {
		$site_id = ConnectionStore::site_id();
		$revoked = false;
		if ( ! $local_only && null !== $site_id && null !== ConnectionStore::secret() ) {
			$response = self::client()->delete();
			if ( ! in_array( $response->kind(), array( Response::OK, Response::UNKNOWN_SITE, Response::REVOKED ), true ) ) {
				return self::failure(
					'backend_unreachable',
					array(
						'offer_local' => true,
						'backend'     => $response->to_array(),
					)
				);
			}
			$revoked = true;
		}
		ConnectionStore::forget();
		Settings::set_location_id( '' );
		Settings::set_sync( false, Settings::buffer() );
		Scheduler::disabled();
		delete_transient( self::LOCK );
		return array(
			'ok'           => true,
			'revoked'      => $revoked,
			'needs_square' => null !== $site_id && ! $revoked,
			'connection'   => ConnectionStore::view(),
			'location_id'  => '',
		);
	}

	public static function signal_url(): string {
		return rest_url( 'upgeoseo-sq/v1/signal' );
	}

	public static function return_url(): string {
		return admin_url( 'admin.php?page=upgeoseo-sq', self::is_https( home_url( '/' ) ) ? 'https' : 'admin' );
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function check(): array {
		$response = self::client()->status();
		if ( Response::UNKNOWN_SITE === $response->kind() ) {
			ConnectionStore::mark( ConnectionStore::NEEDS_RECONNECT, 'unknown_site' );
			return self::success();
		}
		if ( ! $response->is_ok() ) {
			return self::backend_failure( $response );
		}
		ConnectionStore::save_status( $response->body() );
		if ( ConnectionStore::CONNECTED !== ConnectionStore::state() ) {
			return self::success();
		}
		if ( null === self::access_token( true ) ) {
			return ConnectionStore::CONNECTED === ConnectionStore::state() ? self::failure( 'token_unavailable' ) : self::success();
		}
		$merchant = Locations::refresh_merchant();
		if ( ! $merchant->is_ok() ) {
			return self::failure( 'square_' . $merchant->kind(), array( 'square' => $merchant->to_array() ) );
		}
		if ( '' !== Settings::location_id() ) {
			Locations::active();
		}
		return self::success();
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function register( string $signal_url ): array {
		$response = Client::create()->register(
			array(
				'site_url'       => home_url( '/' ),
				'return_url'     => self::return_url(),
				'signal_url'     => $signal_url,
				'environment'    => Config::environment(),
				'scope_set'      => 'free',
				'plugin_version' => UPGEOSEO_SQ_VERSION,
			)
		);

		$site_id = $response->string( 'site_id' );
		$secret  = $response->string( 'site_secret' );
		if ( ! $response->is_ok() || '' === $site_id || '' === $secret ) {
			return self::backend_failure( $response );
		}
		ConnectionStore::save_registration( $site_id, $secret, Config::environment() );
		return array( 'ok' => true );
	}

	private static function client(): Client {
		return Client::create( (string) ConnectionStore::site_id(), (string) ConnectionStore::secret() );
	}

	private static function is_https( string $url ): bool {
		return 'https' === wp_parse_url( $url, PHP_URL_SCHEME );
	}

	private static function is_backend_url( string $url ): bool {
		$backend = Config::backend_url();
		$scheme  = wp_parse_url( $url, PHP_URL_SCHEME );
		$host    = wp_parse_url( $url, PHP_URL_HOST );
		return is_string( $scheme ) && is_string( $host ) && '' !== $host
			&& wp_parse_url( $backend, PHP_URL_SCHEME ) === $scheme
			&& wp_parse_url( $backend, PHP_URL_HOST ) === $host
			&& ( 'https' === $scheme || Config::is_development_backend() );
	}

	/**
	 * @param array{token: string, expires_at: int, fetched_at: int, environment: string} $cached ConnectionStore::token().
	 * @return array{token: string, environment: string}
	 */
	private static function token_pair( array $cached ): array {
		return array(
			'token'       => $cached['token'],
			'environment' => Config::SANDBOX === $cached['environment'] ? Config::SANDBOX : Config::PRODUCTION,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function success(): array {
		return array(
			'ok'          => true,
			'connection'  => ConnectionStore::view(),
			'location_id' => Settings::location_id(),
		);
	}

	/**
	 * @param array<string, mixed> $extra More fields.
	 * @return array<string, mixed>
	 */
	private static function failure( string $code, array $extra = array() ): array {
		return array_merge(
			array(
				'ok'   => false,
				'code' => $code,
			),
			$extra
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function backend_failure( Response $response ): array {
		$code = 'backend_' . $response->kind();
		if ( Response::INVALID === $response->kind() && 'invalid_url' === $response->code() ) {
			$code = 'invalid_url';
		} elseif ( in_array( $response->code(), array( 'production_not_configured', 'not_configured', 'unsupported' ), true ) ) {
			$code = 'backend_' . $response->code();
		}
		return self::failure( $code, array( 'backend' => $response->to_array() ) );
	}
}
