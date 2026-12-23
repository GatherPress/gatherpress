/**
 * External dependencies
 */
import { afterEach, describe, expect, it, jest } from '@jest/globals';

/**
 * Real Leaflet, without the gesture-handling plugin, so the attribution
 * control writes its text the way it does on the page.
 */
jest.mock( '@src/helpers/leaflet', () => ( {
	loadLeaflet: () => Promise.resolve( jest.requireActual( 'leaflet' ) ),
} ) );

/**
 * Internal dependencies
 */
import { mountMap } from '@src/blocks/map/mount';

/**
 * Mount a Leaflet map with an attribution, and wait for Leaflet to start.
 *
 * @since TBD
 *
 * @param {string} attribution The attribution string from the block's context.
 *
 * @return {Promise<HTMLElement>} The wrapper the map mounted into.
 */
async function mountWithAttribution( attribution ) {
	const wrapper = document.createElement( 'div' );

	document.body.appendChild( wrapper );

	mountMap( wrapper, {
		latitude: '52.5',
		longitude: '13.4',
		mapZoomLevel: 10,
		mapPlatform: 'osm',
		mapTileUrl: 'https://tiles.example.test/{z}/{x}/{y}.png',
		mapTileAttribution: attribution,
		i18n: {},
	} );

	// Leaflet loads through a promise; let it settle.
	await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

	return wrapper;
}

describe( 'map attribution', () => {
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
