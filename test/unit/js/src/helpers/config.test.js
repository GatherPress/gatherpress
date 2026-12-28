/**
 * External dependencies
 */
import { afterEach, describe, expect, it } from '@jest/globals';

/**
 * Internal dependencies
 */
import { getConfig } from '@src/helpers/config';
import { printConfig } from '../../print-config';

describe( 'getConfig', () => {
	afterEach( () => {
		document.body.replaceChildren();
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

	it( 'returns the fallback when the tag is not JSON', () => {
		printConfig( {} ).textContent = '{';

		expect( getConfig( 'limit', 5 ) ).toBe( 5 );
	} );
} );
