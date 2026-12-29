/**
 * External dependencies
 */
import { afterEach, beforeEach, describe, expect, it, jest } from '@jest/globals';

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

const mockMap = {
	setView: jest.fn(),
	fitBounds: jest.fn(),
	invalidateSize: jest.fn(),
	remove: jest.fn(),
};

// The cleanup the last init() returned, which runs when the wrapper is removed.
let cleanup;

// Animation frames and resize observers under the test's control, put back after each test.
const originalResizeObserver = global.ResizeObserver;
const frames = new Map();
let observers = [];

/**
 * Queue animation frames, and let cancelling one remove it, as the browser does.
 *
 * @since TBD
 *
 * @return {void}
 */
function controlFrames() {
	let lastFrame = 0;

	jest.spyOn( window, 'requestAnimationFrame' ).mockImplementation( ( callback ) => {
		lastFrame += 1;
		frames.set( lastFrame, callback );

		return lastFrame;
	} );
	jest.spyOn( window, 'cancelAnimationFrame' ).mockImplementation( ( id ) => frames.delete( id ) );
}

/**
 * Record each resize observer, so a test can call it and see it disconnect.
 *
 * @since TBD
 *
 * @return {void}
 */
function controlObservers() {
	global.ResizeObserver = jest.fn( function ResizeObserver( callback ) {
		this.callback = callback;
		this.observe = jest.fn();
		this.disconnect = jest.fn();
		observers.push( this );
	} );
}

afterEach( () => {
	jest.restoreAllMocks();
	frames.clear();
	observers = [];

	if ( undefined === originalResizeObserver ) {
		delete global.ResizeObserver;
	} else {
		global.ResizeObserver = originalResizeObserver;
	}
} );
const mockPopups = [];
const mockPopupOptions = [];
const mockTileHandlers = {};

jest.mock( 'leaflet', () => {
	function DefaultIcon() {}

	return {
		__esModule: true,
		default: {
			Map: { addInitHook: jest.fn() },
			Icon: { Default: DefaultIcon },
			map: () => mockMap,
			tileLayer: () => ( {
				on: ( name, handler ) => ( mockTileHandlers[ name ] = handler ),
				addTo: jest.fn(),
			} ),
			marker: () => ( {
				addTo: () => ( {
					bindPopup: ( popup, options ) => {
						mockPopups.push( popup );
						mockPopupOptions.push( options );
					},
				} ),
			} ),
		},
	};
} );

jest.mock( 'leaflet-gesture-handling', () => ( {
	__esModule: true,
	GestureHandling: function GestureHandling() {},
} ) );

