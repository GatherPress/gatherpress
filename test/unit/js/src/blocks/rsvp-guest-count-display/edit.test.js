/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import Edit from '@src/blocks/rsvp-guest-count-display/edit';

/**
 * The post being edited, and the blocks around the block.
 *
 * @since TBD
 * @type {Object}
 */
const mockState = {};

/**
 * Each event's saved guest limit.
 *
 * @since TBD
 * @type {Object<number, number>}
 */
const mockLimits = { 10: 3, 20: 0, 30: 2 };

jest.mock( '@wordpress/data', () => {
	const select = ( store ) => ( {
		'core/block-editor': {
			getBlock: ( id ) => mockState.parents[ id ],
			getBlockParents: () => Object.keys( mockState.parents ),
		},
		'core/editor': {
			getCurrentPostId: () => mockState.postId,
			getCurrentPostType: () => mockState.postType,
			getCurrentPostAttribute: () => undefined,
			getEditedPostAttribute: () => ( { gatherpress_guest_limit: mockState.limit } ),
		},
		core: {
			getPostType: ( slug ) => ( {
				supports: 'gatherpress_event' === slug ? { 'gatherpress-event-date': true } : {},
			} ),
			getPostTypes: () => [ { slug: 'gatherpress_event', supports: { 'gatherpress-event-date': true } } ],
			getEntityRecords: ( kind, type, { include: [ id ] } ) =>
				id in mockLimits ? [ { status: 'publish', meta: { gatherpress_guest_limit: mockLimits[ id ] } } ] : [],
		},
	}[ store ] );

	return { select, useSelect: ( callback ) => callback( select ) };
} );
jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );
jest.mock( '@wordpress/editor', () => ( { store: 'core/editor' } ) );
jest.mock( '@wordpress/block-editor', () => ( { useBlockProps: () => ( {} ) } ) );
jest.mock( '@src/helpers/editor', () => ( { getEditorDocument: () => globalThis.document } ) );

/**
 * Whether the block is dimmed, as it is when its event takes no guests.
 *
 * @since TBD
 *
 * @param {Object} context The block's context.
 *
 * @return {boolean} True when dimmed.
 */
const isDimmed = ( context ) => {
	const { unmount } = render( <Edit context={ context } clientId="guests" /> );
	const { textContent } = document.getElementById( 'gatherpress-guest-count-visibility-guests' );

	unmount();

	return textContent.includes( 'opacity: 0.3' );
};

const EVENT = { postId: 10, postType: 'gatherpress_event' };

beforeEach( () => {
	Object.assign( mockState, { postId: 1, postType: 'page', limit: undefined, parents: {} } );
} );

describe( 'Guest Count Display edit in a row of a list of each occurrence', () => {
	const row = ( meta ) => ( {
		...EVENT,
		queryId: 1,
		'gatherpress/occurrence': { post_id: 10, recurrence_id: '20990112T190000', override: meta && { meta } },
	} );

	it( "is dimmed by an occurrence's own guest limit of 0, over the event's", () => {
		expect( isDimmed( row( { gatherpress_guest_limit: 0 } ) ) ).toBe( true );
	} );

	it( "uses the event's guest limit when the occurrence sets none", () => {
		expect( isDimmed( row( {} ) ) ).toBe( false );
		expect( isDimmed( row( undefined ) ) ).toBe( false );
	} );
} );

describe( 'The guest limit the Guest Count Display block follows', () => {
	it( 'is the one of the event being edited, as it changes', () => {
		Object.assign( mockState, { postId: 20, postType: 'gatherpress_event', limit: 4 } );
		expect( isDimmed( { ...EVENT, postId: 20 } ) ).toBe( false );

		mockState.limit = 0;
		expect( isDimmed( { ...EVENT, postId: 20 } ) ).toBe( true );
	} );

	it( "is a Query Loop row's event's", () => {
		expect( isDimmed( { ...EVENT, queryId: 1 } ) ).toBe( false );
		expect( isDimmed( { ...EVENT, postId: 20, queryId: 1 } ) ).toBe( true );
	} );

	it.each( [ 'gatherpress/rsvp', 'gatherpress/rsvp-response' ] )(
		'is the one of the event the closest %s block is set to, also on a page',
		( name ) => {
			const page = { postId: 1, postType: 'page' };

			mockState.parents = {
				a: { name: 'core/group', attributes: { postId: 20 } },
				b: { name, attributes: {} },
				c: { name, attributes: { postId: 30 } },
				d: { name, attributes: { postId: 20 } },
			};
			expect( isDimmed( page ) ).toBe( false );

			mockState.parents = { a: undefined, d: mockState.parents.d };
			expect( isDimmed( page ) ).toBe( true );
		},
	);

	it( 'is none without an event', () => {
		expect( isDimmed( { postId: 1, postType: 'page' } ) ).toBe( true );
		expect( isDimmed( {} ) ).toBe( true );
	} );
} );

describe( 'What the Guest Count Display block shows', () => {
	const rsvpResponses = {
		attending: { records: [ { commentId: 5, guests: 2 }, { commentId: 6, guests: 1 } ] },
	};

	it.each( [
		[ "an attendee's guests", { commentId: 5, 'gatherpress/rsvpResponses': rsvpResponses }, '+2 guests' ],
		[ "an attendee's only guest", { commentId: 6, 'gatherpress/rsvpResponses': rsvpResponses }, '+1 guest' ],
		[ 'an example for an RSVP not in the list', { commentId: 7, 'gatherpress/rsvpResponses': rsvpResponses }, '+1 guest' ],
		[ 'an example before the RSVPs load', { commentId: 5 }, '+1 guest' ],
		[ 'an example outside a list of attendees', {}, '+1 guest' ],
	] )( 'is %s', ( what, context, text ) => {
		render( <Edit context={ context } clientId="guests" /> );

		expect( screen.getByText( text ) ).toBeTruthy();
	} );

	it( 'keeps one style for the block, and removes it with the block', () => {
		const styles = () => document.querySelectorAll( '#gatherpress-guest-count-visibility-guests' ).length;
		const { rerender, unmount } = render( <Edit context={ {} } clientId="guests" /> );
		const second = render( <Edit context={ {} } clientId="guests" /> );

		rerender( <Edit context={ EVENT } clientId="guests" /> );
		expect( styles() ).toBe( 1 );

		unmount();
		second.unmount();
		expect( styles() ).toBe( 0 );
	} );
} );
