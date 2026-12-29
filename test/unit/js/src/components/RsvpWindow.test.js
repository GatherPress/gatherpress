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
import RsvpWindow, { closesBeforeMeta, opensBeforeMeta } from '@src/components/RsvpWindow';
import { printConfig } from '../../print-config';

jest.mock( '@wordpress/data', () => ( {
	useDispatch: jest.fn(),
	useSelect: jest.fn(),
} ) );

jest.mock( '@src/helpers/repeat', () => ( { repeatField: () => 'gatherpress_repeat' } ) );

jest.mock( '@src/helpers/datetime', () => ( {
	createMomentWithTimezone: jest.requireActual( 'moment' ).tz,
	getTimezone: ( timezone ) => timezone,
} ) );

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
		Notice: ( { children } ) => <div role="alert">{ children }</div>,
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
			getDateTimeStart: () => '2099-01-05 19:00:00',
			getTimezone: () => 'America/New_York',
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

	it( 'shows nothing where the window isn\'t stored, such as in one occurrence\'s editor', () => {
		mockEditor( { pattern: null }, {} );

		const { container } = render( <RsvpWindow /> );

		expect( container ).toBeEmptyDOMElement();
	} );

	it( 'saves to the meta keys the server sends', () => {
		printConfig( { rsvpOpensBeforeMeta: 'opens_key', rsvpClosesBeforeMeta: 'closes_key' } );
		mockEditor( null, { opens_key: '2*168', closes_key: '1*24' } );
		render( <RsvpWindow /> );

		fireEvent.change( screen.getByLabelText( 'Opens' ), { target: { value: '3' } } );
		expect( mockEditPost ).toHaveBeenLastCalledWith( { meta: { opens_key: '3*168' } } );

		fireEvent.change( screen.getByLabelText( 'Closes' ), { target: { value: '2' } } );
		expect( mockEditPost ).toHaveBeenLastCalledWith( { meta: { closes_key: '2*24' } } );
	} );

	it( 'has the same meta keys without the server\'s values', () => {
		expect( opensBeforeMeta() ).toBe( 'gatherpress_rsvp_opens_before' );
		expect( closesBeforeMeta() ).toBe( 'gatherpress_rsvp_closes_before' );
	} );

	it( 'saves when an event that doesn\'t repeat opens', () => {
		mockEditor( null, { [ opensBeforeMeta() ]: '2*168' } );
		render( <RsvpWindow /> );

		expect( screen.getByText( 'RSVP window' ) ).toBeInTheDocument();
		expect( screen.getByLabelText( 'Opens' ) ).toHaveValue( 2 );
		expect(
			screen.getByText( 'Before the event starts. Leave empty to open as soon as the event is published.' ),
		).toBeInTheDocument();

		fireEvent.change( screen.getByLabelText( 'Opens' ), { target: { value: '3' } } );
		expect( mockEditPost ).toHaveBeenLastCalledWith( { meta: { [ opensBeforeMeta() ]: '3*168' } } );
	} );

	it( 'shows each occurrence of a repeating event opening at once as an empty field', () => {
		mockEditor( weekly, { [ opensBeforeMeta() ]: '' } );
		render( <RsvpWindow /> );

		expect( screen.getByLabelText( 'Opens' ) ).toHaveValue( null );
		expect(
			screen.getByText( 'Before each occurrence starts. Leave empty to open as soon as the event is published.' ),
		).toBeInTheDocument();
	} );

	it( 'saves when an event closes, and 0 is a closing', () => {
		mockEditor( null, { [ opensBeforeMeta() ]: '', [ closesBeforeMeta() ]: '2*1' } );
		render( <RsvpWindow /> );

		expect(
			screen.getByText( 'Before the event starts. Leave empty to accept RSVPs until it ends, or set to 0 to close them when it starts.' ),
		).toBeInTheDocument();

		fireEvent.change( screen.getByLabelText( 'Closes' ), { target: { value: '0' } } );
		expect( mockEditPost ).toHaveBeenLastCalledWith( { meta: { [ closesBeforeMeta() ]: '0*1' } } );
		fireEvent.change( screen.getByLabelText( 'Closes' ), { target: { value: '' } } );
		expect( mockEditPost ).toHaveBeenLastCalledWith( { meta: { [ closesBeforeMeta() ]: '' } } );
	} );

	it.each( [
		[ '1*24', '2*24', true ],
		[ '2*1', '2*1', true ],
		[ '2*24', '2*24', false ],
		[ '2*168', '2*1', false ],
		[ '', '2*24', false ],
		[ '2*24', '', false ],
	] )( 'opening %s and closing %s warns: %s', ( opens, closes, warns ) => {
		mockEditor( null, { [ opensBeforeMeta() ]: opens, [ closesBeforeMeta() ]: closes } );
		render( <RsvpWindow /> );

		expect( screen.queryAllByRole( 'alert' ) ).toHaveLength( warns ? 1 : 0 );
	} );

	it( 'shows nothing before the meta loads', () => {
		mockEditor( weekly, undefined );

		const { container } = render( <RsvpWindow /> );

		expect( container ).toBeEmptyDOMElement();
	} );
} );
