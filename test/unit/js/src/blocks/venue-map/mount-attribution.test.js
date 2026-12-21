/**
 * External dependencies
 */
import { afterEach, describe, expect, it, jest } from '@jest/globals';

/**
 * Mock the Interactivity API so the test can call the store's init
 * callback with a crafted element and context.
 */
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

/**
 * Real Leaflet, with a stand-in for the gesture-handling plugin, so the
 * attribution control writes its text the way it does on the page.
 */
jest.mock( 'leaflet-gesture-handling', () => ( {
	__esModule: true,
	GestureHandling: class GestureHandling {
		enable() {}
		disable() {}
	},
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
import '@src/blocks/venue-map/view';

/**
 * Mount a Leaflet map with an attribution, and wait for Leaflet to start.
 *
 * @since 0.37.3
 *
 * @param {string} attribution The attribution string from the block's context.
 *
 * @return {Promise<HTMLElement>} The wrapper the map mounted into.
 */
async function mountWithAttribution( attribution ) {
	const wrapper = document.createElement( 'div' );

	document.body.appendChild( wrapper );

	getElement.mockReturnValue( { ref: wrapper } );
	getContext.mockReturnValue( {
		latitude: '52.5',
		longitude: '13.4',
		mapZoomLevel: 10,
		mapPlatform: 'osm',
		mapTileUrl: 'https://tiles.example.test/{z}/{x}/{y}.png',
		mapTileAttribution: attribution,
		i18n: {},
	} );

	stores[ 'gatherpress/venue-map' ].callbacks.init();

	// Leaflet loads through a promise; let it settle.
	for (
		let i = 0;
		20 > i && ! wrapper.querySelector( '.leaflet-control-attribution' );
		i++
	) {
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
	}

	return wrapper;
}

describe( 'venue map attribution', () => {
	afterEach( () => {
		document.body.innerHTML = '';
	} );

	it( 'shows an encoded custom attribution as text', async () => {
		const wrapper = await mountWithAttribution(
			'Tiles &lt;img src=x onerror=alert(1)&gt;',
		);
		const control = wrapper.querySelector( '.leaflet-control-attribution' );

		expect( control ).not.toBeNull();
		expect( control.querySelector( 'img' ) ).toBeNull();
		expect( control.textContent ).toContain(
			'Tiles <img src=x onerror=alert(1)>',
		);
	} );

	it( 'keeps the default attribution links', async () => {
		const wrapper = await mountWithAttribution(
			'© <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors © <a href="https://carto.com/attributions">CARTO</a>',
		);
		const links = [
			...wrapper.querySelectorAll( '.leaflet-control-attribution a' ),
		].map( ( link ) => link.textContent );

		expect( links ).toEqual(
			expect.arrayContaining( [ 'OpenStreetMap', 'CARTO' ] ),
		);
	} );
} );
