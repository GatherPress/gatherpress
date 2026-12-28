/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';

jest.mock(
	'@wordpress/interactivity',
	() => {
		const stores = {};

		return {
			store: ( name, config ) => ( stores[ name ] ??= config ),
			getElement: jest.fn(),
			getContext: jest.fn(),
		};
	},
	{ virtual: true },
);

/**
 * WordPress dependencies
 */
import { getContext, getElement, store } from '@wordpress/interactivity';

/**
 * Internal dependencies
 */
import '@src/blocks/calendar/view';

const { state, actions, callbacks } = store( 'gatherpress/calendar' );

/**
 * A calendar in a Query Loop, as the server renders it.
 *
 * @param {Object}  options
 * @param {string}  options.region  The Query Loop's router region.
 * @param {boolean} options.heading Whether it has a month heading.
 * @param {boolean} options.table   Whether it has a calendar table.
 *
 * @return {string} The markup.
 */
const calendar = ( { region = 'query-0', heading = true, table = true } = {} ) => `
	<div data-wp-router-region="${ region }">
		${ heading ? '<h2 class="gatherpress-calendar__heading">December 2026</h2>' : '' }
		<div class="wp-block-gatherpress-calendar">${ table ? '<table></table>' : '' }</div>
		<nav class="wp-block-query-pagination"><a href="?month=2027-01">Next Month</a></nav>
	</div>`;

/**
 * Click a pagination link, as the document's click listener of each calendar hears it.
 *
 * @param {Element} link      The link.
 * @param {Element} wrapper   The calendar that listens.
 * @param {boolean} navigates Whether core/query navigates on the client.
 */
const clickPagination = ( link, wrapper, navigates = true ) => {
	getElement.mockReturnValue( { ref: wrapper } );
	actions.rememberPagination( { target: link, defaultPrevented: navigates } );
};

/**
 * Mount a calendar, as the router does with the new month.
 *
 * @param {Element} wrapper The calendar.
 */
const mount = ( wrapper ) => {
	getElement.mockReturnValue( { ref: wrapper } );
	callbacks.focusAfterNavigation();
};

const wrapperIn = ( region = 'query-0' ) =>
	document.querySelector( `[data-wp-router-region="${ region }"] .wp-block-gatherpress-calendar` );

describe( 'highlighting every day of an event', () => {
	const inModal = () => {
		document.body.innerHTML = '<div class="wp-block-gatherpress-modal"><a href="#">Details</a></div>';
		return document.querySelector( 'a' );
	};

	beforeEach( () => {
		document.body.innerHTML = '';
		state.hoveredEventId = null;
		state.focusedEventId = null;
		getContext.mockReturnValue( { eventId: 5 } );
	} );

	it.each( [
		[ 'hoverEvent', 'unhoverEvent', 'isEventHovered' ],
		[ 'focusEvent', 'unfocusEvent', 'isEventFocused' ],
	] )( 'marks an event with %s, until %s', ( start, stop, isMarked ) => {
		expect( callbacks[ isMarked ]() ).toBe( false );

		actions[ start ]( { target: document.body } );

		expect( callbacks[ isMarked ]() ).toBe( true );

		getContext.mockReturnValue( { eventId: 6 } );
		expect( callbacks[ isMarked ]() ).toBe( false );

		getContext.mockReturnValue( { eventId: 5 } );
		actions[ stop ]();
		expect( callbacks[ isMarked ]() ).toBe( false );
	} );

	it.each( [
		[ 'hoverEvent', 'hoveredEventId' ],
		[ 'focusEvent', 'focusedEventId' ],
	] )( 'marks nothing with %s in a modal, behind an open one, or without an event', ( start, id ) => {
		actions[ start ]( { target: inModal() } );
		expect( state[ id ] ).toBeNull();

		document.body.innerHTML = '<div class="wp-block-gatherpress-modal gatherpress--is-visible"></div>';
		actions[ start ]( { target: document.body } );
		expect( state[ id ] ).toBeNull();

		document.body.innerHTML = '';
		getContext.mockReturnValue( {} );
		actions[ start ]( {} );
		expect( state[ id ] ).toBeNull();
	} );

	it( 'keeps the mark while the pointer moves into the event\'s modal', () => {
		actions.hoverEvent( { target: document.body } );
		actions.unhoverEvent( { relatedTarget: inModal() } );

		expect( state.hoveredEventId ).toBe( 5 );
	} );
} );

