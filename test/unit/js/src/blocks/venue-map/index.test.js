/**
 * External dependencies
 */
import { describe, expect, it, jest } from '@jest/globals';

/**
 * WordPress dependencies
 */
import { registerBlockVariation } from '@wordpress/blocks';

jest.mock( '@wordpress/blocks', () => ( {
	registerBlockType: jest.fn(),
	registerBlockVariation: jest.fn(),
} ) );

jest.mock( 'leaflet/dist/leaflet.css', () => ( {} ), { virtual: true } );
jest.mock( 'leaflet-gesture-handling/dist/leaflet-gesture-handling.css', () => ( {} ), { virtual: true } );
jest.mock( '@src/blocks/venue-map/edit', () => () => null );
jest.mock( '@src/blocks/venue-map/style.scss', () => ( {} ), { virtual: true } );

require( '@src/blocks/venue-map' );

describe( 'Map registration', () => {
	it( 'names the map after what it shows, offering only the Map block in the inserter', () => {
		expect( registerBlockVariation ).toHaveBeenCalledTimes( 2 );
		expect( registerBlockVariation ).toHaveBeenCalledWith(
			'gatherpress/venue-map',
			expect.objectContaining( {
				name: 'venue',
				title: 'Venue Map',
				attributes: { showQueryEvents: false },
				isActive: [ 'showQueryEvents' ],
				scope: [ 'block' ],
			} ),
		);
		expect( registerBlockVariation ).toHaveBeenCalledWith(
			'gatherpress/venue-map',
			expect.objectContaining( {
				name: 'query-events',
				title: 'Event Map',
				attributes: { showQueryEvents: true },
				isActive: [ 'showQueryEvents' ],
				scope: [ 'block' ],
			} ),
		);
	} );
} );
