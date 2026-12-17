import {
	Button,
	Card,
	CardBody,
	CardHeader,
	Notice,
	SelectControl,
	Spinner,
} from '@wordpress/components';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import {
	complete,
	connect,
	disconnect,
	getConnection,
	getLocations,
	recheck,
	saveLocation,
} from './api';
import HealthCard from './HealthCard';
import ImportCard from './ImportCard';
import SyncCard from './SyncCard';

/**
 * @return {Object|null} { result, state, code }.
 */
const takeReturn = () => {
	const url = new URL( window.location.href );
	const result = url.searchParams.get( 'upgeoseo_sq' );
	if ( ! result ) {
		return null;
	}
	const data = {
		result: result === 'connected' ? 'connected' : 'error',
		state: url.searchParams.get( 'state' ) || '',
		code: url.searchParams.get( 'code' ) || '',
	};
	[ 'upgeoseo_sq', 'state', 'code' ].forEach( ( name ) =>
		url.searchParams.delete( name )
	);
	window.history.replaceState( null, '', url.toString() );
	return data;
};

/**
 * @param {string|null} iso ISO 8601.
 * @return {string} Local date and time.
 */
const when = ( iso ) => ( iso ? new Date( iso ).toLocaleString() : '—' );

/**
 * @param {Object} connection The connection view.
 * @return {string} The reason, for the screen.
 */
const reasonText = ( connection ) => {
	if ( connection.state === 'revoked' ) {
		return __(
			'The Square authorization was revoked, in Square or by disconnecting another way. Nothing is read from Square until you connect again.',
			'upgeoseo-inventory-sync-for-square'
		);
	}
	if ( connection.reason === 'undecryptable' ) {
		return __(
			'The stored connection can no longer be read, usually because the site’s security keys changed. Connect Square again.',
			'upgeoseo-inventory-sync-for-square'
		);
	}
	if ( connection.reason === 'unknown_site' ) {
		return __(
			'The connection service no longer knows this site. Connect Square again.',
			'upgeoseo-inventory-sync-for-square'
		);
	}
	return __(
		'Square no longer accepts this connection. Connect Square again.',
		'upgeoseo-inventory-sync-for-square'
	);
};

/**
 * @param {Object}     props          Props.
 * @param {() => void} props.onChange Called after the connection or the location changed.
 * @return {Element} The card.
 */
