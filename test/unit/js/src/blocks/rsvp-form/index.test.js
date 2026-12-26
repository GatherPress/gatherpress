/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { fireEvent, render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * WordPress dependencies
 */
import { registerBlockType } from '@wordpress/blocks';
import { addFilter } from '@wordpress/hooks';

/**
 * Internal dependencies
 */
import '@src/blocks/rsvp-form';
import { WindowDateContext } from '@src/supports/window-date';

const mockUpdate = jest.fn();
const mockRemove = jest.fn();
let mockParents = [ 'form' ];
let mockSelected = null;

jest.mock( '@wordpress/blocks', () => ( { registerBlockType: jest.fn() } ) );
jest.mock( '@wordpress/block-editor', () => ( {
	InspectorAdvancedControls: ( { children } ) => <div>{ children }</div>,
	InnerBlocks: { Content: () => <p>Saved blocks</p> },
	useBlockProps: { save: () => ( { className: 'wp-block-gatherpress-rsvp-form' } ) },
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
		getBlock: ( id ) =>
			'gone' === id ? null : { name: id.startsWith( 'form' ) ? 'gatherpress/rsvp-form' : 'core/paragraph' },
		getBlockParents: ( id, isIncluded ) => ( isIncluded ? [ ...mockParents, id ] : mockParents ),
		getSelectedBlockClientId: () => mockSelected,
	} );

	return {
		select,
		dispatch: () => ( { updateBlockAttributes: mockUpdate, removeBlock: mockRemove } ),
		useSelect: ( callback ) => callback( select ),
	};
} );
jest.mock( '@src/blocks/rsvp-form/edit', () => () => null );
jest.mock( '@src/supports/window-date', () => ( {
	WindowDateContext: require( '@wordpress/element' ).createContext( {} ),
} ) );

const filterNamed = ( wanted ) => addFilter.mock.calls.find( ( [ , name ] ) => wanted === name )[ 2 ];
const withControls = filterNamed( 'gatherpress/form-visibility-controls' );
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

describe( 'the visibility controls', () => {
	const renderIn = ( parents, clientId = 'block', attributes = {} ) => {
		mockParents = parents;

		return render(
			<WindowDateContext.Provider value={ { unsetStates: {} } }>
				<Block clientId={ clientId } attributes={ attributes } />
			</WindowDateContext.Provider>,
		);
	};

	beforeEach( () => {
		mockUpdate.mockClear();
		mockRemove.mockClear();
	} );

	it( 'are only on blocks in an RSVP Form', () => {
		const { unmount } = renderIn( [ 'group', 'gone' ] );

		expect( screen.getByText( 'Block' ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'combobox' ) ).not.toBeInTheDocument();
		unmount();

		renderIn( [ 'group' ], 'form' );
		expect( screen.getByText( 'Block' ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'combobox' ) ).not.toBeInTheDocument();
		expect( mockRemove ).not.toHaveBeenCalled();
	} );

	it.each( [
		[ 'On Successful Submission', 'onSuccess' ],
		[ 'When Event Has Passed', 'whenPast' ],
		[ 'When Event Is Canceled', 'whenCanceled' ],
	] )( 'save %s, and nothing once it is back to the default', ( label, rule ) => {
		const { unmount } = renderIn( [ 'form' ] );

		fireEvent.change( screen.getByLabelText( label ), { target: { value: 'hide' } } );
		expect( mockUpdate ).toHaveBeenLastCalledWith( 'block', {
			metadata: { gatherpressRsvpFormVisibility: { [ rule ]: 'hide' } },
		} );
		unmount();

		renderIn( [ 'form' ], 'block', { metadata: { name: 'Notice', gatherpressRsvpFormVisibility: { [ rule ]: 'hide' } } } );
		expect( screen.getByLabelText( label ) ).toHaveValue( 'hide' );
		fireEvent.change( screen.getByLabelText( label ), { target: { value: '' } } );
		expect( mockUpdate ).toHaveBeenLastCalledWith( 'block', { metadata: { name: 'Notice' } } );
	} );

	it( 'come with the removal of an RSVP Form in another', () => {
		renderIn( [ 'form' ], 'form-inside' );

		expect( screen.queryByText( 'Block' ) ).not.toBeInTheDocument();
		expect( mockRemove ).toHaveBeenCalledWith( 'form-inside' );
	} );
} );

describe( 'inserting an RSVP Form', () => {
	const canInsert = ( root, selected = null, name = 'gatherpress/rsvp-form', isAllowed = true ) => {
		mockParents = [];
		mockSelected = selected;

		return filterNamed( 'gatherpress/prevent-nested-rsvp-form' )( isAllowed, { name }, root );
	};

	it( 'is not possible in another one', () => {
		expect( canInsert( 'form' ) ).toBe( false );
		expect( canInsert( undefined, 'form' ) ).toBe( false );
	} );

	it( 'is as before anywhere else, as are other blocks', () => {
		expect( canInsert( 'group' ) ).toBe( true );
		expect( canInsert( 'gone' ) ).toBe( true );
		expect( canInsert( undefined ) ).toBe( true );
		expect( canInsert( 'group', null, 'gatherpress/rsvp-form', false ) ).toBe( false );
		expect( canInsert( 'form', null, 'core/paragraph' ) ).toBe( true );
	} );
} );

it( 'saves the blocks in an RSVP Form', () => {
	const { container } = render( registerBlockType.mock.calls[ 0 ][ 1 ].save() );

	expect( container.innerHTML ).toBe( '<div class="wp-block-gatherpress-rsvp-form"><p>Saved blocks</p></div>' );
} );