describe( 'focus after changing the month', () => {
	beforeEach( () => {
		// Forgets a click an earlier test left.
		window.dispatchEvent( new Event( 'popstate' ) );
		document.body.innerHTML = calendar();
	} );

	const link = () => document.querySelector( '.wp-block-query-pagination a' );
	const heading = () => document.querySelector( '.gatherpress-calendar__heading' );

	it( 'moves to the month heading, once', () => {
		clickPagination( link(), wrapperIn() );
		mount( wrapperIn() );

		expect( document.activeElement ).toBe( heading() );
		expect( heading().getAttribute( 'tabindex' ) ).toBe( '-1' );

		heading().blur();
		mount( wrapperIn() );

		expect( document.activeElement ).toBe( document.body );
	} );

	it( 'keeps a tabindex the heading already has', () => {
		heading().setAttribute( 'tabindex', '0' );
		clickPagination( link(), wrapperIn() );
		mount( wrapperIn() );

		expect( heading().getAttribute( 'tabindex' ) ).toBe( '0' );
	} );

	it( 'moves to the calendar table without a heading, and nowhere without either', () => {
		document.body.innerHTML = calendar( { heading: false } );
		clickPagination( link(), wrapperIn() );
		mount( wrapperIn() );

		expect( document.activeElement ).toBe( document.querySelector( 'table' ) );

		document.body.innerHTML = calendar( { heading: false, table: false } );
		clickPagination( link(), wrapperIn() );
		mount( wrapperIn() );

		expect( document.activeElement ).toBe( document.body );
	} );

	it( 'stays put on page load, for a link that opens elsewhere, and for a click on something else', () => {
		mount( wrapperIn() );
		expect( document.activeElement ).toBe( document.body );

		clickPagination( link(), wrapperIn(), false );
		mount( wrapperIn() );
		expect( document.activeElement ).toBe( document.body );

		clickPagination( heading(), wrapperIn() );
		mount( wrapperIn() );
		expect( document.activeElement ).toBe( document.body );
	} );

	it( 'stays put after the browser\'s Back button replaces the click', () => {
		clickPagination( link(), wrapperIn() );
		window.dispatchEvent( new Event( 'popstate' ) );
		mount( wrapperIn() );

		expect( document.activeElement ).toBe( document.body );
	} );

	it( 'follows only the pagination of its own Query Loop', () => {
		document.body.innerHTML = calendar() + calendar( { region: 'query-1' } );

		clickPagination( link(), wrapperIn( 'query-1' ) );
		mount( wrapperIn( 'query-1' ) );
		expect( document.activeElement ).toBe( document.body );

		clickPagination( link(), wrapperIn() );
		mount( wrapperIn( 'query-1' ) );
		expect( document.activeElement ).toBe( document.body );
	} );

	it( 'does nothing outside a Query Loop', () => {
		document.body.innerHTML =
			'<div class="wp-block-gatherpress-calendar"></div><nav class="wp-block-query-pagination"><a href="#">Next</a></nav>';
		const wrapper = document.querySelector( '.wp-block-gatherpress-calendar' );

		clickPagination( link(), wrapper );
		mount( wrapper );

		expect( document.activeElement ).toBe( document.body );
	} );

	it( 'does not take focus from something outside the calendar', () => {
		document.body.insertAdjacentHTML( 'beforeend', '<input>' );
		clickPagination( link(), wrapperIn() );
		document.querySelector( 'input' ).focus();
		mount( wrapperIn() );

		expect( document.activeElement ).toBe( document.querySelector( 'input' ) );
	} );
} );
