/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { fireEvent, render, screen } from '@testing-library/react';

const mockHooks = {};

jest.mock( '@wordpress/block-editor', () => ( {
	InspectorControls: ( { children } ) => <aside>{ children }</aside>,
	useBlockProps: () => ( {} ),
} ) );
jest.mock( '@wordpress/components', () => ( {
	PanelBody: ( { children } ) => children,
	SelectControl: ( { label, value, options, onChange } ) => (
		<select aria-label={ label } value={ value } onChange={ ( event ) => onChange( event.target.value ) }>
			{ options.map( ( option ) => <option key={ option.value } value={ option.value }>{ option.label }</option> ) }
		</select>
	),
} ) );
jest.mock( '@src/blocks/venue-detail/hooks', () => ( {
	useBlockInsertion: () => ( { handleKeyDown: mockHooks.handleKeyDown } ),
	useGeocoding: () => {},
	useVenueData: () => mockHooks.data,
} ) );
jest.mock( '@src/blocks/venue-detail/fields', () => {
	const field = ( name ) => ( { value, onChange, onKeyDown, placeholder, disabled } ) => (
		<input
			aria-label={ name }
			value={ value }
			placeholder={ placeholder }
			data-disabled={ disabled }
			onChange={ ( event ) => onChange( event.target.value ) }
			onKeyDown={ onKeyDown }
		/>
	);

	return { AddressField: field( 'address' ), PhoneField: field( 'phone' ), TextField: field( 'text' ), UrlField: field( 'url' ) };
} );

/**
 * Internal dependencies
 */
import Edit from '@src/blocks/venue-detail/edit';

describe( 'Venue Detail edit fields', () => {
	const setAttributes = jest.fn();
	const renderField = ( attributes ) => {
		const { unmount } = render( <Edit attributes={ attributes } setAttributes={ setAttributes } context={ {} } clientId="detail" /> );
		const field = screen.getByRole( 'textbox' );

		fireEvent.change( field, { target: { value: 'new' } } );
		fireEvent.keyDown( field, { key: 'Enter' } );

		return { field, unmount };
	};

	beforeEach( () => {
		jest.clearAllMocks();
		mockHooks.handleKeyDown = jest.fn();
		mockHooks.data = {
			venuePostId: 7,
			venueMeta: {},
			fieldValue: 'old',
			updateFieldValue: jest.fn(),
			updateWebsiteUrl: jest.fn(),
		};
	} );

	it.each( [
		[ 'address', 'updateFieldValue' ],
		[ 'phone', 'updateFieldValue' ],
		[ 'text', 'updateFieldValue' ],
		[ 'url', 'updateWebsiteUrl' ],
	] )( 'saves the %s from its own field', ( fieldType, update ) => {
		const { field } = renderField( { fieldType, placeholder: 'Add it' } );

		expect( field.getAttribute( 'aria-label' ) ).toBe( fieldType );
		expect( field.placeholder ).toBe( 'Add it' );
		expect( mockHooks.data[ update ] ).toHaveBeenCalledWith( 'new' );
		expect( mockHooks.handleKeyDown ).toHaveBeenCalled();
	} );

	it( 'saves nothing without a venue', () => {
		mockHooks.data.venuePostId = 0;

		[ 'phone', 'url' ].forEach( ( fieldType ) => {
			const { field, unmount } = renderField( { fieldType } );

			expect( field.dataset.disabled ).toBe( 'true' );
			expect( field.placeholder ).toBe( 'Venue detail…' );
			unmount();
		} );

		expect( mockHooks.data.updateFieldValue ).not.toHaveBeenCalled();
		expect( mockHooks.data.updateWebsiteUrl ).not.toHaveBeenCalled();
		expect( mockHooks.handleKeyDown ).not.toHaveBeenCalled();
	} );

	it( 'saves the type of field', () => {
		renderField( { fieldType: 'phone' } );
		fireEvent.change( screen.getByLabelText( 'Field type' ), { target: { value: 'url' } } );

		expect( setAttributes ).toHaveBeenCalledWith( { fieldType: 'url' } );
	} );
} );
