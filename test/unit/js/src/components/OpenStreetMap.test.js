/**
 * External dependencies
 */
import { act, cleanup, render } from '@testing-library/react';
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
 * WordPress dependencies
 */
import { select } from '@wordpress/data';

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

/**
 * A ResizeObserver, which jsdom lacks, that lets a test resize the map.
 */
const mockDisconnect = jest.fn();
let resize;

window.ResizeObserver = class {
	constructor( callback ) {
		resize = callback;
	}
	observe() {}
	disconnect() {
		mockDisconnect();
	}
};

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

describe( 'OpenStreetMap in its container', () => {
	const map = ( props ) => <OpenStreetMap location="1 Main Street" latitude="52.5" longitude="13.4" { ...props } />;
	const L = require( 'leaflet' ).default;
	const instance = () => L.map.mock.results.at( -1 ).value;

	beforeEach( () => {
		mockMarker.mockClear();
		mockDisconnect.mockClear();
		select.mockReturnValue( null );
	} );

	it( 'keeps the place in the middle once laid out and when resized', async () => {
		await renderMap( map() );
		instance().setView.mockClear();
		instance().invalidateSize.mockClear();

		await act( async () => new Promise( ( resolve ) => requestAnimationFrame( resolve ) ) );
		instance().setView.mockClear();
		instance().invalidateSize.mockClear();

		resize();
		expect( instance().invalidateSize ).toHaveBeenCalledTimes( 1 );
		expect( instance().setView ).toHaveBeenCalledWith( [ '52.5', '13.4' ], 10 );
	} );

	it( 'leaves a map alone that is taken away before it is laid out', async () => {
		await renderMap( map() );

		const { invalidateSize } = instance();

		cleanup();
		invalidateSize.mockClear();
		await act( async () => new Promise( ( resolve ) => requestAnimationFrame( resolve ) ) );

		expect( invalidateSize ).not.toHaveBeenCalled();
	} );

	it( 'takes the old map away when the place changes or is removed', async () => {
		let rerender;

		await act( async () => ( { rerender } = render( map() ) ) );
		for ( let i = 0; 50 > i && ! mockMarker.mock.calls.length; i++ ) {
			await act( async () => {} );
		}
		instance().remove.mockClear();

		await act( async () => rerender( map( { latitude: '48.8' } ) ) );
		expect( instance().remove ).toHaveBeenCalledTimes( 1 );
		expect( mockDisconnect ).toHaveBeenCalledTimes( 1 );
		expect( mockMarker ).toHaveBeenLastCalledWith( [ '48.8', '13.4' ], expect.anything() );

		await act( async () => rerender( map( { latitude: '' } ) ) );
		expect( instance().remove ).toHaveBeenCalledTimes( 2 );
		expect( document.querySelector( '[id^="map-"]' ) ).toBeNull();
	} );

	it( 'takes no clicks or focus in the post editor, so a click selects the block', async () => {
		await renderMap( map() );
		expect( document.querySelector( '[inert]' ) ).toBeNull();

		select.mockReturnValue( {} );
		mockMarker.mockClear();
		await renderMap( map() );
		expect( document.querySelector( '[inert]' ) ).not.toBeNull();
	} );

	it( 'shows no error for one missing tile when others load', async () => {
		await renderMap( map() );

		const layer = L.tileLayer.mock.results.at( -1 ).value;
		const on = ( event ) => layer.on.mock.calls.findLast( ( [ name ] ) => event === name )[ 1 ];

		await act( async () => {
			on( 'tileload' )();
			on( 'tileerror' )();
		} );

		expect( document.querySelector( 'output' ) ).toBeNull();
	} );
} );
