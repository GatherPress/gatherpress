/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { act, renderHook } from '@testing-library/react';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import { getRestPath, useRestRecords } from '@src/helpers/rest';

/**
 * A request that settles when the test says.
 *
 * @return {Object} The promise and its resolve and reject.
 */
const deferred = () => {
	let resolve;
	let reject;
	const promise = new Promise( ( yes, no ) => {
		resolve = yes;
		reject = no;
	} );

	return { promise, resolve, reject };
};

describe( 'getRestPath', () => {
	it( 'builds the route from the namespace and base', () => {
		expect( getRestPath( { rest_base: 'productions', rest_namespace: 'acme/v1' } ) ).toBe( '/acme/v1/productions' );
		expect( getRestPath( { rest_base: 'gatherpress_events' } ) ).toBe( '/wp/v2/gatherpress_events' );
	} );

	it( 'has no route until the post type loads', () => {
		expect( getRestPath( undefined ) ).toBeNull();
		expect( getRestPath( { rest_namespace: 'wp/v2' } ) ).toBeNull();
	} );
} );

describe( 'useRestRecords', () => {
	beforeEach( () => {
		apiFetch.mockReset();
	} );

	it( 'fetches nothing without a path', () => {
		const { result } = renderHook( () => useRestRecords( null ) );

		expect( apiFetch ).not.toHaveBeenCalled();
		expect( result.current ).toEqual( { records: null, failed: false } );
	} );

	it( 'gives the records once they load', async () => {
		const request = deferred();
		apiFetch.mockReturnValue( request.promise );

		const { result } = renderHook( () => useRestRecords( '/wp/v2/a' ) );

		expect( result.current ).toEqual( { records: null, failed: false } );

		await act( async () => request.resolve( [ { id: 1 } ] ) );

		expect( apiFetch ).toHaveBeenCalledWith( { path: '/wp/v2/a' } );
		expect( result.current ).toEqual( { records: [ { id: 1 } ], failed: false } );
	} );

	it( 'says when the request fails', async () => {
		const request = deferred();
		apiFetch.mockReturnValue( request.promise );

		const { result } = renderHook( () => useRestRecords( '/wp/v2/a' ) );

		await act( async () => request.reject( new Error( 'rest_invalid_param' ) ) );

		expect( result.current ).toEqual( { records: [], failed: true } );
	} );

	it( 'drops the response to a path it no longer shows', async () => {
		const first = deferred();
		const second = deferred();
		apiFetch.mockReturnValueOnce( first.promise ).mockReturnValueOnce( second.promise );

		const { result, rerender } = renderHook( ( { path } ) => useRestRecords( path ), {
			initialProps: { path: '/wp/v2/a' },
		} );

		rerender( { path: '/wp/v2/b' } );
		await act( async () => first.resolve( [ { id: 1 } ] ) );

		expect( result.current ).toEqual( { records: null, failed: false } );

		await act( async () => second.resolve( [ { id: 2 } ] ) );

		expect( result.current ).toEqual( { records: [ { id: 2 } ], failed: false } );
	} );
} );
