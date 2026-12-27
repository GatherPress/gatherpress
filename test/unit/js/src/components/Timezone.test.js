/**
 * External dependencies
 */
import { describe, expect, it, jest, beforeEach } from '@jest/globals';
import { fireEvent, render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * Internal dependencies
 */
import Timezone from '@src/components/Timezone';

const mockSetTimezone = jest.fn();
let mockFrozen = false;
let mockChoices;

jest.mock( '@wordpress/data', () => ( {
	useDispatch: () => ( { setTimezone: mockSetTimezone } ),
	useSelect: ( callback ) => callback( () => ( { getTimezone: () => 'UTC' } ) ),
} ) );
jest.mock( '@wordpress/components', () => ( {
	SelectControl: ( { label, disabled, value, help, onChange, children } ) => (
		<>
			<select
				aria-label={ label }
				value={ value }
				disabled={ disabled }
				aria-describedby={ help ? 'mock-help' : undefined }
				onChange={ ( e ) => onChange( e.target.value ) }
			>
				{ children }
			</select>
			{ help && <p id="mock-help">{ help }</p> }
		</>
	),
} ) );
jest.mock( '@src/helpers/editor-settings', () => ( {
	getFromConfig: () => mockChoices,
} ) );
jest.mock( '@src/helpers/editor', () => ( { enableSave: jest.fn() } ) );
jest.mock( '@src/helpers/datetime', () => ( {
	maybeConvertUtcOffsetForDatabase: ( value ) => value,
	maybeConvertUtcOffsetForSelect: ( value ) => value,
} ) );
jest.mock( '@src/helpers/repeat', () => ( {
	useIsStartedSeries: () => mockFrozen,
} ) );

describe( 'Timezone', () => {
	beforeEach( () => {
		mockFrozen = false;
		mockChoices = { UTC: { UTC: 'UTC', 'Europe/Berlin': 'Berlin' } };
		mockSetTimezone.mockClear();
	} );

	it( 'sets the timezone', () => {
		render( <Timezone /> );

		const select = screen.getByLabelText( 'Time Zone' );

		expect( select ).toBeEnabled();
		expect( select ).not.toHaveAccessibleDescription();

		fireEvent.change( select, { target: { value: 'Europe/Berlin' } } );
		expect( mockSetTimezone ).toHaveBeenCalledWith( 'Europe/Berlin' );
	} );

	it( 'is disabled, saying why, once the series has started', () => {
		mockFrozen = true;
		render( <Timezone /> );

		const select = screen.getByLabelText( 'Time Zone' );

		expect( select ).toBeDisabled();
		expect( select ).toHaveAccessibleDescription( /The first date has passed/ );
	} );

	it.each( [ [ 'missing', undefined ], [ 'empty', {} ] ] )( 'says so when the choices are %s', ( reason, choices ) => {
		mockChoices = choices;
		render( <Timezone /> );

		expect( screen.getByRole( 'option' ) ).toHaveTextContent( 'Error, no choices available' );
	} );
} );
