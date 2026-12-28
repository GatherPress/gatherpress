/**
 * External dependencies
 */
import { describe, expect, it, jest, beforeEach } from '@jest/globals';
import { render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * WordPress dependencies
 */
import { useDispatch, useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import DateTimeRange from '@src/components/DateTimeRange';

let mockFrozen = false;
let mockMatched = false;

jest.mock( '@wordpress/data', () => ( {
	useDispatch: jest.fn(),
	useSelect: jest.fn(),
} ) );
jest.mock( '@wordpress/components', () => ( {
	__experimentalText: ( { id, children } ) => <p id={ id }>{ children }</p>,
} ) );
jest.mock( '@src/helpers/datetime', () => ( {
	dateTimeDatabaseFormat: 'YYYY-MM-DD HH:mm:ss',
	createMomentWithTimezone: () => ( { format: () => '2099-01-05 19:00:00' } ),
	useMatchedDuration: () => mockMatched,
} ) );
jest.mock( '@src/helpers/repeat', () => ( {
	FROZEN_NOTE_ID: 'frozen-note',
	useIsStartedSeries: () => mockFrozen,
} ) );
jest.mock( '@src/components/AllDay', () => () => <p>All day</p> );
jest.mock( '@src/components/DateTimeStart', () => () => <p>Start</p> );
jest.mock( '@src/components/DateTimeEnd', () => () => <p>End</p> );
jest.mock( '@src/components/Timezone', () => () => <p>Time Zone</p> );
jest.mock( '@src/components/Duration', () => () => <p>Duration</p> );

/**
 * Points the mocked stores at an editor state.
 *
 * @since TBD
 *
 * @param {Object}  state            The state.
 * @param {Object}  state.meta       The edited post meta.
 * @param {boolean} state.isCleanNew Whether the post is new and untouched.
 *
 * @return {void}
 */
const mockEditor = ( { meta = {}, isCleanNew = true } = {} ) =>
	useSelect.mockImplementation( ( callback ) =>
		callback( ( store ) =>
			'core/editor' === store
				? { getEditedPostAttribute: () => meta, isCleanNewPost: () => isCleanNew }
				: {
					getDateTimeStart: () => '2099-01-05 19:00:00',
					getDateTimeEnd: () => '2099-01-05 20:30:00',
					getTimezone: () => 'UTC',
				},
		),
	);

describe( 'DateTimeRange', () => {
	const mockEditPost = jest.fn();

	beforeEach( () => {
		mockFrozen = false;
		mockMatched = false;
		mockEditPost.mockClear();
		useDispatch.mockReturnValue( { editPost: mockEditPost } );
		mockEditor();
	} );

	it( 'writes the dates to the meta once the post has been touched', () => {
		mockEditor( { meta: { gatherpress_datetime: '{"keep":1}' }, isCleanNew: false } );
		render( <DateTimeRange /> );

		const json = JSON.parse( mockEditPost.mock.calls.at( -1 )[ 0 ].meta.gatherpress_datetime );

		expect( json ).toEqual( {
			keep: 1,
			dateTimeStart: '2099-01-05 19:00:00',
			dateTimeEnd: '2099-01-05 19:00:00',
			timezone: 'UTC',
		} );
	} );

	it( 'starts from empty meta when the stored dates aren\'t JSON', () => {
		const error = jest.spyOn( console, 'error' ).mockImplementation( () => {} );

		mockEditor( { meta: { gatherpress_datetime: '{not json' }, isCleanNew: false } );
		render( <DateTimeRange /> );

		expect( error ).toHaveBeenCalled();
		expect( JSON.parse( mockEditPost.mock.calls.at( -1 )[ 0 ].meta.gatherpress_datetime ) ).not.toHaveProperty(
			'keep',
		);
		error.mockRestore();
	} );

	it( 'explains a started series\' locked fields wherever they show', () => {
		mockFrozen = true;
		render( <DateTimeRange /> );

		expect( screen.getByText( /This is the first date of the series/ ) ).toHaveAttribute( 'id', 'frozen-note' );
	} );

	it( 'shows only the fields otherwise', () => {
		render( <DateTimeRange /> );

		expect( screen.getByText( 'Start' ) ).toBeInTheDocument();
		expect( screen.queryByText( /This is the first date of the series/ ) ).not.toBeInTheDocument();
	} );

	it( 'shows a preset duration in place of the end, unless the event is all day', () => {
		mockMatched = 2;
		const { unmount } = render( <DateTimeRange /> );

		expect( screen.getByText( 'Duration' ) ).toBeInTheDocument();
		expect( screen.queryByText( 'End' ) ).not.toBeInTheDocument();
		unmount();

		mockEditor( { meta: { gatherpress_is_all_day: true } } );
		render( <DateTimeRange /> );

		expect( screen.getByText( 'End' ) ).toBeInTheDocument();
	} );
} );
