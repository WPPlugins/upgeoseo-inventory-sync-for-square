<?php

namespace UPGeoSEO\Square\Connection;

defined( 'ABSPATH' ) || exit;

final class ConnectionStore {

	const OPTION = 'upgeoseo_sq_connection';

	const CONSTANT = 'UPGEOSEO_SQ_ENCRYPTION_KEY';

	const MIN_CONSTANT_LENGTH = 32;

	const SCHEME = 'v1:';

	const NOT_CONNECTED   = 'not_connected';
	const PENDING         = 'pending';
	const CONNECTED       = 'connected';
	const REVOKED         = 'revoked';
	const NEEDS_RECONNECT = 'needs_reconnect';

	public static function save_registration( string $site_id, string $secret, string $environment ): void {
		self::write(
			array(
				'site_id'     => $site_id,
				'secret'      => self::encrypt( $secret ),
				'environment' => $environment,
				'state'       => self::PENDING,
			)
		);
	}

	public static function site_id(): ?string {
		$stored = self::stored();
		return null === $stored ? null : $stored['site_id'];
	}

	public static function secret(): ?string {
		$stored = self::stored();
		return null === $stored ? null : self::decrypt( $stored['secret'] );
	}

	/**
	 * @param array<mixed> $status The backend's answer.
	 */
	public static function save_status( array $status ): void {
		$stored = self::stored();
		if ( null === $stored ) {
			return;
		}
		$state = isset( $status['state'] ) && in_array( $status['state'], array( self::PENDING, self::CONNECTED, self::REVOKED ), true ) ? $status['state'] : self::PENDING;

		$stored['state']        = $state;
		$stored['reason']       = '';
		$stored['merchant_id']  = self::text( $status, 'merchant_id' );
		$stored['scopes']       = self::list_of_text( $status, 'scopes' );
		$stored['connected_at'] = self::text( $status, 'connected_at' );
		$stored['refreshed_at'] = self::text( $status, 'refreshed_at' );
		$stored['checked_at']   = time();
		if ( '' !== self::text( $status, 'environment' ) ) {
			$stored['environment'] = self::text( $status, 'environment' );
		}
		if ( self::CONNECTED !== $state ) {
			$stored = self::without_token( $stored );
		}
		self::write( $stored );
	}

	public static function save_token( string $token, int $expires_at, string $environment ): void {
		$stored = self::stored();
		if ( null === $stored ) {
			return;
		}
		$stored['token']             = self::encrypt( $token );
		$stored['token_expires_at']  = $expires_at;
		$stored['token_fetched_at']  = time();
		$stored['token_environment'] = $environment;
		self::write( $stored );
	}

	/**
	 * @return array{token: string, expires_at: int, fetched_at: int, environment: string}|null
	 */
	public static function token(): ?array {
		$stored = self::stored();
		if ( null === $stored || '' === $stored['token'] ) {
			return null;
		}
		$token = self::decrypt( $stored['token'] );
		if ( null === $token ) {
			return null;
		}
		return array(
			'token'       => $token,
			'expires_at'  => $stored['token_expires_at'],
			'fetched_at'  => $stored['token_fetched_at'],
			'environment' => $stored['token_environment'],
		);
	}

	public static function mark( string $state, string $reason = '' ): void {
		$stored = self::stored();
		if ( null === $stored ) {
			return;
		}
		$stored               = self::without_token( $stored );
		$stored['state']      = $state;
		$stored['reason']     = $reason;
		$stored['checked_at'] = time();
		self::write( $stored );
	}

	public static function save_merchant( string $business_name, string $country, string $currency ): void {
		$stored = self::stored();
		if ( null === $stored ) {
			return;
		}
		$stored['business_name'] = $business_name;
		$stored['country']       = $country;
		$stored['currency']      = $currency;
		self::write( $stored );
	}

	public static function save_location_active( bool $active ): void {
		$stored = self::stored();
		if ( null === $stored ) {
			return;
		}
		$stored['location_inactive'] = ! $active;
		self::write( $stored );
	}

	/**
	 * @param string[] $types Event types.
	 */
	public static function record_signal( array $types ): void {
		$stored = self::stored();
		if ( null === $stored ) {
			return;
		}
		$stored['last_signal_at']    = time();
		$stored['last_signal_types'] = array_values( $types );
		self::write( $stored );
	}

	public static function forget(): void {
		delete_option( self::OPTION );
	}

