/**
 * External dependencies
 */
import { act, render } from '@testing-library/react';
import { beforeEach, describe, expect, it, jest } from '@jest/globals';

/**
 * A Leaflet stand-in that records the options each marker gets, and the
 * content each marker's popup gets.
 */
const mockMarker = jest.fn();
const mockBindPopup = jest.fn();

jest.mock( 'leaflet', () => {
	const map = {
		setView: jest.fn( () => map ),
		invalidateSize: jest.fn(),
		remove: jest.fn(),
	};
	const layer = { on: jest.fn(), addTo: jest.fn() };

	function DefaultIcon( options ) {
		this.options = options;
	}

	return {
		__esModule: true,
		default: {
			Map: { addInitHook: jest.fn() },
			Icon: { Default: DefaultIcon },
			map: jest.fn( () => map ),
			tileLayer: jest.fn( () => layer ),
			marker: ( latLng, options ) => {
				mockMarker( latLng, options );
				return { addTo: () => ( { bindPopup: mockBindPopup } ) };
			},
		},
	};
} );

jest.mock( 'leaflet/dist/leaflet.css', () => ( {} ), { virtual: true } );
jest.mock(
	'leaflet-gesture-handling/dist/leaflet-gesture-handling.css',
	() => ( {} ),
	{ virtual: true },
);
jest.mock( 'leaflet-gesture-handling', () => ( {} ) );

jest.mock( '@wordpress/data', () => ( {
	select: jest.fn( () => null ),
} ) );

jest.mock( '@src/helpers/editor-settings', () => ( {
	getFromConfig: jest.fn( () => '' ),
} ) );

/**
 * Internal dependencies
 */
import OpenStreetMap from '@src/components/OpenStreetMap';

/**
 * Renders the map and settles the Leaflet loader.
 *
 * The loader is a chain of mocked dynamic imports, so it finishes in a fixed
 * number of microtask turns. Each `act()` flushes the pending promises and
 * the React effects they trigger, without any wall-clock timeout.
 *
 * @param {JSX.Element} element The map element to render.
 *
 * @return {Promise<void>} Resolves once the marker is placed.
 */
async function renderMap( element ) {
	await act( async () => {
		render( element );
	} );

	for ( let i = 0; 50 > i && 0 === mockMarker.mock.calls.length; i++ ) {
		await act( async () => {} );
	}
}

describe( 'OpenStreetMap marker name', () => {
	beforeEach( () => {
		mockMarker.mockClear();
	} );

	it( 'names the marker after the venue', async () => {
		await renderMap(
			<OpenStreetMap
				location="1600 Pennsylvania Avenue NW, Washington, DC 20500"
				markerLabel="QA Venue Hall"
				latitude="38.8976763"
				longitude="-77.0365298"
			/>,
		);

		expect( mockMarker ).toHaveBeenCalled();
		expect( mockMarker.mock.calls.at( -1 )[ 1 ].alt ).toBe( 'QA Venue Hall' );
	} );

	it( 'falls back to the location, never to "Marker"', async () => {
		await renderMap(
			<OpenStreetMap
				location="1600 Pennsylvania Avenue NW, Washington, DC 20500"
				latitude="38.8976763"
				longitude="-77.0365298"
			/>,
		);

		expect( mockMarker ).toHaveBeenCalled();
		expect( mockMarker.mock.calls.at( -1 )[ 1 ].alt ).toBe(
			'1600 Pennsylvania Avenue NW, Washington, DC 20500',
		);
	} );
} );

describe( 'OpenStreetMap popup', () => {
	beforeEach( () => {
		mockMarker.mockClear();
		mockBindPopup.mockClear();
	} );

	it( 'shows the location as text', async () => {
		const location = 'Smith & Sons <Unit 5>, 1 Main St';

		await renderMap(
			<OpenStreetMap
				location={ location }
				latitude="38.8976763"
				longitude="-77.0365298"
			/>,
		);

		expect( mockBindPopup ).toHaveBeenCalled();

		const content = mockBindPopup.mock.calls.at( -1 )[ 0 ];

		expect( content ).toBeInstanceOf( HTMLElement );
		expect( content.textContent ).toBe( location );
		expect( content.children ).toHaveLength( 0 );
	} );

	it( 'shows an empty popup when there is no location', async () => {
		await renderMap(
			<OpenStreetMap latitude="38.8976763" longitude="-77.0365298" />,
		);

		expect( mockBindPopup ).toHaveBeenCalled();
		expect( mockBindPopup.mock.calls.at( -1 )[ 0 ].textContent ).toBe( '' );
	} );
} );

describe( 'OpenStreetMap tile error', () => {
	beforeEach( () => {
		mockMarker.mockClear();
	} );

	it( 'shows the tile error with its class names, the old one too until 0.39.0', async () => {
		await renderMap(
			<OpenStreetMap
				location="1 Main Street"
				latitude="52.5"
				longitude="13.4"
			/>,
		);

		const L = require( 'leaflet' ).default;
		const layer = L.tileLayer.mock.results.at( -1 ).value;
		const [ , onError ] = layer.on.mock.calls.findLast( ( [ name ] ) => 'tileerror' === name );

		// No tile loaded yet, so the error shows.
		await act( async () => onError() );

		expect(
			document.querySelector( '.gatherpress-map__tile-error.gatherpress-venue-map__tile-error' ),
		).not.toBeNull();
	} );
} );
