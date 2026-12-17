<?php

namespace UPGeoSEO\Square\Square;

use UPGeoSEO\Square\Connection\ConnectionStore;
use UPGeoSEO\Square\Connection\Connector;
use UPGeoSEO\Square\Log\CallLog;

defined( 'ABSPATH' ) || exit;

final class Api {

	/**
	 * @param callable(Client): Response $call The Square call.
	 */
	public static function call( callable $call ): Response {
		$token = Connector::access_token( false );
		if ( null === $token ) {
			return Response::not_connected();
		}
		$response = $call( new Client( $token['token'], $token['environment'] ) );
		if ( Response::UNAUTHORIZED !== $response->kind() ) {
			return $response;
		}

		$token = Connector::access_token( true );
		if ( null === $token ) {
			CallLog::decision( 'error', 'Square answered 401 and the connection service gave no new token: the call is not repeated.' );
			return $response;
		}
		CallLog::decision( 'info', 'Square answered 401: fetched a new token and repeated the call once.' );
		$response = $call( new Client( $token['token'], $token['environment'] ) );
		if ( Response::UNAUTHORIZED === $response->kind() ) {
			CallLog::decision( 'error', 'Square refused the new token too: the connection needs reconnecting.' );
			ConnectionStore::mark( ConnectionStore::NEEDS_RECONNECT, 'unauthorized' );
		}
		return $response;
	}
}
