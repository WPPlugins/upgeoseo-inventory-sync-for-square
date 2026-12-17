import {
	Button,
	Card,
	CardBody,
	CardHeader,
	Notice,
	Spinner,
	TextControl,
	ToggleControl,
} from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import { getSync, runSync, saveSync } from './api';

/**
 * @param {string|null} iso ISO 8601.
 * @return {string} Local date and time.
 */
const when = ( iso ) =>
	iso
		? new Date( iso ).toLocaleString()
		: __( 'never', 'upgeoseo-inventory-sync-for-square' );

/**
 * @return {Element|null} The card, or nothing before Square is connected.
 */
const SyncCard = () => {
	const [ state, setState ] = useState( null );
	const [ buffer, setBuffer ] = useState( '0' );
	const [ busy, setBusy ] = useState( false );
	const [ notice, setNotice ] = useState( null );

	const load = ( next ) => {
		setState( next );
		setBuffer( String( next.buffer ) );
	};

	useEffect( () => {
		getSync()
			.then( load )
			.catch( () => setState( false ) );
	}, [] );

	if ( null === state ) {
		return <Spinner />;
	}
	if ( false === state ) {
		return null;
	}

	const act = async ( action, success ) => {
		setBusy( true );
		setNotice( null );
		try {
			load( await action() );
			setNotice( { status: 'success', text: success } );
		} catch ( error ) {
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
		} finally {
			setBusy( false );
		}
	};

	const outcomes = state.outcomes || {};
	const bufferNumber = Math.max(
		0,
		Math.min( 999, parseInt( buffer, 10 ) || 0 )
	);

	return (
		<Card style={ { marginTop: '16px' } }>
			<CardHeader>
				<h2>
					{ __( 'Stock sync', 'upgeoseo-inventory-sync-for-square' ) }
				</h2>
			</CardHeader>
			<CardBody>
				{ notice && (
					<Notice status={ notice.status } isDismissible={ false }>
						{ notice.text }
					</Notice>
				) }
				{ state.needs_write_scope && (
					<Notice status="warning" isDismissible={ false }>
						{ __(
							'This connection cannot record your website sales in Square. Disconnect and connect Square again to grant inventory write access.',
							'upgeoseo-inventory-sync-for-square'
						) }
					</Notice>
				) }
				<p>
					{ __(
						'Each WooCommerce product whose SKU matches a Square item variation shows the stock Square counts at the chosen location, minus the buffer. Sales on this website are recorded in Square, and cancelled or refunded orders put the units back. Stock you edit by hand in WooCommerce is overwritten by Square’s count at the next sync.',
						'upgeoseo-inventory-sync-for-square'
					) }
				</p>
				{ false === state.stock_management && (
					<Notice status="warning" isDismissible={ false }>
						{ __(
							'WooCommerce does not manage stock on this store, so the sync cannot set it. Tick “Enable stock management” under WooCommerce → Settings → Products → Inventory, then turn the sync on.',
							'upgeoseo-inventory-sync-for-square'
						) }
					</Notice>
				) }
				{ ! state.can_enable &&
					! state.sync_enabled &&
					false !== state.stock_management && (
						<p>
							<em>
								{ __(
									'Choose a Square location above to turn the sync on.',
									'upgeoseo-inventory-sync-for-square'
								) }
							</em>
						</p>
					) }
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __(
						'Keep WooCommerce stock in step with Square',
						'upgeoseo-inventory-sync-for-square'
					) }
					checked={ !! state.sync_enabled }
					disabled={
						busy || ( ! state.can_enable && ! state.sync_enabled )
					}
					onChange={ ( checked ) =>
						act(
							() => saveSync( checked, bufferNumber ),
							checked
								? __(
										'The sync is on. The first full sync runs in the background.',
										'upgeoseo-inventory-sync-for-square'
									)
								: __(
										'The sync is off.',
										'upgeoseo-inventory-sync-for-square'
									)
						)
					}
				/>
				<div style={ { marginTop: '16px', maxWidth: '240px' } }>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						type="number"
						min={ 0 }
						max={ 999 }
						label={ __(
							'Buffer (units held back)',
							'upgeoseo-inventory-sync-for-square'
						) }
						value={ buffer }
						disabled={ busy }
						onChange={ setBuffer }
						onBlur={ () =>
							bufferNumber !== state.buffer &&
							act(
								() =>
									saveSync(
										!! state.sync_enabled,
										bufferNumber
									),
								__(
									'Buffer saved.',
									'upgeoseo-inventory-sync-for-square'
								)
							)
						}
					/>
				</div>
				<table
					className="widefat striped"
					style={ { marginTop: '16px' } }
				>
					<tbody>
						<tr>
							<th>
								{ __(
									'Matched products',
									'upgeoseo-inventory-sync-for-square'
								) }
							</th>
							<td>{ outcomes.matched || 0 }</td>
						</tr>
						<tr>
							<th>
								{ __(
									'SKU on several Square variations',
									'upgeoseo-inventory-sync-for-square'
								) }
							</th>
							<td>{ outcomes.conflict || 0 }</td>
						</tr>
						<tr>
							<th>
								{ __(
									'Not tracked in Square',
									'upgeoseo-inventory-sync-for-square'
								) }
							</th>
							<td>{ outcomes.untracked || 0 }</td>
						</tr>
						<tr>
							<th>
								{ __(
									'SKU not found in Square',
									'upgeoseo-inventory-sync-for-square'
								) }
							</th>
							<td>{ outcomes.unmatched || 0 }</td>
						</tr>
						<tr>
							<th>
								{ __(
									'Last full sync',
									'upgeoseo-inventory-sync-for-square'
								) }
							</th>
							<td>{ when( state.full_at ) }</td>
						</tr>
						<tr>
							<th>
								{ __(
									'Last check for changes',
									'upgeoseo-inventory-sync-for-square'
								) }
							</th>
							<td>{ when( state.poll_at ) }</td>
						</tr>
						<tr>
							<th>
								{ __(
									'Sales not recorded in Square',
									'upgeoseo-inventory-sync-for-square'
								) }
							</th>
							<td>
								{ state.failed_writes > 0
									? sprintf(
											/* translators: %d: number of failed writes. */
											__(
												'%d — see the order notes',
												'upgeoseo-inventory-sync-for-square'
											),
											state.failed_writes
										)
									: 0 }
							</td>
						</tr>
					</tbody>
				</table>
				<p>
					<Button
						variant="secondary"
						isBusy={ busy }
						disabled={ busy || ! state.sync_enabled }
						onClick={ () =>
							act(
								() => runSync(),
								__(
									'A full sync was started in the background.',
									'upgeoseo-inventory-sync-for-square'
								)
							)
						}
					>
						{ __(
							'Sync now',
							'upgeoseo-inventory-sync-for-square'
						) }
					</Button>
				</p>
			</CardBody>
		</Card>
	);
};

export default SyncCard;
