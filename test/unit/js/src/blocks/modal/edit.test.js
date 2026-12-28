/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { fireEvent, render, screen } from '@testing-library/react';

const mockSelectBlock = jest.fn();
let mockHasSelected;
let mockParents;

jest.mock( '@wordpress/block-editor', () => ( {
	InnerBlocks: ( { template } ) => <p>{ template[ 0 ][ 0 ] }</p>,
	InspectorControls: ( { children } ) => <aside>{ children }</aside>,
	useBlockProps: ( props ) => ( { ...props, 'data-testid': 'block' } ),
	store: 'core/block-editor',
} ) );
jest.mock( '@wordpress/components', () => ( {
	Button: ( { children, onClick } ) => <button onClick={ onClick }>{ children }</button>,
	PanelBody: ( { children } ) => children,
	RangeControl: ( { label, value, onChange } ) => (
		<input type="number" aria-label={ label } value={ value } onChange={ ( event ) => onChange( Number( event.target.value ) ) } />
	),
	TextControl: ( { label, value, onChange } ) => (
		<input aria-label={ label } value={ value } onChange={ ( event ) => onChange( event.target.value ) } />
	),
} ) );
jest.mock( '@wordpress/data', () => ( {
	dispatch: () => ( { selectBlock: mockSelectBlock } ),
	select: () => ( { getBlockParents: () => mockParents } ),
	useSelect: ( callback ) => callback( () => ( { hasSelectedInnerBlock: () => mockHasSelected } ) ),
} ) );

/**
 * Internal dependencies
 */
import EditModal from '@src/blocks/modal/edit';
import EditModalContent from '@src/blocks/modal-content/edit';

const setAttributes = jest.fn();
const change = ( label, value ) => {
	fireEvent.change( screen.getByLabelText( label ), { target: { value } } );

	return setAttributes.mock.lastCall[ 0 ];
};

describe( 'Modal Edit', () => {
	const renderModal = ( isSelected, attributes = { zIndex: 1000 } ) =>
		render( <EditModal attributes={ attributes } setAttributes={ setAttributes } clientId="modal" isSelected={ isSelected } /> );

	beforeEach( () => {
		jest.clearAllMocks();
		mockHasSelected = false;
		mockParents = [ 'manager' ];
	} );

	it( 'shows only while it or a block in it is selected', () => {
		const displays = [ [ false, false ], [ true, false ], [ false, true ] ].map( ( [ isSelected, hasSelected ] ) => {
			mockHasSelected = hasSelected;

			const { unmount } = renderModal( isSelected );
			const { display } = screen.getByTestId( 'block' ).style;

			unmount();

			return display;
		} );

		expect( displays ).toEqual( [ 'none', 'block', 'block' ] );
	} );

	it( 'saves its name and layer', () => {
		renderModal( true, { zIndex: 1000, metadata: { name: 'RSVP', categories: [ 'keep' ] } } );

		expect( change( 'Modal Name', 'Attend' ) ).toEqual( { metadata: { name: 'Attend', categories: [ 'keep' ] } } );
		expect( change( 'Z-Index', '5' ) ).toEqual( { zIndex: 5 } );
	} );

	it( 'leads back to its Modal Manager, if it is in one', () => {
		const { unmount } = renderModal( true );

		expect( screen.getByLabelText( 'Modal Name' ).value ).toBe( 'Modal' );
		fireEvent.click( screen.getByText( 'Back to Modal Manager' ) );
		expect( mockSelectBlock ).toHaveBeenCalledWith( 'manager' );
		unmount();

		mockSelectBlock.mockClear();
		mockParents = [];
		renderModal( true );
		fireEvent.click( screen.getByText( 'Back to Modal Manager' ) );
		expect( mockSelectBlock ).not.toHaveBeenCalled();
	} );
} );

describe( 'Modal Content Edit', () => {
	it( 'saves its width, and keeps its other styles', () => {
		const style = { color: { text: 'red' }, dimensions: { minHeight: '10px', maxWidth: '500px' } };

		render( <EditModalContent attributes={ { style } } setAttributes={ setAttributes } /> );

		expect( screen.getByLabelText( 'Max Width' ).value ).toBe( '500' );
		expect( screen.getByTestId( 'block' ).style.maxWidth ).toBe( '500px' );
		expect( change( 'Max Width', '600' ) ).toEqual( {
			style: { color: { text: 'red' }, dimensions: { minHeight: '10px', maxWidth: '600px' } },
		} );
	} );

	it( 'is 400 pixels wide by default', () => {
		const { unmount } = render( <EditModalContent attributes={ {} } setAttributes={ setAttributes } /> );

		expect( screen.getByLabelText( 'Max Width' ).value ).toBe( '400' );
		unmount();

		render( <EditModalContent attributes={ { style: {} } } setAttributes={ setAttributes } /> );
		expect( screen.getByLabelText( 'Max Width' ).value ).toBe( '400' );
	} );
} );
