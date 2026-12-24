/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';

/**
 * Mock the Interactivity API with a namespace-merging store so every
 * module contributing to the `gatherpress` namespace shares one registry,
 * mirroring the real runtime.
 */
jest.mock(
	'@wordpress/interactivity',
	() => {
		const registries = {};

		return {
			store: ( name, config = {} ) => {
				if ( ! registries[ name ] ) {
					registries[ name ] = {
						state: {},
						actions: {},
						callbacks: {},
					};
				}

				const registry = registries[ name ];

				Object.assign( registry.state, config.state );
				Object.assign( registry.actions, config.actions );
				Object.assign( registry.callbacks, config.callbacks );

				return registry;
			},
			getElement: jest.fn(),
			getContext: jest.fn(),
		};
	},
	{ virtual: true },
);

/**
 * WordPress dependencies
 */
import { store, getElement, getContext } from '@wordpress/interactivity';

/**
 * Internal dependencies
 */
import {
	buildLinkText,
	removeTooltips,
} from '@src/blocks/online-event-link/view';
import { postKey } from '@src/helpers/interactivity';

/**
 * The link text the online-event block template saves.
 *
 * @type {string}
 */
const TOOLTIP_TEXT =
	'<span class="gatherpress-tooltip" data-gatherpress-tooltip="Link available for attendees only.">Online event</span>';

/**
 * The same text after the tooltip script ran on it in the browser.
 *
 * @type {string}
 */
const INITIALIZED_TOOLTIP_TEXT =
	'<span class="gatherpress-tooltip gatherpress-tooltip--is-active" data-gatherpress-tooltip="Link available for attendees only." data-gatherpress-tooltip-text-color="#fff" data-gatherpress-tooltip-bg-color="#000" tabindex="0">Online event<span class="screen-reader-text gatherpress--screen-reader-text gatherpress-tooltip-notice"> (Link available for attendees only.)</span></span>';

/**
 * Builds the online-event-link block wrapper.
 *
 * @param {string} inner The markup inside the wrapper.
 *
 * @return {HTMLElement} The wrapper element.
 */
function setupDom( inner ) {
	document.body.innerHTML = `<div class="gatherpress-online-event__link">${ inner }</div>`;

	return document.querySelector( '.gatherpress-online-event__link' );
}

describe( 'online-event-link removeTooltips', () => {
	it( 'removes the tooltip, its screen-reader note and its tab stop, and keeps the text', () => {
		const wrapper = setupDom( `<a href="#">${ INITIALIZED_TOOLTIP_TEXT }</a>` );
		const link = wrapper.querySelector( 'a' );

		removeTooltips( link );

		expect( link.textContent ).toBe( 'Online event' );
		expect( link.querySelector( '.gatherpress-tooltip' ) ).toBeNull();
		expect( link.querySelector( '[data-gatherpress-tooltip]' ) ).toBeNull();
		expect( link.querySelector( '[tabindex]' ) ).toBeNull();

		const span = link.querySelector( 'span' );

		expect( span.hasAttribute( 'class' ) ).toBe( false );
		expect( span.hasAttribute( 'data-gatherpress-tooltip-text-color' ) ).toBe( false );
		expect( span.hasAttribute( 'data-gatherpress-tooltip-bg-color' ) ).toBe( false );
	} );

	it( 'keeps the other classes of a tooltip element', () => {
		const wrapper = setupDom(
			'<a href="#"><span class="gatherpress-tooltip highlight" data-gatherpress-tooltip="Note">Online event</span></a>',
		);
		const link = wrapper.querySelector( 'a' );

		removeTooltips( link );

		expect( link.innerHTML ).toBe(
			'<span class="highlight">Online event</span>',
		);
	} );

	it( 'leaves text without a tooltip unchanged', () => {
		const wrapper = setupDom( '<a href="#"><strong>Join</strong> the call</a>' );
		const link = wrapper.querySelector( 'a' );

		removeTooltips( link );

		expect( link.innerHTML ).toBe( '<strong>Join</strong> the call' );
	} );
} );

