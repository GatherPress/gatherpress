/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { fireEvent, render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * WordPress dependencies
 */
import { addFilter } from '@wordpress/hooks';

/**
 * Internal dependencies
 */
import '@src/blocks/rsvp-form';
import { WindowDateContext } from '@src/supports/window-date';

const mockUpdate = jest.fn();

jest.mock( '@wordpress/blocks', () => ( { registerBlockType: jest.fn() } ) );
jest.mock( '@wordpress/block-editor', () => ( {
	InspectorAdvancedControls: ( { children } ) => <div>{ children }</div>,
} ) );
jest.mock( '@wordpress/components', () => ( {
	SelectControl: ( { label, value, onChange } ) => (
		<select aria-label={ label } value={ value } onChange={ ( event ) => onChange( event.target.value ) }>
			<option value="">Default</option>
			<option value="show">Show</option>
			<option value="hide">Hide</option>
		</select>
	),
} ) );
jest.mock( '@wordpress/hooks', () => ( { addFilter: jest.fn() } ) );
jest.mock( '@wordpress/data', () => {
	const select = () => ( {
		getBlock: ( id ) => ( { name: 'form' === id ? 'gatherpress/rsvp-form' : 'core/paragraph' } ),
		getBlockParents: () => [ 'form' ],
	} );

	return {
		select,
		dispatch: () => ( { updateBlockAttributes: mockUpdate } ),
		useSelect: ( callback ) => callback( select ),
	};
} );
jest.mock( '@src/blocks/rsvp-form/edit', () => () => null );
jest.mock( '@src/supports/window-date', () => ( {
	WindowDateContext: require( '@wordpress/element' ).createContext( {} ),
} ) );

const withControls = addFilter.mock.calls.find(
	( [ , name ] ) => 'gatherpress/form-visibility-controls' === name,
)[ 2 ];
const Block = withControls( () => <p>Block</p> );

describe.each( [
	[ 'Before RSVPs Open', 'whenNotOpenYet', 'not_open_yet' ],
	[ 'After RSVPs Close', 'whenClosed', 'closed' ],
] )( 'the %s control', ( label, rule, state ) => {
	const renderBlock = ( visibility, isUnset = false ) =>
		render(
			<WindowDateContext.Provider value={ { unsetStates: { [ state ]: isUnset } } }>
				<Block
					clientId="block"
					attributes={ { metadata: { name: 'Notice', gatherpressRsvpFormVisibility: visibility } } }
				/>
			</WindowDateContext.Provider>,
		);

	beforeEach( () => mockUpdate.mockClear() );

	it( 'is there only when the event can be in that state', () => {
		renderBlock( undefined, true );

		expect( screen.getByLabelText( 'When Event Has Passed' ) ).toBeInTheDocument();
		expect( screen.queryByLabelText( label ) ).not.toBeInTheDocument();
	} );

	it( 'saves Show and Hide', () => {
		renderBlock( undefined );
		expect( screen.getByLabelText( label ) ).toHaveValue( '' );

		[ 'show', 'hide' ].forEach( ( value ) => {
			fireEvent.change( screen.getByLabelText( label ), { target: { value } } );
			expect( mockUpdate ).toHaveBeenLastCalledWith( 'block', {
				metadata: { name: 'Notice', gatherpressRsvpFormVisibility: { [ rule ]: value } },
			} );
		} );
	} );

	it( 'removes only its own rule for Default', () => {
		renderBlock( { [ rule ]: 'show', whenPast: 'hide' } );
		expect( screen.getByLabelText( label ) ).toHaveValue( 'show' );

		fireEvent.change( screen.getByLabelText( label ), { target: { value: '' } } );
		expect( mockUpdate ).toHaveBeenLastCalledWith( 'block', {
			metadata: { name: 'Notice', gatherpressRsvpFormVisibility: { whenPast: 'hide' } },
		} );
	} );
} );
