import {
	Button,
	Card,
	CardBody,
	CardHeader,
	Notice,
	Spinner,
} from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import { getImport, importAction } from './api';

/**
 * @param {Object} failure The rejection of apiFetch.
 * @return {string} The message.
 */
const message = ( failure ) =>
	( failure && failure.message ) ||
	__(
		'Something went wrong. Try again.',
		'upgeoseo-inventory-sync-for-square'
	);

/**
 * @param {Object} state The import state.
 * @return {string} The label.
 */
const statusLabel = ( state ) => {
	const preview = 'preview' === state.mode;
	switch ( state.status ) {
		case 'running':
			return preview
				? __( 'Preview running', 'upgeoseo-inventory-sync-for-square' )
				: __( 'Import running', 'upgeoseo-inventory-sync-for-square' );
		case 'done':
			return preview
				? __( 'Preview done', 'upgeoseo-inventory-sync-for-square' )
				: __( 'Import done', 'upgeoseo-inventory-sync-for-square' );
		case 'cancelled':
			return __( 'Cancelled', 'upgeoseo-inventory-sync-for-square' );
		case 'failed':
			return __( 'Stopped', 'upgeoseo-inventory-sync-for-square' );
	}
	return __( 'Not run yet', 'upgeoseo-inventory-sync-for-square' );
};

/**
 * @param {Object} state The import state.
 * @return {string} The progress.
 */
const progress = ( state ) => {
	if ( 'images' === state.phase ) {
		return sprintf(
			/* translators: 1: images downloaded or reused so far; 2: images to fetch. */
			__(
				'Downloading images: %1$d of %2$d. The products are already in the store.',
				'upgeoseo-inventory-sync-for-square'
			),
			state.images ? state.images.done : 0,
			state.images ? state.images.queued : 0
		);
	}
	return 'scan' === state.phase
		? sprintf(
				/* translators: %d: number of Square variations read. */
				__(
					'Reading Square’s catalog: %d variations so far.',
					'upgeoseo-inventory-sync-for-square'
				),
				state.variations_scanned
			)
		: sprintf(
				/* translators: 1: variations checked; 2: variations in Square's catalog. */
				__(
					'Checking the items: %1$d of %2$d variations.',
					'upgeoseo-inventory-sync-for-square'
				),
				state.variations_done,
				state.variations_scanned
			);
};

/**
 * @param {Object}  images  The state's image counts.
 * @param {boolean} preview Whether the run is a preview.
 * @return {string} The counts.
 */
const imageCounts = ( images, preview ) =>
	preview
		? sprintf(
				/* translators: 1: images to download; 2: images already in the media library; 3: images skipped. */
				__(
					'%1$d to download, %2$d already in the media library, %3$d skipped',
					'upgeoseo-inventory-sync-for-square'
				),
				images.downloaded,
				images.reused,
				images.skipped
			)
		: sprintf(
				/* translators: 1: images downloaded; 2: images already in the media library; 3: images skipped. */
				__(
					'%1$d downloaded, %2$d already in the media library, %3$d skipped',
					'upgeoseo-inventory-sync-for-square'
				),
				images.downloaded,
				images.reused,
				images.skipped
			);

/**
 * @param {Object}  categories The state's category counts.
 * @param {boolean} preview    Whether the run is a preview.
 * @return {string} The counts.
 */
const categoryCounts = ( categories, preview ) =>
	preview
		? sprintf(
				/* translators: 1: categories to create; 2: categories already in WooCommerce; 3: categories skipped. */
				__(
					'%1$d to create, %2$d already in WooCommerce, %3$d skipped',
					'upgeoseo-inventory-sync-for-square'
				),
				categories.created,
				categories.reused,
				categories.skipped
			)
		: sprintf(
				/* translators: 1: categories created; 2: categories already in WooCommerce; 3: categories skipped. */
				__(
					'%1$d created, %2$d already in WooCommerce, %3$d skipped',
					'upgeoseo-inventory-sync-for-square'
				),
				categories.created,
				categories.reused,
				categories.skipped
			);

/**
 * @param {Object} props      Props.
 * @param {Array}  props.rows [ { code, label, count } ].
 * @return {Element|null} The table.
 */
