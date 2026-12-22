/**
 * External dependencies
 */
import { describe, expect, it, jest, beforeEach } from '@jest/globals';
import { fireEvent, render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * WordPress dependencies
 */
import { useDispatch, useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import RsvpDaysAhead, { DAYS_AHEAD_META } from '@src/components/RsvpDaysAhead';

jest.mock( '@wordpress/data', () => ( {
	useDispatch: jest.fn(),
	useSelect: jest.fn(),
} ) );

jest.mock( '@src/helpers/repeat', () => ( { REPEAT_FIELD: 'gatherpress_repeat' } ) );

jest.mock( '@wordpress/components', () => ( {
	__experimentalNumberControl: ( { label, value, placeholder, onChange, help } ) => (
		<div>
			<label htmlFor="mock-days-ahead">{ label }</label>
			<input
				id="mock-days-ahead"
				type="number"
				value={ value }
				placeholder={ placeholder }
				onChange={ ( e ) => onChange( e.target.value ) }
			/>
			<p>{ help }</p>
		</div>
	),
} ) );

/**
 * Points the mocked `core/editor` selectors at an editor state.
 *
 * @since TBD
 *
 * @param {Object|null} repeat The edited repeat field, or null for an event that doesn't repeat.
 * @param {Object}      meta   The post meta.
 *
 * @return {void}
 */
const mockEditor = ( repeat, meta ) => {
	useSelect.mockImplementation( ( callback ) =>
		callback( () => ( {
			getEditedPostAttribute: ( key ) => ( 'meta' === key ? meta : repeat ),
		} ) ),
	);
};

describe( 'RsvpDaysAhead component', () => {
	const mockEditPost = jest.fn();
	const weekly = { pattern: { frequency: 'WEEKLY' } };

	beforeEach( () => {
		jest.clearAllMocks();
		useDispatch.mockReturnValue( { editPost: mockEditPost } );
	} );

	it( 'shows nothing where the limit isn\'t stored, such as in one date\'s editor', () => {
		mockEditor( { pattern: null }, {} );

		const { container } = render( <RsvpDaysAhead /> );

		expect( container ).toBeEmptyDOMElement();
	} );

	it( 'shows for an event that doesn\'t repeat', () => {
		mockEditor( null, { [ DAYS_AHEAD_META ]: 14 } );
		render( <RsvpDaysAhead /> );

		expect( screen.getByLabelText( 'Days ahead people can RSVP' ) ).toHaveValue( 14 );
		expect(
			screen.getByText( 'RSVPs open this many days before the event starts. Leave empty for no limit.' ),
		).toBeInTheDocument();
	} );

	it( 'shows no limit as an empty field', () => {
		mockEditor( weekly, { [ DAYS_AHEAD_META ]: 0 } );
		render( <RsvpDaysAhead /> );

		const field = screen.getByLabelText( 'Days ahead people can RSVP' );

		expect( field ).toHaveValue( null );
		expect( field ).toHaveAttribute( 'placeholder', 'No limit' );
		expect(
			screen.getByText( 'Each date opens for RSVPs this many days before it starts. Leave empty for no limit.' ),
		).toBeInTheDocument();
	} );

	it( 'saves the days, kept between 0 and 3650', () => {
		mockEditor( weekly, { [ DAYS_AHEAD_META ]: 30 } );
		render( <RsvpDaysAhead /> );

		const field = screen.getByLabelText( 'Days ahead people can RSVP' );

		expect( field ).toHaveValue( 30 );

		fireEvent.change( field, { target: { value: '60' } } );
		expect( mockEditPost ).toHaveBeenLastCalledWith( { meta: { [ DAYS_AHEAD_META ]: 60 } } );

		fireEvent.change( field, { target: { value: '9999' } } );
		expect( mockEditPost ).toHaveBeenLastCalledWith( { meta: { [ DAYS_AHEAD_META ]: 3650 } } );

		fireEvent.change( field, { target: { value: '' } } );
		expect( mockEditPost ).toHaveBeenLastCalledWith( { meta: { [ DAYS_AHEAD_META ]: 0 } } );
	} );

	it( 'shows nothing before the meta loads', () => {
		mockEditor( weekly, undefined );

		const { container } = render( <RsvpDaysAhead /> );

		expect( container ).toBeEmptyDOMElement();
	} );
} );
