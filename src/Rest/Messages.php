<?php

namespace UPGeoSEO\Square\Rest;

defined( 'ABSPATH' ) || exit;

final class Messages {

	public static function for_code( string $code ): string {
		switch ( $code ) {
			case 'https_required':
				return __( 'Connecting Square needs this site on https. Switch the site address to https, then connect again.', 'upgeoseo-inventory-sync-for-square' );
			case 'invalid_url':
				return __( 'The connection service refused this site’s address. The site and its admin must be on the same public https address.', 'upgeoseo-inventory-sync-for-square' );
			case 'foreign_authorize_url':
				return __( 'The connection service answered with an unexpected address, so the plugin did not open it. Try again later.', 'upgeoseo-inventory-sync-for-square' );
			case 'state_mismatch':
				return __( 'This return from Square does not match a Connect started here, or it was already used. Click Connect again.', 'upgeoseo-inventory-sync-for-square' );
			case 'cancelled':
				return __( 'You cancelled on Square. Nothing was connected.', 'upgeoseo-inventory-sync-for-square' );
			case 'square_refused':
				return __( 'Square did not authorize the connection. Click Connect to try again.', 'upgeoseo-inventory-sync-for-square' );
			case 'not_connected':
				return __( 'Square is not connected yet.', 'upgeoseo-inventory-sync-for-square' );
			case 'needs_reconnect':
				return __( 'The stored connection can no longer be read or used. Connect Square again.', 'upgeoseo-inventory-sync-for-square' );
			case 'too_soon':
				return __( 'The connection was checked a few seconds ago. Wait 10 seconds and try again.', 'upgeoseo-inventory-sync-for-square' );
			case 'backend_unreachable':
				return __( 'The connection service could not be reached, so the Square authorization was not revoked. Try again, or forget the connection on this site only and remove the app in your Square Dashboard.', 'upgeoseo-inventory-sync-for-square' );
			case 'backend_bad_signature':
				return __( 'The connection service did not accept this site’s request. Check that the site’s clock is correct, then try again.', 'upgeoseo-inventory-sync-for-square' );
			case 'backend_production_not_configured':
				return __( 'Square production is not available yet from the connection service. Try again later, or use the Square sandbox.', 'upgeoseo-inventory-sync-for-square' );
			case 'backend_not_configured':
				return __( 'The connection service is not set up for Square yet. Try again later.', 'upgeoseo-inventory-sync-for-square' );
			case 'backend_unsupported':
				return __( 'The connection service refused this request. Update the plugin and try again.', 'upgeoseo-inventory-sync-for-square' );
			case 'backend_unknown_site':
				return __( 'The connection service does not know this site. Connect Square again.', 'upgeoseo-inventory-sync-for-square' );
			case 'backend_revoked':
				return __( 'The Square authorization for this site was revoked. Connect Square again.', 'upgeoseo-inventory-sync-for-square' );
			case 'backend_rate_limited':
			case 'square_rate_limited':
				return __( 'Too many requests right now. Wait a minute and try again.', 'upgeoseo-inventory-sync-for-square' );
			case 'unknown_location':
				return __( 'That location is not one of your active Square locations.', 'upgeoseo-inventory-sync-for-square' );
			case 'square_unauthorized':
				return __( 'Square no longer accepts this connection. Connect Square again.', 'upgeoseo-inventory-sync-for-square' );
			case 'square_forbidden':
				return __( 'Square refused: the connection lacks the permission this needs. Connect Square again.', 'upgeoseo-inventory-sync-for-square' );
		}
		if ( 0 === strpos( $code, 'square_' ) ) {
			return __( 'Square could not be reached or answered with an error. Try again later.', 'upgeoseo-inventory-sync-for-square' );
		}
		return __( 'The connection service could not be reached or answered with an error. Try again later.', 'upgeoseo-inventory-sync-for-square' );
	}
}