describe( 'online-event-link buildLinkText', () => {
	/**
	 * Serializes what `buildLinkText()` returns.
	 *
	 * @since 0.37.1
	 *
	 * @param {string} html The saved link text.
	 *
	 * @return {string} The built link text as HTML.
	 */
	function built( html ) {
		const container = document.createElement( 'div' );
		container.append( buildLinkText( html ) );

		return container.innerHTML;
	}

	it( 'keeps the text and the tooltip of the saved link text', () => {
		expect( built( TOOLTIP_TEXT ) ).toBe( TOOLTIP_TEXT );
		expect( built( 'Online &amp; in person' ) ).toBe( 'Online &amp; in person' );
	} );

	it( 'keeps the tooltip settings and drops the screen-reader note and state', () => {
		expect( built( INITIALIZED_TOOLTIP_TEXT ) ).toBe(
			'<span class="gatherpress-tooltip" data-gatherpress-tooltip="Link available for attendees only." data-gatherpress-tooltip-text-color="#fff" data-gatherpress-tooltip-bg-color="#000" tabindex="0">Online event</span>',
		);
	} );

	it( 'keeps only the text of markup other than the tooltip format', () => {
		expect(
			built(
				'<strong>Join</strong> <a href="https://example.test/">online</a> <span class="gatherpress-tooltip extra" data-gatherpress-tooltip="Note" data-extra="1" style="color: red"><em>here</em></span>',
			),
		).toBe(
			'Join online <span class="gatherpress-tooltip" data-gatherpress-tooltip="Note">here</span>',
		);
	} );

	it( 'keeps line breaks', () => {
		expect( built( 'Join<br class="x">online' ) ).toBe( 'Join<br>online' );
	} );

	it( 'skips comment nodes and keeps the text around them', () => {
		expect( built( 'A<!-- note -->B' ) ).toBe( 'AB' );
	} );
} );

