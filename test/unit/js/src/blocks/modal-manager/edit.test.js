/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { act, fireEvent, render, screen } from '@testing-library/react';

let mockSelected;
let mockListeners;
const mockSelectBlock = jest.fn( ( id ) => {
	mockSelected = id;
} );
const mockClear = jest.fn( () => {
	mockSelected = null;
} );
const mockBlocks = [
	{ clientId: 'button', name: 'core/buttons' },
	{ clientId: 'rsvp', name: 'gatherpress/modal', attributes: { metadata: { name: 'RSVP Modal' } } },
	{ clientId: 'plain', name: 'gatherpress/modal', attributes: {} },
];

jest.mock( '@wordpress/block-editor', () => ( {
	InnerBlocks: ( { template } ) => <p>{ template.map( ( [ name ] ) => name ).join() }</p>,
	InspectorControls: ( { children } ) => <aside>{ children }</aside>,
	useBlockProps: () => ( {} ),
} ) );
jest.mock( '@wordpress/components', () => ( {
	Button: ( { variant, ...props } ) => <button data-variant={ variant } { ...props } />,
	PanelBody: ( { children } ) => children,
} ) );
jest.mock( '@wordpress/data', () => ( {
	dispatch: () => ( { selectBlock: mockSelectBlock, clearSelectedBlock: mockClear } ),
	select: () => ( { getBlocks: () => mockBlocks, getSelectedBlockClientId: () => mockSelected } ),
	subscribe: ( listener ) => {
		mockListeners.add( listener );

		return () => mockListeners.delete( listener );
	},
} ) );

/**
 * Internal dependencies
 */
import Edit from '@src/blocks/modal-manager/edit';

describe( 'Modal Manager Edit', () => {
	const isOpen = ( name ) => 'true' === screen.getByText( name ).getAttribute( 'aria-pressed' );

	beforeEach( () => {
		mockSelected = 'manager';
		mockListeners = new Set();
	} );

	it( 'starts with a button and the modal it opens', () => {
		render( <Edit clientId="manager" /> );

		expect( screen.getByText( 'core/buttons,gatherpress/modal' ) ).toBeTruthy();
	} );

	it( 'opens and closes each of its modals by name', () => {
		render( <Edit clientId="manager" /> );
		expect( screen.getAllByRole( 'button' ).map( ( { textContent } ) => textContent ) ).toEqual( [ 'RSVP Modal', 'Modal' ] );

		fireEvent.click( screen.getByText( 'RSVP Modal' ) );
		expect( mockSelected ).toBe( 'rsvp' );
		expect( isOpen( 'RSVP Modal' ) ).toBe( true );
		expect( isOpen( 'Modal' ) ).toBe( false );

		fireEvent.click( screen.getByText( 'RSVP Modal' ) );
		expect( mockSelected ).toBeNull();
		expect( isOpen( 'RSVP Modal' ) ).toBe( false );
	} );

	it( 'shows a modal as closed once another block is selected', () => {
		const { unmount } = render( <Edit clientId="manager" /> );
		const changeEditor = () => act( () => mockListeners.forEach( ( listener ) => listener() ) );

		fireEvent.click( screen.getByText( 'Modal' ) );
		changeEditor();
		expect( isOpen( 'Modal' ) ).toBe( true );

		mockSelected = 'elsewhere';
		changeEditor();
		expect( isOpen( 'Modal' ) ).toBe( false );

		unmount();
		expect( mockListeners.size ).toBe( 0 );
	} );
} );
