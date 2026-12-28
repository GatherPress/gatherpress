/**
 * WordPress dependencies
 */
import { store, getContext, getElement } from '@wordpress/interactivity';

/**
 * How much of the visible list a button scrolls by, so an occurrence cut off at the edge shows whole next.
 *
 * @since TBD
 *
 * @type {number}
 */
const SCROLL_SHARE = 0.8;

/**
 * Finds the Scrollable Group in an Occurrence Selector block. Other layouts have nothing to scroll.
 *
 * @since TBD
 *
 * @param {HTMLElement} element The block, or an element in it.
 *
 * @return {HTMLElement|null} The Group, called the list below.
 */
const getList = ( element ) =>
	element
		.closest( '.wp-block-gatherpress-occurrence-selector' )
		?.querySelector( '.gatherpress--is-scrollable' ) ?? null;

/**
 * Notes whether the occurrences overflow the list, and whether there are more on each side.
 *
 * @since TBD
 *
 * @param {HTMLElement} list    The list.
 * @param {Object}      context The block's context.
 *
 * @return {void}
 */
function updateControls( list, context ) {
	const room = list.scrollWidth - list.clientWidth;
	// Right to left, the position runs from 0 down.
	const position = Math.abs( list.scrollLeft );

	// A pixel of leeway, as zoomed pages scroll by fractions.
	context.isScrollable = 1 < room;
	context.canScrollPrevious = 1 < position;
	context.canScrollNext = 1 < room - position;
}

/**
 * Which way later occurrences are: 1 for right, or -1 for left in a right-to-left language.
 *
 * @since TBD
 *
 * @param {HTMLElement} list The list.
 *
 * @return {number} The sign of a scroll distance toward them.
 */
const getSign = ( list ) => ( 'rtl' === window.getComputedStyle( list ).direction ? -1 : 1 );

/**
 * Scrolls the list, and only the list, to center the occurrence being viewed.
 *
 * One wider than the list, as on a phone, lines up with the start instead, so its beginning shows.
 *
 * @since TBD
 *
 * @param {HTMLElement} list The list.
 *
 * @return {void}
 */
function showActiveOccurrence( list ) {
	const active = list.querySelector( '.gatherpress--is-active' );

	if ( ! active ) {
		return;
	}

	const listBox = list.getBoundingClientRect();
	const activeBox = active.getBoundingClientRect();

	const centered = activeBox.left + ( activeBox.width / 2 ) - listBox.left - ( listBox.width / 2 );
	const overflow = Math.max( 0, activeBox.width - listBox.width ) / 2;

	list.scrollLeft += centered - ( overflow * getSign( list ) );
}

/**
 * Scrolls the list of the clicked button's block.
 *
 * @since TBD
 *
 * @param {number} direction 1 for later occurrences, -1 for earlier ones.
 *
 * @return {void}
 */
function scrollOccurrences( direction ) {
	const list = getList( getElement().ref );

	if ( ! list ) {
		return;
	}

	const reducesMotion = window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;

	list.scrollBy( {
		left: direction * getSign( list ) * list.clientWidth * SCROLL_SHARE,
		behavior: reducesMotion ? 'auto' : 'smooth',
	} );
}

store( 'gatherpress', {
	actions: {
		scrollOccurrencesPrevious() {
			scrollOccurrences( -1 );
		},
		scrollOccurrencesNext() {
			scrollOccurrences( 1 );
		},
	},
	callbacks: {
		/**
		 * Opens the list at the occurrence being viewed, and keeps the buttons in step with it.
		 *
		 * @since TBD
		 *
		 * @return {Function|undefined} Stops watching the list.
		 */
		initOccurrenceSelector() {
			const list = getList( getElement().ref );

			if ( ! list ) {
				return undefined;
			}

			const context = getContext();
			let width = null;
			const update = () => updateControls( list, context );
			// Runs once at the start too, and again when the buttons show and narrow the list.
			const observer = new window.ResizeObserver( () => {
				if ( width !== list.clientWidth ) {
					width = list.clientWidth;
					showActiveOccurrence( list );
				}

				update();
			} );

			// The occurrences too: one can widen, such as when a font loads, without the list changing size.
			[ list, ...list.children ].forEach( ( element ) => observer.observe( element ) );
			list.addEventListener( 'scroll', update, { passive: true } );

			return () => {
				observer.disconnect();
				list.removeEventListener( 'scroll', update );
			};
		},
	},
} );