jest.mock( '@src/helpers/google-maps-api', () => ( {
	loadGoogleMapsApi: jest.fn(),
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
import { loadGoogleMapsApi } from '@src/helpers/google-maps-api';
import '@src/blocks/map/view';

const markers = [
	{
		latitude: 52.5,
		longitude: 13.4,
		label: 'One',
		events: [
			{ title: 'One', url: 'https://example.test/one' },
			{ title: '<b>Two</b>', url: 'https://example.test/two' },
		],
	},
	{
		latitude: 48.8,
		longitude: 2.3,
		label: 'Three',
		events: [ { title: 'Three', url: 'https://example.test/three' } ],
	},
];

async function init( context ) {
	document.body.innerHTML = '<div id="map" hidden></div>';
	const ref = document.getElementById( 'map' );

	getElement.mockReturnValue( { ref } );
	getContext.mockReturnValue( { markers, mapZoomLevel: 16, ...context } );
	cleanup = stores[ 'gatherpress/map' ].callbacks.init();

	for ( let i = 0; 10 > i; i++ ) {
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
	}

	return ref;
}

describe( 'map of a Query Loop\'s posts', () => {
	beforeEach( () => {
		jest.clearAllMocks();
		mockPopups.length = 0;
		mockPopupOptions.length = 0;
	} );

	it( 'shows the map, fits every marker and links each event', async () => {
		const ref = await init( { mapPlatform: 'osm' } );

		expect( ref.hidden ).toBe( false );
		expect( mockMap.fitBounds ).toHaveBeenCalledWith(
			[
				[ 52.5, 13.4 ],
				[ 48.8, 2.3 ],
			],
			{ padding: [ 30, 30 ], maxZoom: 16 },
		);
		expect( mockPopups[ 0 ].querySelectorAll( 'a' ) ).toHaveLength( 2 );
		expect( mockPopups[ 0 ].querySelector( 'b' ) ).toBeNull();
	} );

	it( 'names the date of each occurrence, and scrolls a long list', async () => {
		const occurrences = [ 'January 4, 2027 7:00 pm', 'January 11, 2027 7:00 pm' ].map( ( date ) => ( {
			title: 'Book club',
			url: 'https://example.test/book-club',
			label: `Book club – ${ date }`,
		} ) );

		await init( { mapPlatform: 'osm', markers: [ { ...markers[ 1 ], events: occurrences }, markers[ 0 ] ] } );

		const texts = ( popup ) => [ ...popup.querySelectorAll( 'a' ) ].map( ( link ) => link.textContent );

		expect( texts( mockPopups[ 0 ] ) ).toEqual( [
			'Book club – January 4, 2027 7:00 pm',
			'Book club – January 11, 2027 7:00 pm',
		] );
		expect( texts( mockPopups[ 1 ] ) ).toEqual( [ 'One', '<b>Two</b>' ] );
		expect( mockPopupOptions ).toEqual( [ { maxHeight: 200 }, { maxHeight: 200 } ] );
	} );

	it( 'centers a single marker', async () => {
		await init( { mapPlatform: 'osm', markers: [ markers[ 1 ] ] } );

		expect( mockMap.setView ).toHaveBeenCalledWith( [ 48.8, 2.3 ], 16 );
	} );

	it( 'uses Leaflet when Google has no API key', async () => {
		await init( { mapPlatform: 'google', googleMapsApiKey: '' } );

		expect( mockPopups ).toHaveLength( 2 );
		expect( document.querySelector( 'iframe' ) ).toBeNull();
	} );

	it( 'hides the box again when Leaflet fails', async () => {
		mockMap.fitBounds.mockImplementationOnce( () => {
			throw new Error( 'Leaflet failed.' );
		} );

		const ref = await init( { mapPlatform: 'osm' } );

		expect( ref.hidden ).toBe( true );
		expect( mockMap.remove ).toHaveBeenCalled();
	} );

	it( 'takes the Leaflet map down when the wrapper is removed', async () => {
		const ref = await init( { mapPlatform: 'osm' } );

		expect( mockMap.remove ).not.toHaveBeenCalled();

		cleanup();

		expect( mockMap.remove ).toHaveBeenCalledTimes( 1 );
		expect( ref.dataset.gatherpressMapMounted ).toBeUndefined();
	} );

	it( 'cancels the pending frame and stops watching the size when taken down', async () => {
		controlFrames();
		controlObservers();

		const ref = await init( { mapPlatform: 'osm' } );

		expect( frames.size ).toBe( 1 );
		expect( observers ).toHaveLength( 1 );
		expect( observers[ 0 ].observe ).toHaveBeenCalled();
		// Shown with both class names until 0.39.0, hidden until tiles fail.
		expect( ref.querySelector( '.gatherpress-map__tile-error.gatherpress-venue-map__tile-error' ) ).not.toBeNull();

		cleanup();

		expect( observers[ 0 ].disconnect ).toHaveBeenCalled();

		// Any frame still queued runs now: the cancelled one is gone.
		frames.forEach( ( callback ) => callback() );

		expect( mockMap.invalidateSize ).not.toHaveBeenCalled();
	} );

	it( 'mounts nothing once removed before Leaflet loads', async () => {
		document.body.innerHTML = '<div id="map" hidden></div>';
		const ref = document.getElementById( 'map' );

		getElement.mockReturnValue( { ref } );
		getContext.mockReturnValue( { markers, mapZoomLevel: 16, mapPlatform: 'osm' } );
		stores[ 'gatherpress/map' ].callbacks.init()();

		for ( let i = 0; 10 > i; i++ ) {
			await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
		}

		expect( mockPopups ).toHaveLength( 0 );
	} );

	it( 'mounts no Google map, nor its fallback, once removed mid-load', async () => {
		const Map = jest.fn();
		let resolve;
		let reject;

		loadGoogleMapsApi.mockReturnValueOnce( new Promise( ( yes ) => ( resolve = yes ) ) );
		await init( { mapPlatform: 'google', googleMapsApiKey: 'test-key' } );
		cleanup();
		resolve( { Map } );

		for ( let i = 0; 10 > i; i++ ) {
			await new Promise( ( done ) => setTimeout( done, 0 ) );
		}

		expect( Map ).not.toHaveBeenCalled();

		loadGoogleMapsApi.mockReturnValueOnce( new Promise( ( yes, no ) => ( reject = no ) ) );
		await init( { mapPlatform: 'google', googleMapsApiKey: 'test-key' } );
		cleanup();
		reject( new Error( 'Blocked.' ) );

		for ( let i = 0; 10 > i; i++ ) {
			await new Promise( ( done ) => setTimeout( done, 0 ) );
		}

		expect( Map ).not.toHaveBeenCalled();
		expect( mockPopups ).toHaveLength( 0 );
	} );

	it( 'uses Leaflet when the Google Maps API fails to load', async () => {
		loadGoogleMapsApi.mockRejectedValue( new Error( 'Blocked.' ) );

		await init( { mapPlatform: 'google', googleMapsApiKey: 'test-key' } );

		expect( mockPopups ).toHaveLength( 2 );
		expect( document.querySelector( 'iframe' ) ).toBeNull();

		cleanup();

		expect( mockMap.remove ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'puts every marker on a Google map', async () => {
		const maps = {
			event: { addListenerOnce: ( map, name, cap ) => cap() },
			Map: jest.fn( function Map() {
				this.fitBounds = jest.fn();
				this.getZoom = () => 20;
				this.setZoom = jest.fn();
			} ),
			Marker: jest.fn( function Marker() {
				this.setMap = jest.fn();
				this.addListener = jest.fn( ( name, open ) => open() );
			} ),
			LatLngBounds: jest.fn( function LatLngBounds() {
				this.extend = jest.fn();
			} ),
			InfoWindow: jest.fn( function InfoWindow() {
				this.open = jest.fn();
			} ),
		};
		loadGoogleMapsApi.mockResolvedValue( maps );

		await init( { mapPlatform: 'google', googleMapsApiKey: 'test-key' } );

		expect( maps.Marker ).toHaveBeenCalledTimes( 2 );
		expect( maps.InfoWindow ).toHaveBeenCalledTimes( 2 );
		expect( maps.Map.mock.instances[ 0 ].fitBounds ).toHaveBeenCalled();
		expect( maps.Map.mock.instances[ 0 ].setZoom ).toHaveBeenCalledWith( 16 );
	} );

	it( 'centers one marker on a Google map, and keeps a zoom within the cap', async () => {
		const maps = {
			event: { addListenerOnce: ( map, name, cap ) => cap() },
			Map: jest.fn( function Map() {
				this.fitBounds = jest.fn();
				this.getZoom = () => 12;
				this.setZoom = jest.fn();
			} ),
			Marker: jest.fn( function Marker() {
				this.setMap = jest.fn();
				this.addListener = jest.fn();
			} ),
			LatLngBounds: jest.fn( function LatLngBounds() {
				this.extend = jest.fn();
			} ),
			InfoWindow: jest.fn(),
		};
		loadGoogleMapsApi.mockResolvedValue( maps );

		await init( {
			mapPlatform: 'google',
			googleMapsApiKey: 'test-key',
			markers: [ markers[ 1 ] ],
		} );

		expect( maps.Map ).toHaveBeenCalledWith( expect.anything(), expect.objectContaining( {
			center: { lat: 48.8, lng: 2.3 },
			zoom: 16,
		} ) );
		expect( maps.LatLngBounds ).not.toHaveBeenCalled();
		expect( maps.Map.mock.instances[ 0 ].fitBounds ).not.toHaveBeenCalled();

		// Two markers fit in view at a zoom already within the cap stay there.
		await init( { mapPlatform: 'google', googleMapsApiKey: 'test-key' } );

		expect( maps.Map.mock.instances[ 1 ].fitBounds ).toHaveBeenCalled();
		expect( maps.Map.mock.instances[ 1 ].setZoom ).not.toHaveBeenCalled();
	} );
} );

describe( 'map mount details', () => {
	beforeEach( () => {
		jest.clearAllMocks();
		mockPopups.length = 0;
	} );

	it( 'names the map region, and shows the tile error only until a tile loads', async () => {
		const ref = await init( {
			mapPlatform: 'osm',
			i18n: { mapLabel: 'Map of the listed posts', tileError: 'Tiles failed.' },
		} );
		const region = ref.querySelector( '[role="region"]' );
		const error = ref.querySelector( '.gatherpress-map__tile-error' );

		expect( region.getAttribute( 'aria-label' ) ).toBe( 'Map of the listed posts' );

		mockTileHandlers.tileerror();

		expect( error.style.display ).toBe( 'flex' );

		mockTileHandlers.tileload();

		expect( error.style.display ).toBe( 'none' );

		// A stray error once tiles have loaded leaves the map shown.
		mockTileHandlers.tileerror();

		expect( error.style.display ).toBe( 'none' );
	} );

	it( 'fits the map again when its box changes, and stops once it is gone', async () => {
		controlObservers();

		const ref = await init( { mapPlatform: 'osm' } );
		const fits = () => mockMap.fitBounds.mock.calls.length;
		const before = fits();

		observers[ 0 ].callback();

		expect( mockMap.invalidateSize ).toHaveBeenCalled();
		expect( fits() ).toBe( before + 1 );

		ref.replaceChildren();
		observers[ 0 ].callback();

		expect( observers[ 0 ].disconnect ).toHaveBeenCalled();
		expect( fits() ).toBe( before + 1 );
	} );

	it( 'embeds the keyless Google map for one venue', async () => {
		const ref = await init( {
			mapPlatform: 'google',
			googleMapsApiKey: '',
			markers: undefined,
			latitude: '52.5',
			longitude: '13.4',
			address: '1 Main Street',
		} );
		const iframe = ref.querySelector( 'iframe' );

		expect( iframe.title ).toBe( '1 Main Street' );
		expect( iframe.src ).toContain( '52.5' );
		expect( iframe.style.border ).toBe( '0px' );
	} );

	it( 'embeds the keyless Google map for a venue without an address or a zoom', async () => {
		const ref = await init( {
			mapPlatform: 'google',
			googleMapsApiKey: '',
			markers: undefined,
			latitude: '52.5',
			longitude: '13.4',
			address: '',
			mapZoomLevel: undefined,
		} );
		const iframe = ref.querySelector( 'iframe' );

		expect( iframe.title ).toBe( '' );
		expect( new URL( iframe.src ).searchParams.get( 'z' ) ).toBe( '10' );
	} );

	it.each( [ '1 Main Street', '' ] )( 'marks one venue with the address "%s" on a Google map, without a popup', async ( address ) => {
		const maps = {
			Map: jest.fn(),
			Marker: jest.fn( function Marker() {
				this.setMap = jest.fn();
			} ),
			InfoWindow: jest.fn(),
		};
		loadGoogleMapsApi.mockResolvedValue( maps );

		await init( {
			mapPlatform: 'google',
			googleMapsApiKey: 'test-key',
			markers: undefined,
			latitude: '52.5',
			longitude: '13.4',
			address,
		} );

		expect( maps.Marker ).toHaveBeenCalledWith( { position: { lat: 52.5, lng: 13.4 }, title: address } );
		expect( maps.InfoWindow ).not.toHaveBeenCalled();
	} );

	it( 'mounts nothing for a venue without valid coordinates', async () => {
		const ref = await init( { mapPlatform: 'osm', markers: undefined, latitude: '', longitude: '' } );

		expect( ref.querySelector( 'iframe' ) ).toBeNull();
	} );

	it( 'mounts nothing without a place to map', async () => {
		const ref = await init( { mapPlatform: 'osm', markers: [] } );

		expect( ref.dataset.gatherpressMapMounted ).toBeUndefined();
		expect( ref.hidden ).toBe( true );
	} );

	it( 'keeps a venue map\'s static image when Leaflet fails, and hides an empty box', async () => {
		mockMap.setView.mockImplementationOnce( () => {
			throw new Error( 'Leaflet failed.' );
		} );

		document.body.innerHTML =
			'<div id="map"><img class="gatherpress-map__image" alt="" /></div>';
		const ref = document.getElementById( 'map' );

		getElement.mockReturnValue( { ref } );
		getContext.mockReturnValue( { latitude: '52.5', longitude: '13.4', mapZoomLevel: 16, mapPlatform: 'osm' } );
		stores[ 'gatherpress/map' ].callbacks.init();

		for ( let i = 0; 10 > i; i++ ) {
			await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
		}

		// The image went when the map started, so the box has nothing left to show.
		expect( ref.querySelector( '.gatherpress-map__image' ) ).toBeNull();
		expect( ref.hidden ).toBe( true );
	} );

	it( 'keeps showing a venue map\'s static image when Leaflet doesn\'t load', async () => {
		jest.resetModules();
		jest.doMock( '@src/helpers/leaflet', () => ( {
			loadLeaflet: () => Promise.reject( new Error( 'Offline.' ) ),
		} ) );

		const { mountMap } = require( '@src/blocks/map/mount' );

		document.body.innerHTML =
			'<div id="map"><img class="gatherpress-map__image" alt="" /></div>';
		const ref = document.getElementById( 'map' );

		mountMap( ref, { latitude: '52.5', longitude: '13.4', mapPlatform: 'osm' } );

		for ( let i = 0; 10 > i; i++ ) {
			await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
		}

		expect( ref.querySelector( '.gatherpress-map__image' ) ).not.toBeNull();
		expect( ref.hidden ).toBe( false );

		// The same for the "being prepared" placeholder.
		document.body.innerHTML =
			'<div id="map"><div class="gatherpress-map__placeholder">Soon.</div></div>';
		const prepared = document.getElementById( 'map' );

		mountMap( prepared, { latitude: '52.5', longitude: '13.4', mapPlatform: 'osm' } );

		for ( let i = 0; 10 > i; i++ ) {
			await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
		}

		expect( prepared.querySelector( '.gatherpress-map__placeholder' ) ).not.toBeNull();
		expect( prepared.hidden ).toBe( false );

		jest.dontMock( '@src/helpers/leaflet' );
	} );
} );
