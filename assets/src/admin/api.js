import apiFetch from '@wordpress/api-fetch';

const BASE = '/upgeoseo-sq/v1';

/**
 * @return {Promise<Object>} The state.
 */
export const getConnection = () => apiFetch( { path: BASE + '/connection' } );

/**
 * @return {Promise<Object>} { authorize_url }.
 */
export const connect = () =>
	apiFetch( { path: BASE + '/connection', method: 'POST' } );

/**
 * @param {Object} data { result, state, code }.
 * @return {Promise<Object>} The state.
 */
export const complete = ( data ) =>
	apiFetch( { path: BASE + '/connection/complete', method: 'POST', data } );

/**
 * @return {Promise<Object>} The state.
 */
export const recheck = () =>
	apiFetch( { path: BASE + '/connection/recheck', method: 'POST' } );

/**
 * @param {boolean} local Forget without revoking.
 * @return {Promise<Object>} The state.
 */
export const disconnect = ( local = false ) =>
	apiFetch( {
		path: BASE + '/connection' + ( local ? '?local=1' : '' ),
		method: 'DELETE',
	} );

/**
 * @return {Promise<Object>} { locations, location_id }.
 */
export const getLocations = () => apiFetch( { path: BASE + '/locations' } );

/**
 * @param {string} locationId Location id.
 * @return {Promise<Object>} The state.
 */
export const saveLocation = ( locationId ) =>
	apiFetch( {
		path: BASE + '/settings',
		method: 'POST',
		data: { location_id: locationId },
	} );

/**
 * @return {Promise<Object>} The state.
 */
export const getSync = () => apiFetch( { path: BASE + '/sync' } );

/**
 * @param {boolean} syncEnabled Whether the sync runs.
 * @param {number}  buffer      Units held back.
 * @return {Promise<Object>} The state.
 */
export const saveSync = ( syncEnabled, buffer ) =>
	apiFetch( {
		path: BASE + '/sync',
		method: 'POST',
		data: { sync_enabled: syncEnabled, buffer },
	} );

/**
 * @return {Promise<Object>} The state.
 */
export const runSync = () =>
	apiFetch( { path: BASE + '/sync/run', method: 'POST' } );

/**
 * @return {Promise<Object>} The report.
 */
export const getHealth = () => apiFetch( { path: BASE + '/health' } );

/**
 * @param {boolean} logBodies Whether the call log keeps Square's bodies.
 * @return {Promise<Object>} The connection state, with log_bodies.
 */
export const saveLogBodies = ( logBodies ) =>
	apiFetch( {
		path: BASE + '/settings',
		method: 'POST',
		data: { log_bodies: logBodies },
	} );

/**
 * @return {Promise<Object>} The state.
 */
export const getImport = () => apiFetch( { path: BASE + '/import' } );

/**
 * @param {string} action preview, start or cancel.
 * @return {Promise<Object>} The state.
 */
export const importAction = ( action ) =>
	apiFetch( { path: BASE + '/import', method: 'POST', data: { action } } );
