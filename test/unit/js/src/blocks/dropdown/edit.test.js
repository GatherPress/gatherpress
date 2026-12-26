/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { act, fireEvent, render, screen } from '@testing-library/react';

const mockUpdate = jest.fn();
let mockItems;
let mockMetadata;
let mockSelected;

jest.mock( '@wordpress/block-editor', () => ( {
	BlockControls: ( { children } ) => <div>{ children }</div>,
	InnerBlocks: ( { allowedBlocks } ) => <p>{ allowedBlocks.join() }</p>,
	InspectorAdvancedControls: ( { children } ) => <aside>{ children }</aside>,
	InspectorControls: ( { children } ) => <aside>{ children }</aside>,
	PanelColorSettings: ( { colorSettings } ) =>
		colorSettings.map( ( { label, onChange } ) => (
			<input key={ label } aria-label={ label } onChange={ ( event ) => onChange( event.target.value ) } />
		) ),
	RichText: ( { tagName, value, onChange, allowedFormats, placeholder, ...props } ) => (
		<div { ...props } data-testid="label" data-formats={ allowedFormats.join() } title={ placeholder } onInput={ ( event ) => onChange( event.target.textContent ) }>
			{ tagName }:{ value }
		</div>
	),
	useBlockProps: () => ( {} ),
} ) );
jest.mock( '@wordpress/components', () => ( {
	BoxControl: ( { label, values, onChange } ) => (
		<button data-values={ JSON.stringify( values ) } onClick={ () => onChange( { top: '4px' } ) }>
			{ label }
		</button>
	),
	PanelBody: ( { children } ) => children,
	RangeControl: ( { label, value, onChange } ) => (
		<input type="number" aria-label={ label } value={ value ?? '' } onChange={ ( event ) => onChange( Number( event.target.value ) ) } />
	),
	SelectControl: ( { label, value, options, onChange } ) => (
		<select aria-label={ label } value={ value } onChange={ ( event ) => onChange( event.target.value ) }>
			{ options.map( ( option ) => (
				<option key={ option.value } value={ option.value }>
					{ option.label }
				</option>
			) ) }
		</select>
	),
	ToggleControl: ( { label, checked, onChange } ) => (
		<input type="checkbox" aria-label={ label } checked={ checked } onChange={ () => onChange( ! checked ) } />
	),
	ToolbarButton: ( { label, onClick } ) => <button onClick={ onClick }>{ label }</button>,
	ToolbarGroup: ( { children } ) => children,
	__experimentalToggleGroupControl: ( { onChange } ) => <button onClick={ () => onChange( 'hover' ) }>Open on hover</button>,
	__experimentalToggleGroupControlOption: () => null,
} ) );
jest.mock( '@wordpress/data', () => {
	const select = () => ( {
		getBlock: () => mockItems && { innerBlocks: mockItems },
		getBlockAttributes: () => mockMetadata && { metadata: mockMetadata },
		getBlockParents: ( id ) => ( 'item' === id ? [ 'dropdown' ] : [] ),
		getSelectedBlockClientId: () => mockSelected,
	} );

	return {
		dispatch: () => ( { updateBlockAttributes: mockUpdate } ),
		select,
		useSelect: ( callback ) => callback( select ),
	};
} );
// A plugin shows what a placeholder stands for.
jest.mock( '@wordpress/hooks', () => ( { applyFilters: ( name, text ) => text.replace( '%count%', '12' ) } ) );

/**
 * WordPress dependencies
 */
import { useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import Edit from '@src/blocks/dropdown/edit';

const item = ( text ) => ( { attributes: { text } } );

describe( 'Dropdown Edit', () => {
	let saved;

	const Dropdown = ( { initial } ) => {
		const [ attributes, setAttributes ] = useState( { dropdownId: 'dropdown-1', label: 'Calendars', dropdownWidth: 240, ...initial } );

		saved = attributes;

		return (
			<Edit
				attributes={ attributes }
				setAttributes={ ( next ) => setAttributes( ( current ) => ( { ...current, ...next } ) ) }
				clientId="dropdown"
			/>
		);
	};
	const renderDropdown = ( initial ) => render( <Dropdown initial={ initial } /> );
	const change = ( label, value ) => fireEvent.change( screen.getByLabelText( label ), { target: { value } } );
	const menu = () => document.querySelector( '.wp-block-gatherpress-dropdown__menu' );
	const trigger = () => document.querySelector( '.wp-block-gatherpress-dropdown__trigger' );

	beforeEach( () => {
		mockUpdate.mockClear();
		mockItems = [ item( '<a href="#">Google &amp; co</a>' ), item( '' ) ];
		mockMetadata = { name: 'Calendars' };
		mockSelected = null;
	} );

	it( 'opens and closes from the toolbar while it is selected', () => {
		mockSelected = 'dropdown';
		renderDropdown();
		expect( menu().style.display ).toBe( 'none' );

		fireEvent.click( screen.getByText( 'Open Dropdown' ) );
		expect( menu().style.display ).toBe( 'block' );
		expect( trigger().getAttribute( 'aria-expanded' ) ).toBe( 'true' );

		fireEvent.click( screen.getByText( 'Close Dropdown' ) );
		expect( menu().style.display ).toBe( 'none' );
	} );

	it( 'opens for an item selected in the List View, and closes when the selection leaves', () => {
		mockSelected = 'item';
		const { rerender } = renderDropdown();
		expect( menu().style.display ).toBe( 'block' );

		mockSelected = 'elsewhere';
		act( () => rerender( <Dropdown /> ) );
		expect( menu().style.display ).toBe( 'none' );
	} );

	it( 'gets an ID when it has none', () => {
		renderDropdown( { dropdownId: '' } );

		expect( saved.dropdownId ).toMatch( /^dropdown-./ );
		expect( trigger().getAttribute( 'aria-controls' ) ).toBe( menu().id );
	} );

	it( 'is named after the text of its label in the List View', () => {
		renderDropdown();
		expect( mockUpdate ).not.toHaveBeenCalled();

		mockMetadata = { name: 'Old', categories: [ 'keep' ] };
		renderDropdown( { label: 'Fish &amp; chips' } );
		expect( mockUpdate ).toHaveBeenLastCalledWith( 'dropdown', { metadata: { name: 'Fish & chips', categories: [ 'keep' ] } } );

		mockMetadata = null;
		renderDropdown( { label: undefined } );
		expect( mockUpdate ).toHaveBeenLastCalledWith( 'dropdown', { metadata: { name: 'Dropdown' } } );
	} );

	it( 'saves its label and settings', () => {
		renderDropdown();

		fireEvent.input( screen.getByTestId( 'label' ), { target: { textContent: 'Add' } } );
		change( 'Dropdown Z-Index', '5' );
		change( 'Dropdown Width', '200' );
		change( 'Dropdown Border Radius', '3' );
		change( 'Item Divider Thickness', '2' );
		fireEvent.click( screen.getByText( 'Item Padding' ) );
		fireEvent.click( screen.getByText( 'Open on hover' ) );
		change( 'Label Text Color', 'red' );
		change( 'Dropdown Border Color', 'green' );
		change( 'Item Text Color', 'blue' );
		change( 'Item Background Color', 'white' );
		change( 'Item Hover Text Color', 'black' );
		change( 'Item Hover Background Color', 'gray' );
		change( 'Item Divider Color', 'pink' );

		expect( saved ).toMatchObject( {
			label: 'Add',
			dropdownZIndex: 5,
			dropdownWidth: 200,
			dropdownBorderRadius: 3,
			itemDividerThickness: 2,
			itemPadding: { top: '4px' },
			openOn: 'hover',
			labelTextColor: 'red',
			dropdownBorderColor: 'green',
			itemTextColor: 'blue',
			itemBgColor: 'white',
			itemHoverTextColor: 'black',
			itemHoverBgColor: 'gray',
			itemDividerColor: 'pink',
		} );
		expect( trigger().style.color ).toBe( 'red' );
		expect( menu().style.borderRadius ).toBe( '3px' );
	} );

	it( 'can have no border, as on the page', () => {
		renderDropdown();
		expect( menu().style.borderWidth ).toBe( '1px' );

		change( 'Dropdown Border Thickness', '0' );
		expect( screen.getByLabelText( 'Dropdown Border Thickness' ).value ).toBe( '0' );
		expect( menu().style.borderWidth ).toBe( '0px' );
	} );

	it( 'shows the padding it has', () => {
		renderDropdown( { itemPadding: { top: '2px' } } );

		expect( screen.getByText( 'Item Padding' ).dataset.values ).toBe( '{"top":"2px"}' );
	} );

	describe( 'in select mode', () => {
		it( 'is offered once there are items, and takes the label of the chosen one', () => {
			renderDropdown( { actAsSelect: false, selectedIndex: 0 } );
			expect( screen.queryByLabelText( 'Default Selected Item' ) ).toBeNull();

			fireEvent.click( screen.getByLabelText( 'Enable Select Mode' ) );
			expect( saved.label ).toBe( 'Google & co' );

			const choices = Array.from( screen.getByLabelText( 'Default Selected Item' ).options, ( { textContent } ) => textContent );
			expect( choices ).toEqual( [ 'Google & co', 'Item 2' ] );

			// An item without text goes by its number.
			change( 'Default Selected Item', '1' );
			expect( saved ).toMatchObject( { selectedIndex: 1, label: 'Item 2' } );
			expect( trigger().textContent ).toBe( 'Item 2' );
		} );

		it( 'shows what a placeholder in the item stands for', () => {
			mockItems = [ item( 'Attending (%count%)' ) ];
			renderDropdown( { actAsSelect: true, selectedIndex: 0 } );

			expect( saved.label ).toBe( 'Attending (%count%)' );
			expect( trigger().textContent ).toBe( 'Attending (12)' );
		} );

		it( 'goes back to the first item when the chosen one is removed, and ends without items', () => {
			renderDropdown( { actAsSelect: true, selectedIndex: 4 } );
			expect( saved ).toMatchObject( { selectedIndex: 0, label: 'Google & co' } );

			mockItems = null;
			renderDropdown( { actAsSelect: true, selectedIndex: 0 } );
			expect( saved ).toMatchObject( { actAsSelect: false, label: 'Dropdown' } );
			expect( screen.queryAllByLabelText( 'Enable Select Mode' ) ).toHaveLength( 1 );
		} );
	} );
} );