const Counts = ( { rows } ) =>
	rows && rows.length > 0 ? (
		<table className="widefat striped" style={ { marginTop: '8px' } }>
			<tbody>
				{ rows.map( ( row ) => (
					<tr key={ row.code }>
						<td>{ row.label }</td>
						<td>{ row.count }</td>
					</tr>
				) ) }
			</tbody>
		</table>
	) : null;

/**
 * @return {Element|null} The card, or nothing before Square is connected.
 */
const ImportCard = () => {
	const [ state, setState ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );

	useEffect( () => {
		getImport().then( setState, () => setState( false ) );
	}, [] );

	const active = !! ( state && state.active );
	useEffect( () => {
		if ( ! active ) {
			return undefined;
		}
		const timer = setInterval( () => {
			getImport().then( setState, () => {} );
		}, 5000 );
		return () => clearInterval( timer );
	}, [ active ] );

	if ( null === state ) {
		return <Spinner />;
	}
	if ( false === state || 'not_connected' === state.connection ) {
		return null;
	}

	const act = ( action ) => {
		setBusy( true );
		setError( '' );
		importAction( action )
			.then( setState )
			.catch( ( failure ) => setError( message( failure ) ) )
			.finally( () => setBusy( false ) );
	};

	const preview = 'preview' === state.mode;
	const finished = [ 'done', 'cancelled', 'failed' ].includes( state.status );

	return (
		<Card style={ { marginTop: '16px' } }>
			<CardHeader>
				<h2>
					{ __(
						'Import products from Square',
						'upgeoseo-inventory-sync-for-square'
					) }
				</h2>
			</CardHeader>
			<CardBody>
				{ error && (
					<Notice status="error" isDismissible={ false }>
						{ error }
					</Notice>
				) }
				<p>
					{ __(
						'Creates a WooCommerce product for each Square item sold at the chosen location: its name, description, images, categories, SKUs, price and stock. An item with several variations becomes a variable product. A SKU that is already in WooCommerce is linked to Square, never created twice, and its product is left as it is. Taxes and modifiers are not imported.',
						'upgeoseo-inventory-sync-for-square'
					) }
				</p>
				<p>
					{ __(
						'Products with a price are published at once. Run the preview first: it shows what the import would do and changes nothing.',
						'upgeoseo-inventory-sync-for-square'
					) }
				</p>
				{ ! state.sync_enabled && (
					<Notice status="info" isDismissible={ false }>
						{ __(
							'Turn the stock sync on above to keep the imported products’ stock in step with Square. Until then they keep the count from the import.',
							'upgeoseo-inventory-sync-for-square'
						) }
					</Notice>
				) }
				{ ! state.can_start && ! state.active && (
					<p>
						<em>
							{ 'no_location' === state.blocker
								? __(
										'Choose a Square location above to import its items.',
										'upgeoseo-inventory-sync-for-square'
									)
								: __(
										'Connect Square with catalog access to import its items.',
										'upgeoseo-inventory-sync-for-square'
									) }
						</em>
					</p>
				) }
				<p>
					<strong>{ statusLabel( state ) }</strong>
					{ state.active && <> — { progress( state ) }</> }
				</p>
				{ ( state.active || finished ) && (
					<table className="widefat striped">
						<tbody>
							<tr>
								<th>
									{ preview
										? __(
												'To create',
												'upgeoseo-inventory-sync-for-square'
											)
										: __(
												'Created',
												'upgeoseo-inventory-sync-for-square'
											) }
								</th>
								<td>
									{ sprintf(
										/* translators: 1: variations; 2: WooCommerce products. */
										__(
											'%1$d variations in %2$d new products',
											'upgeoseo-inventory-sync-for-square'
										),
										state.created,
										state.products
									) }
								</td>
							</tr>
							<tr>
								<th>
									{ __(
										'Already in WooCommerce (linked)',
										'upgeoseo-inventory-sync-for-square'
									) }
								</th>
								<td>{ state.matched }</td>
							</tr>
							<tr>
								<th>
									{ __(
										'Skipped',
										'upgeoseo-inventory-sync-for-square'
									) }
								</th>
								<td>{ state.skipped }</td>
							</tr>
							{ state.images && (
								<tr>
									<th>
										{ __(
											'Images',
											'upgeoseo-inventory-sync-for-square'
										) }
									</th>
									<td>
										{ imageCounts( state.images, preview ) }
									</td>
								</tr>
							) }
							{ state.categories && (
								<tr>
									<th>
										{ __(
											'Categories',
											'upgeoseo-inventory-sync-for-square'
										) }
									</th>
									<td>
										{ categoryCounts(
											state.categories,
											preview
										) }
									</td>
								</tr>
							) }
						</tbody>
					</table>
				) }
				{ state.reasons && state.reasons.length > 0 && (
					<>
						<h3>
							{ __(
								'Why variations were skipped',
								'upgeoseo-inventory-sync-for-square'
							) }
						</h3>
						<Counts rows={ state.reasons } />
					</>
				) }
				{ state.image_reasons && state.image_reasons.length > 0 && (
					<>
						<h3>
							{ __(
								'Why images were skipped',
								'upgeoseo-inventory-sync-for-square'
							) }
						</h3>
						<Counts rows={ state.image_reasons } />
					</>
				) }
				{ state.category_reasons &&
					state.category_reasons.length > 0 && (
						<>
							<h3>
								{ __(
									'Why categories were skipped',
									'upgeoseo-inventory-sync-for-square'
								) }
							</h3>
							<Counts rows={ state.category_reasons } />
						</>
					) }
				{ state.notes && state.notes.length > 0 && (
					<>
						<h3>
							{ __(
								'Notes on the new products',
								'upgeoseo-inventory-sync-for-square'
							) }
						</h3>
						<Counts rows={ state.notes } />
					</>
				) }
				{ state.skipped_rows && state.skipped_rows.length > 0 && (
					<details style={ { marginTop: '8px' } }>
						<summary>
							{ __(
								'Skipped variations',
								'upgeoseo-inventory-sync-for-square'
							) }
						</summary>
						<table className="widefat striped">
							<thead>
								<tr>
									<th>
										{ __(
											'Item',
											'upgeoseo-inventory-sync-for-square'
										) }
									</th>
									<th>
										{ __(
											'Variation',
											'upgeoseo-inventory-sync-for-square'
										) }
									</th>
									<th>
										{ __(
											'SKU',
											'upgeoseo-inventory-sync-for-square'
										) }
									</th>
									<th>
										{ __(
											'Reason',
											'upgeoseo-inventory-sync-for-square'
										) }
									</th>
								</tr>
							</thead>
							<tbody>
								{ state.skipped_rows.map( ( row, index ) => (
									<tr key={ index }>
										<td>{ row.item }</td>
										<td>{ row.variation }</td>
										<td>{ row.sku || '—' }</td>
										<td>{ row.label }</td>
									</tr>
								) ) }
							</tbody>
						</table>
					</details>
				) }
				{ state.last_error && (
					<Notice status="warning" isDismissible={ false }>
						{ state.last_error.label }
						{ state.last_error.message
							? ' (' + state.last_error.message + ')'
							: '' }
					</Notice>
				) }
				<p>
					{ state.active ? (
						<Button
							variant="secondary"
							isBusy={ busy }
							disabled={ busy }
							onClick={ () => act( 'cancel' ) }
						>
							{ __(
								'Cancel',
								'upgeoseo-inventory-sync-for-square'
							) }
						</Button>
					) : (
						<>
							<Button
								variant="secondary"
								isBusy={ busy }
								disabled={ busy || ! state.can_start }
								onClick={ () => act( 'preview' ) }
							>
								{ __(
									'Preview',
									'upgeoseo-inventory-sync-for-square'
								) }
							</Button>{ ' ' }
							<Button
								variant="primary"
								isBusy={ busy }
								disabled={ busy || ! state.can_start }
								onClick={ () => act( 'start' ) }
							>
								{ __(
									'Import products',
									'upgeoseo-inventory-sync-for-square'
								) }
							</Button>
						</>
					) }
				</p>
			</CardBody>
		</Card>
	);
};

export default ImportCard;
