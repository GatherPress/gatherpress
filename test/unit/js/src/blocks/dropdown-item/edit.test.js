/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { createEvent, fireEvent, render, screen } from '@testing-library/react';

const mockRemoveBlock = jest.fn();
let mockIndex;
let mockOnChange;

jest.mock( '@wordpress/block-editor', () => ( {
	InspectorControls: ( { children } ) => <aside>{ children }</aside>,
	RichText: ( { value, onChange, onKeyDown } ) => {
		mockOnChange = onChange;

		return <input aria-label="Item" value={ value } onChange={ () => {} } onKeyDown={ onKeyDown } />;
	},
	useBlockProps: () => ( {} ),
} ) );
jest.mock( '@wordpress/blocks', () => ( { createBlock: ( name, attributes ) => ( { name, attributes } ) } ) );
jest.mock( '@wordpress/components', () => ( { PanelBody: ( { children } ) => children } ) );
jest.mock( '@wordpress/data', () => ( {
	dispatch: () => ( { removeBlock: mockRemoveBlock } ),
	select: () => ( { getBlockIndex: () => mockIndex } ),
	useSelect: ( callback ) => callback( () => ( {} ) ),
} ) );
// A plugin shows what a placeholder stands for.
jest.mock( '@wordpress/hooks', () => ( { applyFilters: ( name, text ) => text.replace( '%count%', '12' ) } ) );

/**
 * Internal dependencies
 */
import Edit from '@src/blocks/dropdown-item/edit';

describe( 'Dropdown Item Edit', () => {
	const setAttributes = jest.fn();
	const insertBlocksAfter = jest.fn();
	const renderItem = ( attributes, isSelected = true ) =>
		render(
			<Edit
				attributes={ attributes }
				setAttributes={ setAttributes }
				clientId="item"
				insertBlocksAfter={ insertBlocksAfter }
				isSelected={ isSelected }
			/>,
		);
	const saved = ( html, attributes = { text: '' } ) => {
		renderItem( attributes );
		mockOnChange( html );

		return setAttributes.mock.lastCall[ 0 ];
	};
	const press = ( key ) => {
		const event = createEvent.keyDown( screen.getByLabelText( 'Item' ), { key } );

		fireEvent( screen.getByLabelText( 'Item' ), event );

		return event.defaultPrevented;
	};

	beforeEach( () => {
		jest.clearAllMocks();
		mockIndex = 1;
	} );

	it( 'shows what a placeholder stands for, except while it is edited', () => {
		const { unmount } = renderItem( { text: 'Attending (%count%)' }, false );
		expect( screen.getByLabelText( 'Item' ).value ).toBe( 'Attending (12)' );
		unmount();

		renderItem( { text: 'Attending (%count%)' } );
		expect( screen.getByLabelText( 'Item' ).value ).toBe( 'Attending (%count%)' );
	} );

	it( 'saves one link around the text', () => {
		expect( saved( 'Google' ).text ).toBe( '<a href="#">Google</a>' );
		expect( saved( 'My <a href="https://example.test/?a=1&amp;b=2" rel="nofollow" target="_blank">calendar</a>' ).text ).toBe(
			'<a href="https://example.test/?a=1&amp;b=2" rel="nofollow" target="_blank">My calendar</a>',
		);
		expect( saved( '<a href="">Google</a>' ).text ).toBe( '<a href="#">Google</a>' );
	} );

	it( 'keeps every character that is typed', () => {
		expect( saved( 'a &lt;b&gt; &amp; c' ) ).toEqual( {
			text: '<a href="#">a &lt;b&gt; &amp; c</a>',
			metadata: { name: 'a <b> & c' },
		} );
	} );

	it( 'changes only the name in its metadata', () => {
		const metadata = { name: 'Old', gatherpressRsvpFormVisibility: { whenPast: 'hide' } };

		expect( saved( 'New', { text: 'Old', metadata } ).metadata ).toEqual( { ...metadata, name: 'New' } );
		expect( saved( ' ', { text: 'Old', metadata } ) ).toEqual( { text: '', metadata: { ...metadata, name: 'Dropdown Item' } } );
	} );

	it( 'adds an item after it with Enter', () => {
		renderItem( { text: 'Google' } );

		expect( press( 'Enter' ) ).toBe( true );
		expect( insertBlocksAfter ).toHaveBeenCalledWith( [ { name: 'gatherpress/dropdown-item', attributes: { text: '' } } ] );
	} );

	it( 'is removed with Backspace once empty, unless it is the first', () => {
		const { unmount } = renderItem( { text: 'Google' } );
		expect( press( 'Backspace' ) ).toBe( false );
		unmount();

		renderItem( { text: '' } );
		mockIndex = 0;
		expect( press( 'Backspace' ) ).toBe( true );
		expect( mockRemoveBlock ).not.toHaveBeenCalled();

		mockIndex = 1;
		press( 'Backspace' );
		expect( mockRemoveBlock ).toHaveBeenCalledWith( 'item' );
	} );
} );
