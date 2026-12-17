import {
	Button,
	Card,
	CardBody,
	CardHeader,
	Notice,
	Spinner,
	ToggleControl,
} from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { getHealth, saveLogBodies } from './api';

/**
 * @param {string|null} iso ISO 8601.
 * @return {string} Local date and time.
 */
const when = ( iso ) =>
	iso
		? new Date( iso ).toLocaleString()
		: __( 'never', 'upgeoseo-inventory-sync-for-square' );

/**
 * @param {Object} failure The rejection of apiFetch.
 * @return {string} The message.
 */
const message = ( failure ) =>
	failure && failure.message
		? failure.message
		: __(
				'Something went wrong. Try again.',
				'upgeoseo-inventory-sync-for-square'
			);

/**
 * @param {Object}  props
 * @param {string}  props.label The heading.
 * @param {Element} props.value The value.
 * @return {Element} The row.
 */
const Row = ( { label, value } ) => (
	<tr>
		<th style={ { width: '40%' } }>{ label }</th>
		<td>{ value }</td>
	</tr>
);

/**
 * @param {Object|null} failure The route's calls.last_failure.
 * @return {string} The text.
 */
const failedCall = ( failure ) => {
	if ( ! failure ) {
		return __( 'none', 'upgeoseo-inventory-sync-for-square' );
	}
	const detail = [
		failure.method,
		failure.path,
		failure.status,
		failure.code,
	]
		.filter( ( part ) => part !== '' && part !== 0 )
		.join( ' ' );
	return sprintf(
		/* translators: 1: time, 2: "Square" or "Connection service", 3: the failure in words, 4: the service's message, 5: method, path, status and code. */
		__(
			'%1$s — %2$s: %3$s %4$s (%5$s)',
			'upgeoseo-inventory-sync-for-square'
		),
		when( failure.at ),
		failure.service_label,
		failure.label,
		failure.message,
		detail
	);
};

/**
 * @param {Object|undefined} run The route's sync.full_run.
 * @return {string} The text.
 */
const fullRun = ( run ) => {
	if ( ! run || run.status === 'idle' ) {
		return __( 'none yet', 'upgeoseo-inventory-sync-for-square' );
	}
	if ( run.status === 'running' ) {
		if ( run.phase === 'catalog' ) {
			return sprintf(
				/* translators: %d: Square item variations read so far. */
				__(
					"Reading Square's catalog: %d variations so far",
					'upgeoseo-inventory-sync-for-square'
				),
				run.variations
			);
		}
		if ( run.phase === 'match' ) {
			return sprintf(
				/* translators: %d: WooCommerce products checked so far. */
				__(
					'Matching products: %d checked so far',
					'upgeoseo-inventory-sync-for-square'
				),
				run.products
			);
		}
		return sprintf(
			/* translators: %d: Square counts read so far. */
			__(
				'Reading Square’s counts: %d so far',
				'upgeoseo-inventory-sync-for-square'
			),
			run.counted
		);
	}
	if ( run.status === 'done' ) {
		return sprintf(
			/* translators: 1: time, 2: Square item variations read, 3: WooCommerce products checked, 4: Square counts read. */
			__(
				'Done %1$s: %2$d variations read, %3$d products checked, %4$d counts read',
				'upgeoseo-inventory-sync-for-square'
			),
			when( run.finished_at ),
			run.variations,
			run.products,
			run.counted
		);
	}
	if ( run.status === 'stopped' ) {
		return sprintf(
			/* translators: %s: time. */
			__(
				'Stopped %s, when the sync was turned off',
				'upgeoseo-inventory-sync-for-square'
			),
			when( run.finished_at )
		);
	}
	return sprintf(
		/* translators: 1: time, 2: the failure in words. */
		__( 'Failed %1$s: %2$s', 'upgeoseo-inventory-sync-for-square' ),
		when( run.finished_at ),
		run.label
	);
};

/**
 * @param {Object} write A write of a needs_attention row.
 * @return {string} The text.
 */