	/**
	 * @phpstan-impure It reads the option, which other calls change.
	 */
	public static function state(): string {
		return self::view()['state'];
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function view(): array {
		$stored = self::stored();
		if ( null === $stored ) {
			return array(
				'state'  => self::NOT_CONNECTED,
				'reason' => '',
			);
		}
		$state  = $stored['state'];
		$reason = $stored['reason'];
		if ( null === self::decrypt( $stored['secret'] ) ) {
			$state  = self::NEEDS_RECONNECT;
			$reason = 'undecryptable';
		}
		return array(
			'state'             => $state,
			'reason'            => $reason,
			'merchant_id'       => $stored['merchant_id'],
			'business_name'     => $stored['business_name'],
			'country'           => $stored['country'],
			'currency'          => $stored['currency'],
			'environment'       => $stored['environment'],
			'scopes'            => $stored['scopes'],
			'connected_at'      => self::iso_or_null( $stored['connected_at'] ),
			'refreshed_at'      => self::iso_or_null( $stored['refreshed_at'] ),
			'checked_at'        => $stored['checked_at'] > 0 ? gmdate( 'c', $stored['checked_at'] ) : null,
			'token_expires_at'  => '' !== $stored['token'] && $stored['token_expires_at'] > 0 ? gmdate( 'c', $stored['token_expires_at'] ) : null,
			'last_signal_at'    => $stored['last_signal_at'] > 0 ? gmdate( 'c', $stored['last_signal_at'] ) : null,
			'last_signal_types' => $stored['last_signal_types'],
			'location_inactive' => $stored['location_inactive'],
		);
	}

	public static function encrypt( string $plain ): string {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary ciphertext stored as text, not obfuscation. #83
		return self::SCHEME . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::key() ) );
	}

	public static function decrypt( string $stored ): ?string {
		if ( 0 !== strpos( $stored, self::SCHEME ) ) {
			return null;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- binary ciphertext stored as text, not obfuscation. #83
		$raw = base64_decode( substr( $stored, strlen( self::SCHEME ) ), true );
		if ( false === $raw || strlen( $raw ) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			return null;
		}
		try {
			$plain = sodium_crypto_secretbox_open(
				substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
				substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
				self::key()
			);
		} catch ( \Throwable $e ) {
			return null;
		}
		return is_string( $plain ) ? $plain : null;
	}

	private static function key(): string {
		$material = wp_salt( 'auth' );
		if ( defined( self::CONSTANT ) ) {
			$constant = constant( self::CONSTANT );
			if ( is_string( $constant ) && strlen( $constant ) >= self::MIN_CONSTANT_LENGTH ) {
				$material = $constant;
			}
		}
		return sodium_crypto_generichash( 'upgeoseo-sq-connection|v1|' . $material, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}

	/**
	 * @param array<string, mixed> $stored The connection.
	 * @return array<string, mixed>
	 */
	private static function without_token( array $stored ): array {
		$stored['token']             = '';
		$stored['token_expires_at']  = 0;
		$stored['token_fetched_at']  = 0;
		$stored['token_environment'] = '';
		return $stored;
	}

	/**
	 * @param array<mixed> $source Array.
	 */
	private static function text( array $source, string $field ): string {
		return isset( $source[ $field ] ) && is_string( $source[ $field ] ) ? sanitize_text_field( $source[ $field ] ) : '';
	}

	/**
	 * @param array<mixed> $source Array.
	 * @return string[]
	 */
	private static function list_of_text( array $source, string $field ): array {
		if ( ! isset( $source[ $field ] ) || ! is_array( $source[ $field ] ) ) {
			return array();
		}
		return array_values( array_map( 'sanitize_text_field', array_filter( $source[ $field ], 'is_string' ) ) );
	}

	private static function iso_or_null( string $time ): ?string {
		$unix = '' === $time ? false : strtotime( $time );
		return false === $unix ? null : gmdate( 'c', $unix );
	}

	/**
	 * @return array{site_id: string, secret: string, environment: string, state: string, reason: string, merchant_id: string, scopes: string[], connected_at: string, refreshed_at: string, checked_at: int, token: string, token_expires_at: int, token_fetched_at: int, token_environment: string, business_name: string, country: string, currency: string, location_inactive: bool, last_signal_at: int, last_signal_types: string[]}|null
	 */
	private static function stored(): ?array {
		$stored = get_option( self::OPTION );
		if ( ! is_array( $stored ) || ! isset( $stored['site_id'], $stored['secret'] ) || ! is_string( $stored['site_id'] ) || ! is_string( $stored['secret'] ) || '' === $stored['site_id'] ) {
			return null;
		}
		$state = isset( $stored['state'] ) && in_array( $stored['state'], array( self::PENDING, self::CONNECTED, self::REVOKED, self::NEEDS_RECONNECT ), true ) ? $stored['state'] : self::PENDING;
		return array(
			'site_id'           => $stored['site_id'],
			'secret'            => $stored['secret'],
			'environment'       => self::text( $stored, 'environment' ),
			'state'             => $state,
			'reason'            => self::text( $stored, 'reason' ),
			'merchant_id'       => self::text( $stored, 'merchant_id' ),
			'scopes'            => self::list_of_text( $stored, 'scopes' ),
			'connected_at'      => self::text( $stored, 'connected_at' ),
			'refreshed_at'      => self::text( $stored, 'refreshed_at' ),
			'checked_at'        => isset( $stored['checked_at'] ) ? (int) $stored['checked_at'] : 0,
			'token'             => isset( $stored['token'] ) && is_string( $stored['token'] ) ? $stored['token'] : '',
			'token_expires_at'  => isset( $stored['token_expires_at'] ) ? (int) $stored['token_expires_at'] : 0,
			'token_fetched_at'  => isset( $stored['token_fetched_at'] ) ? (int) $stored['token_fetched_at'] : 0,
			'token_environment' => self::text( $stored, 'token_environment' ),
			'business_name'     => self::text( $stored, 'business_name' ),
			'country'           => self::text( $stored, 'country' ),
			'currency'          => self::text( $stored, 'currency' ),
			'location_inactive' => ! empty( $stored['location_inactive'] ),
			'last_signal_at'    => isset( $stored['last_signal_at'] ) ? (int) $stored['last_signal_at'] : 0,
			'last_signal_types' => self::list_of_text( $stored, 'last_signal_types' ),
		);
	}

	/**
	 * @param array<string, mixed> $value The connection.
	 */
	private static function write( array $value ): void {
		if ( false === get_option( self::OPTION ) ) {
			add_option( self::OPTION, $value, '', false );
			return;
		}
		update_option( self::OPTION, $value, false );
	}
}