const App = ( { onChange } ) => {
	const [ state, setState ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ notice, setNotice ] = useState( null );
	const [ offerLocal, setOfferLocal ] = useState( false );
	const [ locations, setLocations ] = useState( null );
	const returned = useRef( false );

	const fail = useCallback( ( error ) => {
		setNotice( {
			status: 'error',
			text:
				error && error.message
					? error.message
					: __(
							'Something went wrong. Try again.',
							'upgeoseo-inventory-sync-for-square'
						),
		} );
		setOfferLocal( !! ( error && error.data && error.data.offer_local ) );
	}, [] );

	const run = useCallback(
		async ( action, success ) => {
			setBusy( true );
			setNotice( null );
			try {
				const next = await action();
				if ( next && next.connection ) {
					setState( next );
				}
				if ( success ) {
					setNotice( { status: 'success', text: success( next ) } );
				}
				if ( onChange ) {
					onChange();
				}
				return next;
			} catch ( error ) {
				fail( error );
				return null;
			} finally {
				setBusy( false );
			}
		},
		[ fail, onChange ]
	);

	useEffect( () => {
		if ( returned.current ) {
			return;
		}
		returned.current = true;
		const data = takeReturn();
		if ( data ) {
			run(
				() => complete( data ),
				() =>
					__(
						'Square is connected.',
						'upgeoseo-inventory-sync-for-square'
					)
			).then( ( next ) => {
				if ( ! next ) {
					getConnection().then( setState ).catch( fail );
				}
			} );
			return;
		}
		getConnection().then( setState ).catch( fail );
	}, [ run, fail ] );

	const connection = state ? state.connection : null;
	const connected = !! connection && connection.state === 'connected';

	useEffect( () => {
		if ( ! connected || locations !== null ) {
			return;
		}
		getLocations()
			.then( ( answer ) => setLocations( answer.locations ) )
			.catch( ( error ) => {
				setLocations( [] );
				fail( error );
			} );
	}, [ connected, locations, fail ] );

	const startConnect = async () => {
		setBusy( true );
		setNotice( null );
		try {
			const answer = await connect();
			window.location.assign( answer.authorize_url );
		} catch ( error ) {
			fail( error );
			setBusy( false );
		}
	};

	const doDisconnect = ( local ) =>
		run(
			() => disconnect( local ),
			( next ) =>
				next && next.needs_square
					? __(
							'Forgotten on this site. Remove the app in your Square Dashboard too, under Apps, so its authorization ends.',
							'upgeoseo-inventory-sync-for-square'
						)
					: __(
							'Disconnected. The Square authorization was revoked.',
							'upgeoseo-inventory-sync-for-square'
						)
		).then( ( next ) => {
			if ( next ) {
				setOfferLocal( false );
				setLocations( null );
			}
		} );

	if ( ! state && ! notice ) {
		return <Spinner />;
	}

	const header = (
		<CardHeader>
			<h2>
				{ __(
					'Square connection',
					'upgeoseo-inventory-sync-for-square'
				) }
			</h2>
		</CardHeader>
	);

	const notices = (
		<>
			{ notice && (
				<Notice status={ notice.status } isDismissible={ false }>
					{ notice.text }
				</Notice>
			) }
			{ offerLocal && (
				<p>
					<Button
						variant="secondary"
						isDestructive
						disabled={ busy }
						onClick={ () => doDisconnect( true ) }
					>
						{ __(
							'Forget on this site only',
							'upgeoseo-inventory-sync-for-square'
						) }
					</Button>
				</p>
			) }
		</>
	);

	if ( ! connection ) {
		return (
			<Card>
				{ header }
				<CardBody>{ notices }</CardBody>
			</Card>
		);
	}

	if ( ! connected ) {
		const needsAttention =
			connection.state === 'revoked' ||
			connection.state === 'needs_reconnect';
		return (
			<Card>
				{ header }
				<CardBody>
					{ notices }
					{ needsAttention && (
						<Notice status="warning" isDismissible={ false }>
							{ reasonText( connection ) }
						</Notice>
					) }
					<p>
						{ __(
							'Connect your own Square account to keep WooCommerce stock in step with it.',
							'upgeoseo-inventory-sync-for-square'
						) }
					</p>
					<p>
						{ sprintf(
							/* translators: 1: this site's address, 2: the plugin version. */
							__(
								'Connect sends this site’s address (%1$s), the address of this screen and the plugin version (%2$s) to the UPGeoSEO connection service at square.upgeoseo.com. Your browser then goes to Square’s own page, where you sign in to Square and approve reading your items, inventory and business profile and updating your inventory counts. Square sends you back here. Afterwards the plugin asks square.upgeoseo.com for access tokens, and it tells your site when Square’s inventory changes.',
								'upgeoseo-inventory-sync-for-square'
							),
							state.sends.site_url,
							state.sends.plugin_version
						) }
					</p>
					<Button
						variant="primary"
						isBusy={ busy }
						disabled={ busy }
						onClick={ startConnect }
					>
						{ __(
							'Connect Square',
							'upgeoseo-inventory-sync-for-square'
						) }
					</Button>
				</CardBody>
			</Card>
		);
	}

	const locationOptions = [
		{
			value: '',
			label: __(
				'Choose a location',
				'upgeoseo-inventory-sync-for-square'
			),
		},
		...( locations || [] ).map( ( location ) => ( {
			value: location.id,
			label: location.locality
				? sprintf(
						/* translators: 1: location name, 2: city. */
						__(
							'%1$s (%2$s)',
							'upgeoseo-inventory-sync-for-square'
						),
						location.name,
						location.locality
					)
				: location.name,
		} ) ),
	];

	return (
		<Card>
			{ header }
			<CardBody>
				{ notices }
				<table className="widefat striped">
					<tbody>
						<tr>
							<th>
								{ __(
									'Square business',
									'upgeoseo-inventory-sync-for-square'
								) }
							</th>
							<td>{ connection.business_name || '—' }</td>
						</tr>
						<tr>
							<th>
								{ __(
									'Merchant ID',
									'upgeoseo-inventory-sync-for-square'
								) }
							</th>
							<td>
								<code>{ connection.merchant_id }</code>
							</td>
						</tr>
						<tr>
							<th>
								{ __(
									'Environment',
									'upgeoseo-inventory-sync-for-square'
								) }
							</th>
							<td>
								{ connection.environment === 'sandbox'
									? __(
											'Sandbox (test data)',
											'upgeoseo-inventory-sync-for-square'
										)
									: __(
											'Production',
											'upgeoseo-inventory-sync-for-square'
										) }
							</td>
						</tr>
						<tr>
							<th>
								{ __(
									'Permissions',
									'upgeoseo-inventory-sync-for-square'
								) }
							</th>
							<td>
								{ ( connection.scopes || [] ).join( ', ' ) }
							</td>
						</tr>
						<tr>
							<th>
								{ __(
									'Authorized',
									'upgeoseo-inventory-sync-for-square'
								) }
							</th>
							<td>{ when( connection.connected_at ) }</td>
						</tr>
						<tr>
							<th>
								{ __(
									'Last refreshed',
									'upgeoseo-inventory-sync-for-square'
								) }
							</th>
							<td>{ when( connection.refreshed_at ) }</td>
						</tr>
						<tr>
							<th>
								{ __(
									'Last checked',
									'upgeoseo-inventory-sync-for-square'
								) }
							</th>
							<td>{ when( connection.checked_at ) }</td>
						</tr>
						<tr>
							<th>
								{ __(
									'Last change signal',
									'upgeoseo-inventory-sync-for-square'
								) }
							</th>
							<td>{ when( connection.last_signal_at ) }</td>
						</tr>
					</tbody>
				</table>
				{ connection.location_inactive && (
					<Notice status="warning" isDismissible={ false }>
						{ __(
							'The chosen location is no longer active in Square. Choose another one.',
							'upgeoseo-inventory-sync-for-square'
						) }
					</Notice>
				) }
				<div style={ { marginTop: '16px' } } />
				{ locations === null ? (
					<Spinner />
				) : (
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __(
							'Square location to sync stock from',
							'upgeoseo-inventory-sync-for-square'
						) }
						help={ __(
							'The free plugin keeps stock in step with one Square location.',
							'upgeoseo-inventory-sync-for-square'
						) }
						value={ state.location_id }
						options={ locationOptions }
						disabled={ busy }
						onChange={ ( value ) =>
							value &&
							run(
								() => saveLocation( value ),
								() =>
									__(
										'Location saved.',
										'upgeoseo-inventory-sync-for-square'
									)
							)
						}
					/>
				) }
				<p>
					<Button
						variant="secondary"
						isBusy={ busy }
						disabled={ busy }
						onClick={ () =>
							run(
								() => recheck(),
								() =>
									__(
										'The connection was checked.',
										'upgeoseo-inventory-sync-for-square'
									)
							).then( () => setLocations( null ) )
						}
					>
						{ __(
							'Recheck',
							'upgeoseo-inventory-sync-for-square'
						) }
					</Button>{ ' ' }
					<Button
						variant="tertiary"
						isDestructive
						disabled={ busy }
						onClick={ () => doDisconnect( false ) }
					>
						{ __(
							'Disconnect',
							'upgeoseo-inventory-sync-for-square'
						) }
					</Button>
				</p>
			</CardBody>
		</Card>
	);
};

/**
 * @return {Element} The screen.
 */
const Screen = () => {
	const [ version, setVersion ] = useState( 0 );
	const changed = useCallback( () => setVersion( ( v ) => v + 1 ), [] );
	return (
		<>
			<App onChange={ changed } />
			<SyncCard key={ version } />
			<ImportCard key={ 'import-' + version } />
			<HealthCard key={ 'health-' + version } />
		</>
	);
};

export default Screen;
