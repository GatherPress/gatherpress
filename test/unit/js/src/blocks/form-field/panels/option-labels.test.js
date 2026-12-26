/**
 * External dependencies
 */
import { describe, expect, it, jest } from '@jest/globals';
import { fireEvent, render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import RadioFieldPanels from '@src/blocks/form-field/panels/radio-field-panels';
import SelectFieldPanels from '@src/blocks/form-field/panels/select-field-panels';
import SelectField from '@src/blocks/form-field/types/select';

jest.mock( '@wordpress/block-editor', () => ( {
	FontSizePicker: () => null,
	PanelColorSettings: () => null,
	RichText: () => null,
} ) );

const attributes = {
	fieldType: 'select',
	fieldValue: '',
	radioOptions: [ { label: 'Fish &amp; <em>chips</em>', value: 'fish-chips', id: 'a' } ],
};

describe.each( [
	[ 'radio', RadioFieldPanels ],
	[ 'select', SelectFieldPanels ],
] )( 'the sidebar\'s label of a %s option', ( type, Panels ) => {
	it( 'is text, and is saved as HTML', () => {
		const setAttributes = jest.fn();

		render( <Panels attributes={ attributes } setAttributes={ setAttributes } /> );

		const label = screen.getByLabelText( 'Option 1' );

		expect( label.value ).toBe( 'Fish & chips' );

		fireEvent.change( label, { target: { value: 'Fish & <3 chips' } } );

		expect( setAttributes ).toHaveBeenCalledWith( {
			radioOptions: [ { label: 'Fish &amp; &lt;3 chips', value: 'fish-3-chips', id: 'a' } ],
		} );
	} );
} );

describe( 'a closed select', () => {
	it( 'shows its options as text', () => {
		render( <SelectField attributes={ attributes } setAttributes={ jest.fn() } blockProps={ {} } generateFieldName={ jest.fn() } /> );

		expect( screen.getByRole( 'option', { hidden: true } ).textContent ).toBe( 'Fish & chips' );
	} );
} );
