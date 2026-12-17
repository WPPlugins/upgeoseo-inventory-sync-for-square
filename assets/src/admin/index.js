import { createRoot } from '@wordpress/element';

import App from './App';

const root = document.getElementById( 'upgeoseo-sq-settings' );

if ( root ) {
	createRoot( root ).render( <App /> );
}
