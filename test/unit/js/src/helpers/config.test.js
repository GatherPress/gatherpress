/**
 * External dependencies
 */
import { afterEach, describe, expect, it, jest } from '@jest/globals';

/**
 * Internal dependencies
 */
import { getConfig } from '@src/helpers/config';
import { printConfig } from '../../print-config';

describe( 'getConfig', () => {
	afterEach( () => {
		jest.restoreAllMocks();
	} );

	it( 'returns the value PHP sent', () => {
		printConfig( { mapTypes: [ 'roadmap' ], limit: 0 } );

		expect( getConfig( 'mapTypes', [] ) ).toEqual( [ 'roadmap' ] );
		expect( getConfig( 'limit', 5 ) ).toBe( 0 );
	} );

	it( 'returns the fallback for a value PHP did not send', () => {
		printConfig( { mapTypes: [ 'roadmap' ] } );

		expect( getConfig( 'other', 'fallback' ) ).toBe( 'fallback' );
	} );

	it( 'returns the fallback without the tag, and the value once the tag is there', () => {
		expect( getConfig( 'limit', 5 ) ).toBe( 5 );

		printConfig( { limit: 7 } );

		expect( getConfig( 'limit', 5 ) ).toBe( 7 );
	} );

	it( 'parses the tag once, however many values are read', () => {
		const parse = jest.spyOn( JSON, 'parse' );

		printConfig( { limit: 7, other: 8 } );

		expect( getConfig( 'limit', 5 ) ).toBe( 7 );
		expect( getConfig( 'other', 5 ) ).toBe( 8 );
		expect( parse ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'returns the fallback when the tag has no values', () => {
		printConfig( null );

		expect( getConfig( 'limit', 5 ) ).toBe( 5 );
	} );

	it( 'returns the fallback when the tag is not JSON', () => {
		printConfig( {} ).textContent = '{';

		expect( getConfig( 'limit', 5 ) ).toBe( 5 );
	} );
} );
