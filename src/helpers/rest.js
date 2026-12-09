/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useState } from '@wordpress/element';

/**
 * The REST route of a post type's collection.
 *
 * @since TBD
 *
 * @param {Object|undefined} postType The post type record, with `rest_base` and `rest_namespace`.
 *
 * @return {string|null} The route, or null until the record loads.
 */
export function getRestPath( postType ) {
	if ( ! postType?.rest_base ) {
		return null;
	}

	return `/${ postType.rest_namespace ?? 'wp/v2' }/${ postType.rest_base }`;
}

/**
 * Fetches a REST path's records, keeping only the response to the current path.
 *
 * @since TBD
 *
 * @param {string|null} path The path, or null to fetch nothing.
 *
 * @return {Object} `records`: the records, or null while they load; `failed`: whether the request failed.
 */
export function useRestRecords( path ) {
	const [ result, setResult ] = useState( { path: null, records: null, failed: false } );

	useEffect( () => {
		if ( ! path ) {
			return;
		}

		let current = true;

		apiFetch( { path } )
			.then( ( records ) => ( { path, records, failed: false } ) )
			.catch( () => ( { path, records: [], failed: true } ) )
			.then( ( fetched ) => current && setResult( fetched ) );

		return () => {
			current = false;
		};
	}, [ path ] );

	return result.path === path && path
		? { records: result.records, failed: result.failed }
		: { records: null, failed: false };
}
