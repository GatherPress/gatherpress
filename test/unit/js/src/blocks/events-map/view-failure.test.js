/**
 * External dependencies
 */
import { describe, expect, it, jest } from '@jest/globals';

jest.mock(
	'@wordpress/interactivity',
	() => {
		const stores = {};

		return {
			store: ( name, config = {} ) => {
				stores[ name ] = config;
				return config;
			},
			getElement: jest.fn(),
			getContext: jest.fn(),
			__stores: stores,
		};
	},
	{ virtual: true },
);

jest.mock( '@src/helpers/leaflet', () => ( {
	loadLeaflet: jest.fn( () => Promise.reject( new Error( 'offline' ) ) ),
} ) );

/**
 * WordPress dependencies
 */
import {
	__stores as stores,
	getElement,
	getContext,
} from '@wordpress/interactivity';

/**
 * Internal dependencies
 */
import '@src/blocks/events-map/view';

describe( 'events-map view when Leaflet fails to load', () => {
	it( 'leaves the baseline list in place', async () => {
		document.body.innerHTML = '<div class="wrap"><ol></ol></div>';
		const ref = document.querySelector( '.wrap' );

		getElement.mockReturnValue( { ref } );
		getContext.mockReturnValue( { height: 400, markers: [] } );
		stores[ 'gatherpress/events-map' ].callbacks.init();

		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

		expect( ref.querySelector( '.gatherpress-events-map__map' ) ).toBeNull();
		expect( ref.querySelector( 'ol' ) ).not.toBeNull();
	} );
} );
