/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';

const mockAddInitHook = jest.fn();

/**
 * Loads a fresh copy of the helper against a given gesture plugin shape.
 *
 * @param {Object} gesture Exports of the gesture-handling plugin.
 * @param {Object} leaflet Extra properties of the Leaflet namespace.
 *
 * @return {Object} The helper module.
 */
function loadHelper( gesture, leaflet = {} ) {
	jest.resetModules();
	jest.doMock( 'leaflet', () => ( {
		__esModule: true,
		default: { Map: { addInitHook: mockAddInitHook }, ...leaflet },
	} ) );
	jest.doMock( 'leaflet-gesture-handling', () => ( {
		__esModule: true,
		...gesture,
	} ) );

	return require( '@src/helpers/leaflet' );
}

describe( 'loadLeaflet', () => {
	beforeEach( () => {
		mockAddInitHook.mockClear();
	} );

	it( 'loads Leaflet once and registers gesture handling once', async () => {
		const handler = function GestureHandling() {};
		const { loadLeaflet } = loadHelper( { GestureHandling: handler } );

		const first = await loadLeaflet();
		const second = await loadLeaflet();

		expect( first ).toBe( second );
		expect( mockAddInitHook ).toHaveBeenCalledTimes( 1 );
		expect( mockAddInitHook ).toHaveBeenCalledWith(
			'addHandler',
			'gestureHandling',
			handler,
		);
	} );

	it( 'falls back to the default export of the plugin', async () => {
		const handler = function Fallback() {};
		const { loadLeaflet } = loadHelper( { default: handler } );

		await loadLeaflet();

		expect( mockAddInitHook ).toHaveBeenCalledWith(
			'addHandler',
			'gestureHandling',
			handler,
		);
	} );

	it( 'falls back to the handler on the Leaflet namespace', async () => {
		const handler = function OnLeaflet() {};
		const { loadLeaflet } = loadHelper( {}, { GestureHandling: handler } );

		await loadLeaflet();

		expect( mockAddInitHook ).toHaveBeenCalledWith(
			'addHandler',
			'gestureHandling',
			handler,
		);
	} );
} );
