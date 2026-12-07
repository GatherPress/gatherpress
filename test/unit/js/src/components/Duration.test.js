/**
 * External dependencies
 */
import { render, screen, fireEvent } from '@testing-library/react';
import { describe, expect, it, jest, beforeEach } from '@jest/globals';
import '@testing-library/jest-dom';

/**
 * Internal dependencies
 */
import Duration from '@src/components/Duration';

const mockSetDateTimeEnd = jest.fn();
const mockSetDuration = jest.fn();
let mockFrozen = false;

// @wordpress/components needs the real @wordpress/data, which imports itself
// while it loads; a Proxy reads it lazily, so only the dispatch hook is replaced.
jest.mock( '@wordpress/data', () => {
	const mockActual = jest.requireActual( '@wordpress/data' );
	const mockHooks = {
		useDispatch: () => () => ( {
			setDateTimeEnd: mockSetDateTimeEnd,
			setDuration: mockSetDuration,
		} ),
	};

	return new Proxy( mockActual, {
		get: ( target, prop ) =>
			prop in mockHooks ? mockHooks[ prop ] : target[ prop ],
	} );
} );

jest.mock( '@src/helpers/datetime', () => ( {
	dateTimeOffset: jest.fn( ( hours ) => `+${ hours }h` ),
	durationOptions: () => [
		{ label: '1 hour', value: 1 },
		{ label: '2 hours', value: 2 },
		{ label: 'Set an end time…', value: false },
	],
	useMatchedDuration: () => 1,
} ) );

jest.mock( '@src/helpers/repeat', () => ( {
	useIsStartedSeries: () => mockFrozen,
} ) );

/**
 * Coverage for the Duration preset control.
 *
 * @since TBD
 */
describe( 'Duration', () => {
	beforeEach( () => {
		mockFrozen = false;
		mockSetDateTimeEnd.mockClear();
		mockSetDuration.mockClear();
	} );

	it( 'sets the end from a preset', () => {
		render( <Duration /> );

		const select = screen.getByLabelText( 'Duration' );

		expect( select ).toBeEnabled();
		expect( select ).not.toHaveAccessibleDescription();

		fireEvent.change( select, { target: { value: '2' } } );

		expect( mockSetDateTimeEnd ).toHaveBeenCalledWith( '+2h' );
		expect( mockSetDuration ).toHaveBeenCalledWith( 2 );
	} );

	it( 'leaves the end alone for a custom end time', () => {
		render( <Duration /> );

		fireEvent.change( screen.getByLabelText( 'Duration' ), { target: { value: 'false' } } );

		expect( mockSetDateTimeEnd ).not.toHaveBeenCalled();
		expect( mockSetDuration ).toHaveBeenCalledWith( false );
	} );

	it( 'is locked once the series has started, and keyboard users still reach it', () => {
		mockFrozen = true;

		render( <Duration /> );

		const select = screen.getByLabelText( 'Duration' );

		expect( select ).toHaveAttribute( 'aria-disabled', 'true' );
		expect( select ).toBeEnabled();
		expect( select ).toHaveAccessibleDescription( /The first date has passed/ );

		fireEvent.change( select, { target: { value: '2' } } );
		expect( mockSetDateTimeEnd ).not.toHaveBeenCalled();
		expect( mockSetDuration ).not.toHaveBeenCalled();
	} );
} );
