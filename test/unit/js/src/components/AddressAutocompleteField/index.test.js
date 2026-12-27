/**
 * External dependencies
 */
import { afterEach, beforeEach, describe, expect, it, jest } from '@jest/globals';
import { act, createEvent, fireEvent, render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * WordPress dependencies
 */
import { useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import AddressAutocompleteField from '@src/components/AddressAutocompleteField';
import { fetchAddressSuggestions } from '@src/helpers/geocoding';

jest.mock( '@src/helpers/geocoding', () => ( {
	...jest.requireActual( '@src/helpers/geocoding' ),
	fetchAddressSuggestions: jest.fn(),
} ) );

// The real one keeps measuring its position, which never ends with fake timers.
jest.mock( '@wordpress/components', () => ( {
	...jest.requireActual( '@wordpress/components' ),
	Popover: ( { children } ) => <div>{ children }</div>,
} ) );

/**
 * The field, keeping what is typed as its parents do.
 *
 * @since TBD
 *
 * @param {Object} props The field's props.
 *
 * @return {JSX.Element} The field.
 */
const Field = ( props ) => {
	const [ value, setValue ] = useState( '' );

	return <AddressAutocompleteField { ...props } value={ value } onChange={ setValue } />;
};

describe.each( [ 'settings', 'block' ] )( 'AddressAutocompleteField as %s', ( variant ) => {
	beforeEach( () => {
		jest.useFakeTimers();
		fetchAddressSuggestions.mockResolvedValue( [ { label: 'First St', latitude: '1', longitude: '2' } ] );
	} );

	afterEach( () => {
		jest.useRealTimers();
	} );

	const search = async () => {
		render( <Field variant={ variant } /> );

		const input = screen.getByRole( 'combobox' );

		fireEvent.focus( input );
		fireEvent.change( input, { target: { value: 'First' } } );
		await act( async () => {
			jest.advanceTimersByTime( 500 );
		} );

		return input;
	};

	it( 'fills in the suggestion someone clicks, without the field losing focus first', async () => {
		const input = await search();
		const option = screen.getByRole( 'option', { name: 'First St' } );
		const press = createEvent.mouseDown( option );

		fireEvent( option, press );
		expect( press.defaultPrevented ).toBe( true );

		fireEvent.click( option );
		expect( input ).toHaveValue( 'First St' );
		expect( screen.queryByRole( 'option' ) ).not.toBeInTheDocument();
	} );

	it( 'hides the suggestions when the field loses focus', async () => {
		const input = await search();

		expect( screen.getByRole( 'listbox' ) ).toBeInTheDocument();
		fireEvent.blur( input );
		expect( screen.queryByRole( 'listbox' ) ).not.toBeInTheDocument();
	} );
} );
