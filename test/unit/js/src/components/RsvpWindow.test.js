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
import RsvpWindow, { OPENS_BEFORE_META } from '@src/components/RsvpWindow';

jest.mock( '@wordpress/data', () => ( {
	useDispatch: jest.fn(),
	useSelect: jest.fn(),
} ) );

jest.mock( '@src/helpers/repeat', () => ( { REPEAT_FIELD: 'gatherpress_repeat' } ) );

jest.mock( '@src/helpers/editor-settings', () => ( {
	getFromConfig: ( key ) => ( {
		rsvpWindowUnits: [
			{ hours: 1, name: 'Hours' },
			{ hours: 24, name: 'Days' },
			{ hours: 168, name: 'Weeks' },
			{ hours: 336, name: 'Fortnights' },
		],
		defaultRsvpWindowUnit: 24,
	}[ key ] ),
} ) );

jest.mock( '@wordpress/components', () => {
	const BaseControl = ( { children, help } ) => <div>{ children }<p>{ help }</p></div>;
	BaseControl.VisualLabel = ( { children } ) => <legend>{ children }</legend>;

	return {
		BaseControl,
		Flex: ( { children } ) => <div>{ children }</div>,
		FlexBlock: ( { children } ) => <div>{ children }</div>,
		FlexItem: ( { children } ) => <div>{ children }</div>,
		SelectControl: ( { label, value, options, onChange } ) => (
			<select aria-label={ label } value={ value } onChange={ ( e ) => onChange( e.target.value ) }>
				{ options.map( ( option ) => (
					<option key={ option.value } value={ option.value }>{ option.label }</option>
				) ) }
			</select>
		),
		__experimentalNumberControl: ( { label, value, onChange } ) => (
			<input aria-label={ label } type="number" value={ value } onChange={ ( e ) => onChange( e.target.value ) } />
		),
	};
} );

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

describe( 'RsvpWindow component', () => {
	const mockEditPost = jest.fn();
	const weekly = { pattern: { frequency: 'WEEKLY' } };

	beforeEach( () => {
		jest.clearAllMocks();
		useDispatch.mockReturnValue( { editPost: mockEditPost } );
	} );

	it( 'shows nothing where the window isn\'t stored, such as in one date\'s editor', () => {
		mockEditor( { pattern: null }, {} );

		const { container } = render( <RsvpWindow /> );

		expect( container ).toBeEmptyDOMElement();
	} );

	it( 'saves when an event that doesn\'t repeat opens', () => {
		mockEditor( null, { [ OPENS_BEFORE_META ]: '2*168' } );
		render( <RsvpWindow /> );

		expect( screen.getByText( 'RSVP window' ) ).toBeInTheDocument();
		expect( screen.getByLabelText( 'Opens' ) ).toHaveValue( 2 );
		expect(
			screen.getByText( 'Before the event starts. Leave empty to open as soon as the event is published.' ),
		).toBeInTheDocument();

		fireEvent.change( screen.getByLabelText( 'Opens' ), { target: { value: '3' } } );
		expect( mockEditPost ).toHaveBeenLastCalledWith( { meta: { [ OPENS_BEFORE_META ]: '3*168' } } );
	} );

	it( 'shows each date of a repeating event opening at once as an empty field', () => {
		mockEditor( weekly, { [ OPENS_BEFORE_META ]: '' } );
		render( <RsvpWindow /> );

		expect( screen.getByLabelText( 'Opens' ) ).toHaveValue( null );
		expect(
			screen.getByText( 'Before each date starts. Leave empty to open as soon as the event is published.' ),
		).toBeInTheDocument();
	} );

	it( 'shows nothing before the meta loads', () => {
		mockEditor( weekly, undefined );

		const { container } = render( <RsvpWindow /> );

		expect( container ).toBeEmptyDOMElement();
	} );
} );
