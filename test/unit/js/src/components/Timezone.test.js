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

jest.mock( '@wordpress/data', () => ( {
	useDispatch: () => ( { setTimezone: mockSetTimezone } ),
	useSelect: ( callback ) => callback( () => ( { getTimezone: () => 'UTC' } ) ),
} ) );
jest.mock( '@wordpress/components', () => ( {
	SelectControl: ( { label, value, help, onChange, children, 'aria-disabled': ariaDisabled } ) => (
		<>
			<select
				aria-disabled={ ariaDisabled }
				aria-label={ label }
				value={ value }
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
	getFromConfig: () => ( { UTC: { UTC: 'UTC', 'Europe/Berlin': 'Berlin' } } ),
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

	it( 'is locked, saying why, once the series has started, and keyboard users still reach it', () => {
		mockFrozen = true;
		render( <Timezone /> );

		const select = screen.getByLabelText( 'Time Zone' );

		expect( select ).toHaveAttribute( 'aria-disabled', 'true' );
		expect( select ).toBeEnabled();
		expect( select ).toHaveAccessibleDescription( /The first date has passed/ );

		fireEvent.change( select, { target: { value: 'Europe/Berlin' } } );
		expect( mockSetTimezone ).not.toHaveBeenCalled();
	} );
} );