const failedWrite = ( write ) =>
	sprintf(
		/* translators: 1: "Sale" or "Restock", 2: units, 3: product name, 4: the failure in words, 5: "1 attempt" or "5 attempts", 6: time. */
		__(
			'%1$s of %2$d × %3$s: %4$s (%5$s, %6$s)',
			'upgeoseo-inventory-sync-for-square'
		),
		write.kind_label,
		write.quantity,
		write.product_name,
		write.failure_label,
		sprintf(
			/* translators: %d: attempts made. */
			_n(
				'%d attempt',
				'%d attempts',
				write.attempts,
				'upgeoseo-inventory-sync-for-square'
			),
			write.attempts
		),
		when( write.failed_at )
	);

/**
 * @return {Element|null} The card, or nothing before Square was ever connected.
 */
const HealthCard = () => {
	const [ health, setHealth ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ notice, setNotice ] = useState( null );

	useEffect( () => {
		getHealth()
			.then( setHealth )
			.catch( () => setHealth( false ) );
	}, [] );

	if ( null === health ) {
		return <Spinner />;
	}
	if ( false === health || health.connection === 'not_connected' ) {
		return null;
	}

	const refresh = async () => {
		setBusy( true );
		setNotice( null );
		try {
			setHealth( await getHealth() );
		} catch ( error ) {
			setNotice( { status: 'error', text: message( error ) } );
		} finally {
			setBusy( false );
		}
	};

	const toggleBodies = async ( checked ) => {
		setBusy( true );
		setNotice( null );
		try {
			const saved = await saveLogBodies( checked );
			setHealth( { ...health, log_bodies: !! saved.log_bodies } );
			setNotice( {
				status: 'success',
				text: saved.log_bodies
					? __(
							'Request and response bodies are now logged.',
							'upgeoseo-inventory-sync-for-square'
						)
					: __(
							'Bodies are no longer logged.',
							'upgeoseo-inventory-sync-for-square'
						),
			} );
		} catch ( error ) {
			setNotice( { status: 'error', text: message( error ) } );
		} finally {
			setBusy( false );
		}
	};

	const calls = health.calls || {};
	const last24h = calls.last_24h || {};
	const sync = health.sync || {};
	const writes = health.writes || {};
	const queue = health.queue || {};
	const orders = health.needs_attention || [];
	const lastError = sync.last_error;

	return (
		<Card style={ { marginTop: '16px' } }>
			<CardHeader>
				<h2>
					{ __(
						'Sync health',
						'upgeoseo-inventory-sync-for-square'
					) }
				</h2>
			</CardHeader>
			<CardBody>
				{ notice && (
					<Notice status={ notice.status } isDismissible={ false }>
						{ notice.text }
					</Notice>
				) }
				<table className="widefat striped">
					<tbody>
						<Row
							label={ __(
								'Last accepted call',
								'upgeoseo-inventory-sync-for-square'
							) }
							value={ when( calls.last_ok_at ) }
						/>
						<Row
							label={ __(
								'Last failed call',
								'upgeoseo-inventory-sync-for-square'
							) }
							value={ failedCall( calls.last_failure ) }
						/>
						<Row
							label={ __(
								'Calls in the last 24 hours',
								'upgeoseo-inventory-sync-for-square'
							) }
							value={ sprintf(
								/* translators: 1: calls, 2: failed calls, 3: error rate in percent. */
								__(
									'%1$d, %2$d failed (%3$s%% errors)',
									'upgeoseo-inventory-sync-for-square'
								),
								( last24h.ok || 0 ) + ( last24h.failed || 0 ),
								last24h.failed || 0,
								( ( last24h.error_rate || 0 ) * 100 ).toFixed(
									1
								)
							) }
						/>
						<Row
							label={ __(
								'Rate-limited by Square (last 24 hours)',
								'upgeoseo-inventory-sync-for-square'
							) }
							value={ last24h.rate_limited || 0 }
						/>
						<Row
							label={ __(
								'Last successful sync',
								'upgeoseo-inventory-sync-for-square'
							) }
							value={ when( sync.last_success_at ) }
						/>
						<Row
							label={ __(
								'Last failed sync run',
								'upgeoseo-inventory-sync-for-square'
							) }
							value={
								lastError
									? sprintf(
											/* translators: 1: time, 2: the job, 3: the failure in words. */
											__(
												'%1$s — %2$s: %3$s',
												'upgeoseo-inventory-sync-for-square'
											),
											when( lastError.at ),
											lastError.job_label,
											lastError.label
										)
									: __(
											'none',
											'upgeoseo-inventory-sync-for-square'
										)
							}
						/>
						<Row
							label={ __(
								'Full sync',
								'upgeoseo-inventory-sync-for-square'
							) }
							value={ fullRun( sync.full_run ) }
						/>
						<Row
							label={ __(
								'Stock changes waiting for Square',
								'upgeoseo-inventory-sync-for-square'
							) }
							value={ writes.queued || 0 }
						/>
						<Row
							label={ __(
								'Stock changes that failed',
								'upgeoseo-inventory-sync-for-square'
							) }
							value={ writes.failed || 0 }
						/>
						<Row
							label={ __(
								'Background actions',
								'upgeoseo-inventory-sync-for-square'
							) }
							value={ sprintf(
								/* translators: 1: pending actions, 2: failed actions. */
								__(
									'%1$d pending, %2$d failed',
									'upgeoseo-inventory-sync-for-square'
								),
								queue.pending || 0,
								queue.failed || 0
							) }
						/>
					</tbody>
				</table>
				<h3>
					{ __(
						'Orders whose stock changes did not reach Square',
						'upgeoseo-inventory-sync-for-square'
					) }
				</h3>
				{ orders.length === 0 ? (
					<p>
						{ __( 'None.', 'upgeoseo-inventory-sync-for-square' ) }
					</p>
				) : (
					<>
						<ul>
							{ orders.map( ( order ) => (
								<li key={ order.id }>
									<a href={ order.edit_url }>
										{ sprintf(
											/* translators: %s: order number. */
											__(
												'Order %s',
												'upgeoseo-inventory-sync-for-square'
											),
											order.number
										) }
									</a>
									<ul style={ { marginLeft: '16px' } }>
										{ order.writes.map( ( write ) => (
											<li key={ write.key }>
												{ failedWrite( write ) }
											</li>
										) ) }
									</ul>
								</li>
							) ) }
						</ul>
						<p>
							<em>
								{ __(
									'If Square never got a change, write it again with WP-CLI: wp upgeoseo-sq resend --order=<ID>. If you already fixed the count in Square by hand, open the order and choose “Mark Square stock as fixed by hand” under Order actions, or run wp upgeoseo-sq settle --order=<ID>: nothing is written to Square then. Until one of them runs, the website keeps holding a failed sale’s units back.',
									'upgeoseo-inventory-sync-for-square'
								) }
							</em>
						</p>
					</>
				) }
				<p>
					{ __(
						'Every call to Square and to the connection service is written to WooCommerce → Status → Logs, source upgeoseo-inventory-sync-for-square. WooCommerce removes old entries. The access token is never logged.',
						'upgeoseo-inventory-sync-for-square'
					) }
				</p>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __(
						'Log request and response bodies',
						'upgeoseo-inventory-sync-for-square'
					) }
					help={ __(
						'Off by default. Adds what is sent to Square and what it answers (your catalog, counts and locations) to the log, for troubleshooting.',
						'upgeoseo-inventory-sync-for-square'
					) }
					checked={ !! health.log_bodies }
					disabled={ busy }
					onChange={ toggleBodies }
				/>
				<p>
					<Button
						variant="secondary"
						isBusy={ busy }
						disabled={ busy }
						onClick={ refresh }
					>
						{ __(
							'Refresh',
							'upgeoseo-inventory-sync-for-square'
						) }
					</Button>
				</p>
			</CardBody>
		</Card>
	);
};

export default HealthCard;
