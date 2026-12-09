/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';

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
 * While a refetch of the same path runs, the records it had stay.
 *
 * @since TBD
 *
 * @param {string|null} path The path, or null to fetch nothing.
 *
 * @return {Object} `records`: the records, or null while they load; `failed`: whether the request failed;
 *                  `refetch`: fetches the path again.
 */
export function useRestRecords( path ) {
	const [ result, setResult ] = useState( { path: null, records: null, failed: false } );
	const [ revision, setRevision ] = useState( 0 );
	const refetch = useCallback( () => setRevision( ( count ) => count + 1 ), [] );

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
	}, [ path, revision ] );

	return result.path === path && path
		? { records: result.records, failed: result.failed, refetch }
		: { records: null, failed: false, refetch };
}

/**
 * Calls back when a loaded value is replaced by another, as core-data's records are when one is saved.
 *
 * Loading, from nothing to a value or back, doesn't count.
 *
 * @since TBD
 *
 * @param {*}        value    The value, such as a `getEntityRecords()` result.
 * @param {Function} callback What to do when it changes.
 *
 * @return {void}
 */
export function useOnReplace( value, callback ) {
	const previous = useRef( value );

	useEffect( () => {
		if ( previous.current && value && previous.current !== value ) {
			callback();
		}

		previous.current = value;
	}, [ value, callback ] );
}
