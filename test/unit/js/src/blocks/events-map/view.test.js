/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';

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

const mockMarker = jest.fn();
const mockBindPopup = jest.fn();
const mockMap = {
	remove: jest.fn(),
	setView: jest.fn(),
	fitBounds: jest.fn(),
	invalidateSize: jest.fn(),
};

jest.mock( 'leaflet', () => {
	function DefaultIcon() {}

	return {
		__esModule: true,
		default: {
			Map: { addInitHook: jest.fn() },
			Icon: { Default: DefaultIcon },
			map: jest.fn( () => mockMap ),
			tileLayer: jest.fn( () => ( { addTo: jest.fn() } ) ),
			marker: ( latLng, options ) => {
				mockMarker( latLng, options );
				return {
					addTo: () => ( { bindPopup: mockBindPopup } ),
				};
			},
		},
	};
} );

jest.mock( 'leaflet-gesture-handling', () => ( {
	__esModule: true,
	GestureHandling: function GestureHandling() {},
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

const mockLeaflet = () => require( 'leaflet' ).default;
const wait = () => new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

/**
 * Runs init for the given context and waits for the map to mount.
 *
 * @param {Object} context Block context.
 * @param {string} html    Wrapper markup.
 *
 * @return {Promise<HTMLElement>} The wrapper.
 */
async function mount( context, html = '<ol></ol>' ) {
	document.body.innerHTML = `<div class="wrap">${ html }</div>`;
	const ref = document.querySelector( '.wrap' );

	getElement.mockReturnValue( { ref } );
	getContext.mockReturnValue( { height: 400, ...context } );
	stores[ 'gatherpress/events-map' ].callbacks.init();

	for ( let i = 0; 10 > i; i++ ) {
		await wait();
	}

	return ref;
}

describe( 'events-map view', () => {
	beforeEach( () => {
		jest.clearAllMocks();
	} );

	it( 'adds a map with a marker per event and fits the bounds', async () => {
		const ref = await mount( {
			markers: [
				{
					title: 'A',
					url: 'https://a.test',
					latitude: 1,
					longitude: 2,
				},
				{
					title: 'B',
					url: 'https://b.test',
					latitude: 3,
					longitude: 4,
				},
			],
		} );

		const mapEl = ref.querySelector( '.gatherpress-events-map__map' );

		expect( mapEl ).not.toBeNull();
		expect( mapEl.style.height ).toBe( '400px' );
		expect( mapEl.getAttribute( 'aria-label' ) ).toBe( '' );
		expect( mockMarker ).toHaveBeenCalledTimes( 2 );
		expect( mockMap.fitBounds ).toHaveBeenCalledWith(
			[
				[ 1, 2 ],
				[ 3, 4 ],
			],
			{ padding: [ 30, 30 ] },
		);
		expect( mockBindPopup.mock.calls[ 0 ][ 0 ].textContent ).toBe( 'A' );
	} );

	it( 'centers on a single event', async () => {
		await mount( {
			i18n: { mapLabel: 'Map of upcoming events' },
			markers: [
				{
					title: 'A',
					url: 'https://a.test',
					latitude: 1,
					longitude: 2,
				},
			],
		} );

		expect( mockMap.setView ).toHaveBeenCalledWith( [ 1, 2 ], 12 );
		await new Promise( ( resolve ) => requestAnimationFrame( resolve ) );
		expect( mockMap.invalidateSize ).toHaveBeenCalled();
		expect( mockMap.fitBounds ).not.toHaveBeenCalled();
	} );

	it( 'does not mount twice on the same wrapper', async () => {
		const context = {
			markers: [
				{
					title: 'A',
					url: 'https://a.test',
					latitude: 1,
					longitude: 2,
				},
			],
		};
		const ref = await mount( context );

		stores[ 'gatherpress/events-map' ].callbacks.init();
		await wait();

		expect(
			ref.querySelectorAll( '.gatherpress-events-map__map' ),
		).toHaveLength( 1 );
	} );

	it( 'uses the supplied settings instead of the fallbacks', async () => {
		await mount( {
			pluginUrl: 'https://site.test/plugin/',
			mapTileUrl: 'https://tiles.test/{z}/{x}/{y}.png',
			mapTileAttribution: 'Tiles by Test',
			i18n: {
				gestureTouch: 'touch',
				gestureScroll: 'scroll',
				gestureScrollMac: 'scrollMac',
				mapLabel: 'Map of upcoming events',
			},
			markers: [
				{ title: 'A', url: 'https://a.test', latitude: 1, longitude: 2 },
			],
		} );

		const L = mockLeaflet();

		expect( L.map.mock.calls[ 0 ][ 1 ] ).toEqual( {
			gestureHandling: true,
			gestureHandlingOptions: {
				duration: 1500,
				text: {
					touch: 'touch',
					scroll: 'scroll',
					scrollMac: 'scrollMac',
				},
			},
		} );
		expect( L.Icon.Default.imagePath ).toBe(
			'https://site.test/plugin/build/images/',
		);
		expect( L.tileLayer ).toHaveBeenCalledWith(
			'https://tiles.test/{z}/{x}/{y}.png',
			{ attribution: 'Tiles by Test' },
		);
		expect(
			document
				.querySelector( '.gatherpress-events-map__map' )
				.getAttribute( 'aria-label' ),
		).toBe( 'Map of upcoming events' );
	} );

	it( 'removes the map when the wrapper unmounts', async () => {
		document.body.innerHTML = '<div class="wrap"></div>';
		const ref = document.querySelector( '.wrap' );

		getElement.mockReturnValue( { ref } );
		getContext.mockReturnValue( {
			height: 400,
			markers: [
				{ title: 'A', url: 'https://a.test', latitude: 1, longitude: 2 },
			],
		} );
		const dispose = stores[ 'gatherpress/events-map' ].callbacks.init();

		for ( let i = 0; 10 > i; i++ ) {
			await wait();
		}
		dispose();

		expect( mockMap.remove ).toHaveBeenCalledTimes( 1 );
		expect( ref.querySelector( '.gatherpress-events-map__map' ) ).toBeNull();
		expect( ref.dataset.gatherpressMapMounted ).toBeUndefined();
	} );

	it( 'cancels a pending mount when cleaned up early', async () => {
		document.body.innerHTML = '<div class="wrap"></div>';
		const ref = document.querySelector( '.wrap' );

		getElement.mockReturnValue( { ref } );
		getContext.mockReturnValue( { height: 400, markers: [] } );
		stores[ 'gatherpress/events-map' ].callbacks.init()();

		for ( let i = 0; 10 > i; i++ ) {
			await wait();
		}

		expect( mockMap.remove ).not.toHaveBeenCalled();
		expect( mockMarker ).not.toHaveBeenCalled();
		expect( ref.querySelector( '.gatherpress-events-map__map' ) ).toBeNull();
	} );

	it( 'does nothing without an element', async () => {
		getElement.mockReturnValue( { ref: null } );
		stores[ 'gatherpress/events-map' ].callbacks.init();
		await wait();

		expect( mockMarker ).not.toHaveBeenCalled();
	} );

	it( 'skips mounting when the wrapper left the DOM', async () => {
		document.body.innerHTML = '<div class="wrap"></div>';
		const ref = document.querySelector( '.wrap' );

		getElement.mockReturnValue( { ref } );
		getContext.mockReturnValue( {
			height: 400,
			markers: [
				{
					title: 'A',
					url: 'https://a.test',
					latitude: 1,
					longitude: 2,
				},
			],
		} );
		stores[ 'gatherpress/events-map' ].callbacks.init();
		ref.remove();

		for ( let i = 0; 10 > i; i++ ) {
			await wait();
		}

		expect( mockMarker ).not.toHaveBeenCalled();
	} );
} );
