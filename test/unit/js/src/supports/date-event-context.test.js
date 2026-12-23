/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { render } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import { useSelect } from '@wordpress/data';
import { addFilter } from '@wordpress/hooks';

/**
 * Internal dependencies
 */
import { dateEventContext, withDateEventContext } from '@src/supports/date-event-context';

jest.mock( '@wordpress/data', () => ( { useSelect: jest.fn() } ) );

jest.mock( '@wordpress/hooks', () => ( { addFilter: jest.fn() } ) );

// The editor's date, as the helper reads it; the helper has its own tests.
jest.mock( '@src/helpers/event', () => ( {
	getDateSeries: ( selectFn ) => {
		const editor = selectFn( 'core/editor' );

		return 'gatherpress_date' === editor?.getCurrentPostType() ? editor.getCurrentPostAttribute( 'gatherpress_series' ) : null;
	},
} ) );

const SERIES = {
	id: 4,
	post_type: 'gatherpress_event',
	occurrence: { recurrence_id: '20990112T190000', start: '2099-01-12 19:00:00' },
};

/**
 * A `select` for one date's editor, whose override has the given ID.
 *
 * @param {string}      postType The edited post's type.
 * @param {Object|null} series   The override's `gatherpress_series` field.
 *
 * @return {Function} The `select`.
 */
const editorOn = ( postType, series = SERIES ) => ( store ) =>
	'core/editor' === store
		? {
			getCurrentPostId: () => 9,
			getCurrentPostType: () => postType,
			getCurrentPostAttribute: () => series,
			getEditedPostAttribute: ( name ) => ( 'gatherpress_status' === name ? 'canceled' : undefined ),
		}
		: {};

let received;

/**
 * The edit component the filter wraps, recording the context it gets.
 *
 * @param {Object} props Block props.
 *
 * @return {null} Nothing.
 */
const BlockEdit = ( props ) => {
	received = props.context;

	return null;
};

const Edit = withDateEventContext( BlockEdit );

describe( 'date event context', () => {
	beforeEach( () => {
		received = undefined;
	} );

	it( 'registers the filter', () => {
		expect( addFilter ).toHaveBeenCalledWith( 'editor.BlockEdit', 'gatherpress/date-event-context', withDateEventContext );
	} );

	it( 'points the context at the event, showing the date', () => {
		expect( dateEventContext( { postId: 9, postType: 'gatherpress_date', queryId: 1 }, SERIES, 'canceled' ) ).toEqual( {
			postId: 4,
			postType: 'gatherpress_event',
			queryId: 1,
			'gatherpress/occurrence': { ...SERIES.occurrence, post_id: 4, status: 'canceled' },
		} );
	} );

	it( "gives a GatherPress block in a date's editor the event and the date", () => {
		useSelect.mockImplementation( ( callback ) => callback( editorOn( 'gatherpress_date' ) ) );

		render( <Edit name="gatherpress/rsvp" context={ { postId: 9, postType: 'gatherpress_date' } } /> );

		expect( received.postId ).toBe( 4 );
		expect( received.postType ).toBe( 'gatherpress_event' );
		expect( received[ 'gatherpress/occurrence' ].recurrence_id ).toBe( '20990112T190000' );
		expect( received[ 'gatherpress/occurrence' ].status ).toBe( 'canceled' );
	} );

	it( 'leaves core blocks, other posts, and other editors as they are', () => {
		const cases = [
			[ 'core/post-title', { postId: 9 }, 'gatherpress_date', SERIES ],
			[ 'gatherpress/rsvp', { postId: 12 }, 'gatherpress_date', SERIES ],
			[ 'gatherpress/rsvp', {}, 'gatherpress_date', SERIES ],
			[ 'gatherpress/rsvp', { postId: 9 }, 'gatherpress_event', SERIES ],
			[ 'gatherpress/rsvp', { postId: 9 }, 'gatherpress_date', { id: 4 } ],
			[ undefined, { postId: 9 }, 'gatherpress_date', SERIES ],
		];

		for ( const [ name, context, postType, series ] of cases ) {
			useSelect.mockImplementation( ( callback ) => callback( editorOn( postType, series ) ) );
			render( <Edit name={ name } context={ context } /> );

			expect( received ).toBe( context );
		}
	} );

	it( 'leaves a block without context, or without the editor store, as it is', () => {
		useSelect.mockImplementation( ( callback ) => callback( editorOn( 'gatherpress_date' ) ) );
		render( <Edit name="gatherpress/rsvp" context={ undefined } /> );

		expect( received ).toBeUndefined();

		const context = { postId: 9, postType: 'gatherpress_date' };

		useSelect.mockImplementation( ( callback ) => callback( () => undefined ) );
		render( <Edit name="gatherpress/rsvp" context={ context } /> );

		expect( received ).toBe( context );
	} );
} );
