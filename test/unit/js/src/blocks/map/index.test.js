/**
 * External dependencies
 */
import { describe, expect, it, jest } from '@jest/globals';

/**
 * WordPress dependencies
 */
import { registerBlockType } from '@wordpress/blocks';

/**
 * Internal dependencies
 */
import metadata from '@src/blocks/map/block.json';

jest.mock( '@wordpress/blocks', () => ( {
	registerBlockType: jest.fn(),
} ) );

jest.mock( 'leaflet/dist/leaflet.css', () => ( {} ), { virtual: true } );
jest.mock( 'leaflet-gesture-handling/dist/leaflet-gesture-handling.css', () => ( {} ), { virtual: true } );
jest.mock( '@src/blocks/map/edit', () => () => null );
jest.mock( '@src/blocks/map/style.scss', () => ( {} ), { virtual: true } );

require( '@src/blocks/map' );

describe( 'Map registration', () => {
	it( 'registers the Map block, named after what it shows', () => {
		expect( registerBlockType ).toHaveBeenCalledWith( 'gatherpress/map', expect.any( Object ) );
		expect( metadata.title ).toBe( 'Map' );

		// The variations only name the block, so the inserter offers the one Map block.
		expect( metadata.variations ).toEqual( [
			expect.objectContaining( {
				name: 'venue',
				title: 'Venue Map',
				attributes: { showQueryLoop: false },
				isActive: [ 'showQueryLoop' ],
				scope: [ 'block' ],
			} ),
			expect.objectContaining( {
				name: 'query-loop',
				title: 'Query Loop Map',
				attributes: { showQueryLoop: true },
				isActive: [ 'showQueryLoop' ],
				scope: [ 'block' ],
			} ),
		] );
	} );
} );