describe( 'online-event-link updateOnlineEventLink', () => {
	const POST_ID = 25;
	const MEETING_URL = 'https://meet.example.test/qa-room';
	let state;
	let callbacks;

	/**
	 * Points the mocked Interactivity API at the wrapper and the context.
	 *
	 * @param {HTMLElement} wrapper The block wrapper.
	 * @param {Object}      context The block context.
	 *
	 * @return {void}
	 */
	function mockBlock( wrapper, context ) {
		getElement.mockReturnValue( { ref: wrapper } );
		getContext.mockReturnValue( context );
	}

	/**
	 * Runs the callback the way the runtime does: once to read the server
	 * markup, then again after the RSVP state changes.
	 *
	 * @param {string} link The online event link the RSVP response sets.
	 *
	 * @return {void}
	 */
	function runWithLink( link ) {
		callbacks.updateOnlineEventLink();
		state.posts[ POST_ID ].onlineEventLink = link;
		callbacks.updateOnlineEventLink();
	}

	beforeEach( () => {
		( { state, callbacks } = store( 'gatherpress' ) );

		delete state.posts;
		getElement.mockReset();
		getContext.mockReset();
	} );

	it( 'keeps each occurrence of a repeating event apart', () => {
		const text = `<span class="gatherpress-online-event__text">${ INITIALIZED_TOOLTIP_TEXT }</span>`;
		const first = { postId: POST_ID, recurrenceId: '20990105T190000', linkText: TOOLTIP_TEXT };
		const second = { postId: POST_ID, recurrenceId: '20990112T190000', linkText: TOOLTIP_TEXT };
		const firstWrapper = setupDom( text );

		mockBlock( firstWrapper, first );
		callbacks.updateOnlineEventLink();

		expect( state.posts[ postKey( first ) ].onlineEventLink ).toBe( '' );
		expect( state.posts[ POST_ID ] ).toBeUndefined();

		const secondWrapper = document.createElement( 'div' );

		secondWrapper.innerHTML = text;
		document.body.appendChild( secondWrapper );
		mockBlock( secondWrapper, second );
		callbacks.updateOnlineEventLink();

		// An RSVP to the first occurrence gives only that occurrence its link.
		state.posts[ postKey( first ) ].onlineEventLink = MEETING_URL;
		mockBlock( firstWrapper, first );
		callbacks.updateOnlineEventLink();
		mockBlock( secondWrapper, second );
		callbacks.updateOnlineEventLink();

		expect( firstWrapper.querySelector( 'a.gatherpress-online-event__text' ) ).not.toBeNull();
		expect( secondWrapper.querySelector( 'a.gatherpress-online-event__text' ) ).toBeNull();
		expect( state.posts[ postKey( second ) ].onlineEventLink ).toBe( '' );
	} );

	it( 'gives a new link the text without the attendees-only note', () => {
		const wrapper = setupDom(
			`<span class="gatherpress-online-event__text">${ INITIALIZED_TOOLTIP_TEXT }</span>`,
		);
		mockBlock( wrapper, { postId: POST_ID, linkText: TOOLTIP_TEXT } );

		runWithLink( MEETING_URL );

		const link = wrapper.querySelector( 'a.gatherpress-online-event__text' );

		expect( link ).not.toBeNull();
		expect( link.getAttribute( 'href' ) ).toBe( MEETING_URL );
		expect( link.textContent ).toBe( 'Online event' );
		expect( link.querySelector( '[data-gatherpress-tooltip]' ) ).toBeNull();
		expect( link.querySelector( '[tabindex]' ) ).toBeNull();
		expect( link.innerHTML ).toBe( '<span>Online event</span>' );
	} );

	it( 'falls back to the current markup when the context has no link text', () => {
		const wrapper = setupDom(
			`<span class="gatherpress-online-event__text">${ INITIALIZED_TOOLTIP_TEXT }</span>`,
		);
		mockBlock( wrapper, { postId: POST_ID } );

		runWithLink( MEETING_URL );

		const link = wrapper.querySelector( 'a.gatherpress-online-event__text' );

		expect( link.textContent ).toBe( 'Online event' );
		expect( link.querySelector( '.gatherpress-tooltip-notice' ) ).toBeNull();
	} );

	it( 'gives the attendees-only note back when the link goes away', () => {
		const wrapper = setupDom(
			`<a class="gatherpress-online-event__text" href="${ MEETING_URL }"><span>Online event</span></a>`,
		);
		mockBlock( wrapper, { postId: POST_ID, linkText: TOOLTIP_TEXT } );

		runWithLink( '' );

		const text = wrapper.querySelector( '.gatherpress-online-event__text' );

		expect( text.tagName ).toBe( 'SPAN' );
		expect( text.innerHTML ).toBe( TOOLTIP_TEXT );
	} );

	it( 'keeps only the text and tooltip of the link text when it changes', () => {
		const wrapper = setupDom(
			`<a class="gatherpress-online-event__text" href="${ MEETING_URL }">Online event</a>`,
		);
		mockBlock( wrapper, {
			postId: POST_ID,
			linkText: `<em>Join</em> ${ TOOLTIP_TEXT }`,
		} );

		runWithLink( '' );

		const text = wrapper.querySelector( '.gatherpress-online-event__text' );

		expect( text.tagName ).toBe( 'SPAN' );
		expect( text.innerHTML ).toBe( `Join ${ TOOLTIP_TEXT }` );
	} );

	it( 'keeps line breaks when the link comes and goes', () => {
		const wrapper = setupDom(
			'<span class="gatherpress-online-event__text">Join<br>online</span>',
		);
		mockBlock( wrapper, { postId: POST_ID, linkText: 'Join<br>online' } );

		runWithLink( MEETING_URL );

		const link = wrapper.querySelector( 'a.gatherpress-online-event__text' );

		expect( link.innerHTML ).toBe( 'Join<br>online' );

		state.posts[ POST_ID ].onlineEventLink = '';
		callbacks.updateOnlineEventLink();

		const text = wrapper.querySelector( '.gatherpress-online-event__text' );

		expect( text.tagName ).toBe( 'SPAN' );
		expect( text.innerHTML ).toBe( 'Join<br>online' );
	} );

	it( 'updates the address of a link that stays a link', () => {
		const wrapper = setupDom(
			`<a class="gatherpress-online-event__text" href="${ MEETING_URL }">Online event</a>`,
		);
		mockBlock( wrapper, { postId: POST_ID, linkText: 'Online event' } );

		runWithLink( 'https://meet.example.test/other-room' );

		expect(
			wrapper.querySelector( 'a' ).getAttribute( 'href' ),
		).toBe( 'https://meet.example.test/other-room' );
	} );

	it( 'leaves plain text alone while there is still no link', () => {
		const wrapper = setupDom(
			`<span class="gatherpress-online-event__text">${ TOOLTIP_TEXT }</span>`,
		);
		mockBlock( wrapper, { postId: POST_ID, linkText: TOOLTIP_TEXT } );

		runWithLink( '' );

		expect( wrapper.querySelector( 'a' ) ).toBeNull();
		expect(
			wrapper.querySelector( '[data-gatherpress-tooltip]' ),
		).not.toBeNull();
	} );

	it( 'does nothing without a post ID or without the text element', () => {
		const wrapper = setupDom( '' );

		mockBlock( wrapper, undefined );
		callbacks.updateOnlineEventLink();
		mockBlock( wrapper, {} );
		callbacks.updateOnlineEventLink();

		expect( state.posts ).toBeUndefined();

		mockBlock( wrapper, { postId: POST_ID } );
		callbacks.updateOnlineEventLink();

		expect( state.posts[ POST_ID ].onlineEventLink ).toBeUndefined();
	} );
} );
