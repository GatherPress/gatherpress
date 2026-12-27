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
import { occurrenceEventContext, withOccurrenceEventContext } from '@src/supports/occurrence-event-context';

jest.mock( '@wordpress/data', () => ( { useSelect: jest.fn() } ) );

jest.mock( '@wordpress/hooks', () => ( { addFilter: jest.fn() } ) );

// The editor's occurrence, as the helper reads it; the helper has its own tests.
jest.mock( '@src/helpers/event', () => ( {
	getOccurrenceSeries: ( selectFn ) => {
		const editor = selectFn( 'core/editor' );

		return 'gatherpress_override' === editor?.getCurrentPostType() ? editor.getCurrentPostAttribute( 'gatherpress_series' ) : null;
	},
} ) );

const SERIES = {
	id: 4,
	post_type: 'gatherpress_event',
	occurrence: { recurrence_id: '20990112T190000', start: '2099-01-12 19:00:00', end: '2099-01-12 20:00:00' },
};

const MOVED = { start: '2099-01-13 18:00:00', end: '2099-01-13 19:00:00' };

/**
 * A `select` for one occurrence's editor, whose override has the given ID.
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
			getEditedPostAttribute: ( name ) => ( { gatherpress_status: 'canceled', gatherpress_dates: MOVED } )[ name ],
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

const Edit = withOccurrenceEventContext( BlockEdit );

describe( 'occurrence event context', () => {
	beforeEach( () => {
		received = undefined;
	} );

	it( 'registers the filter', () => {
		expect( addFilter ).toHaveBeenCalledWith( 'editor.BlockEdit', 'gatherpress/occurrence-event-context', withOccurrenceEventContext );
	} );

	it( 'points the context at the event, showing the occurrence', () => {
		expect( occurrenceEventContext( { postId: 9, postType: 'gatherpress_override', queryId: 1 }, SERIES, 'canceled' ) ).toEqual( {
			postId: 4,
			postType: 'gatherpress_event',
			queryId: 1,
			'gatherpress/occurrence': { ...SERIES.occurrence, post_id: 4, status: 'canceled' },
		} );
	} );

	it( 'shows the dates as edited, and those of the schedule once a move is undone', () => {
		const scheduled = { start: '2099-01-12 19:00:00', end: '2099-01-12 20:00:00', date: 'January 12, 2099 7:00 pm' };
		const series = { ...SERIES, occurrence: { ...SERIES.occurrence, ...MOVED }, scheduled };
		const occurrence = ( dates ) =>
			occurrenceEventContext( {}, series, 'canceled', dates )[ 'gatherpress/occurrence' ];

		expect( occurrence( MOVED ) ).toMatchObject( MOVED );
		expect( occurrence( { start: '', end: '' } ) ).toMatchObject( { start: scheduled.start, end: scheduled.end } );
		expect( occurrence( { start: '', end: '' } ) ).not.toHaveProperty( 'date' );
	} );

	it.each( [ 'gatherpress/rsvp', 'core/post-date' ] )( "gives %s in an occurrence's editor the event and the occurrence", ( name ) => {
		useSelect.mockImplementation( ( callback ) => callback( editorOn( 'gatherpress_override' ) ) );

		render( <Edit name={ name } context={ { postId: 9, postType: 'gatherpress_override' } } /> );

		expect( received.postId ).toBe( 4 );
		expect( received.postType ).toBe( 'gatherpress_event' );
		expect( received[ 'gatherpress/occurrence' ].recurrence_id ).toBe( '20990112T190000' );
		expect( received[ 'gatherpress/occurrence' ].status ).toBe( 'canceled' );
		expect( received[ 'gatherpress/occurrence' ].start ).toBe( MOVED.start );
	} );

	it( 'leaves other core blocks, other posts, and other editors as they are', () => {
		const cases = [
			[ 'core/post-title', { postId: 9 }, 'gatherpress_override', SERIES ],
			[ 'gatherpress/rsvp', { postId: 12 }, 'gatherpress_override', SERIES ],
			[ 'gatherpress/rsvp', {}, 'gatherpress_override', SERIES ],
			[ 'gatherpress/rsvp', { postId: 9 }, 'gatherpress_event', SERIES ],
			[ 'gatherpress/rsvp', { postId: 9 }, 'gatherpress_override', { id: 4 } ],
			[ undefined, { postId: 9 }, 'gatherpress_override', SERIES ],
		];

		for ( const [ name, context, postType, series ] of cases ) {
			useSelect.mockImplementation( ( callback ) => callback( editorOn( postType, series ) ) );
			render( <Edit name={ name } context={ context } /> );

			expect( received ).toBe( context );
		}
	} );

	it( 'leaves a block without context, or without the editor store, as it is', () => {
		useSelect.mockImplementation( ( callback ) => callback( editorOn( 'gatherpress_override' ) ) );
		render( <Edit name="gatherpress/rsvp" context={ undefined } /> );

		expect( received ).toBeUndefined();

		const context = { postId: 9, postType: 'gatherpress_override' };

		useSelect.mockImplementation( ( callback ) => callback( () => undefined ) );
		render( <Edit name="gatherpress/rsvp" context={ context } /> );

		expect( received ).toBe( context );
	} );
} );
