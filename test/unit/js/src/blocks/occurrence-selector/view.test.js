/**
 * External dependencies
 */
import { afterEach, beforeEach, describe, expect, it, jest } from '@jest/globals';

jest.mock(
	'@wordpress/interactivity',
	() => ( {
		store: jest.fn(),
		getContext: jest.fn(),
		getElement: jest.fn(),
	} ),
	{ virtual: true },
);

/**
 * WordPress dependencies
 */
import { getContext, getElement, store } from '@wordpress/interactivity';

/**
 * Internal dependencies
 */
import '@src/blocks/occurrence-selector/view';

const { actions, callbacks } = store.mock.calls[ 0 ][ 1 ];
const box = ( left, width ) => () => ( { left, width } );
const define = ( element, values ) =>
	Object.entries( values ).forEach( ( [ name, value ] ) =>
		Object.defineProperty( element, name, { value, configurable: true, writable: true } ),
	);

describe( 'Occurrence Selector view', () => {
	const originalObserver = window.ResizeObserver;
	const originalMatchMedia = window.matchMedia;
	const disconnect = jest.fn();
	let context;
	let list;
	let nav;
	let resize;
	let observed;

	beforeEach( () => {
		document.body.innerHTML = `
			<nav class="wp-block-gatherpress-occurrence-selector">
				<button></button>
				<div class="gatherpress--is-scrollable"><p>1</p><p class="gatherpress--is-active">2</p></div>
			</nav>
			<p id="outside">Outside</p>
		`;
		nav = document.querySelector( 'nav' );
		list = document.querySelector( '.gatherpress--is-scrollable' );
		context = {};
		observed = [];
		define( list, { scrollWidth: 1000, clientWidth: 200, scrollLeft: 0, scrollBy: jest.fn() } );
		list.getBoundingClientRect = box( 0, 200 );
		list.querySelector( '.gatherpress--is-active' ).getBoundingClientRect = box( 400, 100 );
		getElement.mockReturnValue( { ref: nav } );
		getContext.mockReturnValue( context );
		disconnect.mockClear();
		window.matchMedia = jest.fn( () => ( { matches: false } ) );
		window.ResizeObserver = class {
			constructor( callback ) {
				resize = callback;
			}

			observe( element ) {
				observed.push( element );
				resize();
			}

			disconnect() {
				disconnect();
			}
		};
	} );

	afterEach( () => {
		window.ResizeObserver = originalObserver;
		window.matchMedia = originalMatchMedia;
	} );

	it( 'opens centered on the active occurrence, with both buttons on', () => {
		callbacks.initOccurrenceSelector();

		expect( list.scrollLeft ).toBe( 350 );
		expect( context ).toEqual( { isScrollable: true, canScrollPrevious: true, canScrollNext: true } );
	} );

	it( 'follows the scroll position to each end, in either direction', () => {
		const stop = callbacks.initOccurrenceSelector();

		list.scrollLeft = 0;
		list.dispatchEvent( new window.Event( 'scroll' ) );
		expect( context ).toEqual( { isScrollable: true, canScrollPrevious: false, canScrollNext: true } );

		// Right to left, the far end is negative.
		list.scrollLeft = -800;
		list.dispatchEvent( new window.Event( 'scroll' ) );
		expect( context ).toEqual( { isScrollable: true, canScrollPrevious: true, canScrollNext: false } );

		stop();
		list.scrollLeft = 0;
		list.dispatchEvent( new window.Event( 'scroll' ) );
		expect( context.canScrollPrevious ).toBe( true );
		expect( disconnect ).toHaveBeenCalled();
	} );

	it( 'centers again only when the width changes', () => {
		callbacks.initOccurrenceSelector();
		list.scrollLeft = 10;
		resize();
		expect( list.scrollLeft ).toBe( 10 );

		list.clientWidth = 180;
		resize();
		expect( list.scrollLeft ).toBe( 360 );
	} );

	it( 'updates the buttons, but not the scroll position, when an occurrence widens', () => {
		list.scrollWidth = 200;
		callbacks.initOccurrenceSelector();
		expect( observed ).toEqual( [ list, ...list.children ] );
		expect( context.isScrollable ).toBe( false );

		list.scrollLeft = 10;
		list.scrollWidth = 260;
		resize();
		expect( context.isScrollable ).toBe( true );
		expect( list.scrollLeft ).toBe( 10 );
	} );

	it.each( [
		[ 'ltr', 400 ],
		[ 'rtl', 500 ],
	] )( 'lines up an occurrence wider than the list with its start, %s', ( direction, expected ) => {
		list.style.direction = direction;
		list.querySelector( '.gatherpress--is-active' ).getBoundingClientRect = box( 400, 300 );
		callbacks.initOccurrenceSelector();

		expect( list.scrollLeft ).toBe( expected );
	} );

	it( 'needs no buttons when the occurrences fit, and no active occurrence', () => {
		list.querySelector( '.gatherpress--is-active' ).className = '';
		list.scrollWidth = 200;
		callbacks.initOccurrenceSelector();

		expect( list.scrollLeft ).toBe( 0 );
		expect( context ).toEqual( { isScrollable: false, canScrollPrevious: false, canScrollNext: false } );
	} );

	it( 'scrolls most of the visible width, mirrored right to left', () => {
		getElement.mockReturnValue( { ref: nav.querySelector( 'button' ) } );

		actions.scrollOccurrencesNext();
		expect( list.scrollBy ).toHaveBeenLastCalledWith( { left: 160, behavior: 'smooth' } );

		actions.scrollOccurrencesPrevious();
		expect( list.scrollBy ).toHaveBeenLastCalledWith( { left: -160, behavior: 'smooth' } );

		list.style.direction = 'rtl';
		window.matchMedia.mockReturnValue( { matches: true } );
		actions.scrollOccurrencesNext();
		expect( list.scrollBy ).toHaveBeenLastCalledWith( { left: -160, behavior: 'auto' } );
	} );

	it( 'does nothing in a layout that does not scroll', () => {
		list.className = 'wp-block-group';

		expect( callbacks.initOccurrenceSelector() ).toBeUndefined();
		expect( context ).toEqual( {} );
	} );

	it( 'does nothing outside an Occurrence Selector', () => {
		getElement.mockReturnValue( { ref: document.querySelector( '#outside' ) } );

		expect( callbacks.initOccurrenceSelector() ).toBeUndefined();
		expect( () => actions.scrollOccurrencesNext() ).not.toThrow();
		expect( list.scrollBy ).not.toHaveBeenCalled();
	} );
} );
