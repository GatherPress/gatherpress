/**
 * External dependencies
 */
import { afterEach, beforeEach, describe, expect, it, jest } from '@jest/globals';
import { fireEvent, render, screen } from '@testing-library/react';

jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );
// A button that clears the year, which gives no value at all.
jest.mock( '@wordpress/components', () => {
	const components = jest.requireActual( '@wordpress/components' );
	const NumberControl = components.__experimentalNumberControl;

	return {
		...components,
		__experimentalNumberControl: ( props ) => (
			<>
				<NumberControl { ...props } />
				<button onClick={ () => props.onChange( undefined ) }>Clear</button>
			</>
		),
	};
} );

/**
 * Internal dependencies
 */
import { MonthPicker } from '@src/blocks/calendar/panels/month-picker';

describe( 'MonthPicker', () => {
	const month = () => screen.getByLabelText( 'Month' );
	const year = () => screen.getByLabelText( 'Year' );

	beforeEach( () => {
		jest.useFakeTimers().setSystemTime( new Date( 2026, 11, 16, 12 ) );
	} );

	afterEach( () => {
		jest.useRealTimers();
	} );

	it( 'shows the picked month, or the current one moved by the offset', () => {
		const { rerender } = render( <MonthPicker selectedMonth="2027-03" onChange={ jest.fn() } /> );

		expect( [ month().value, year().value ] ).toEqual( [ '03', '2027' ] );

		rerender( <MonthPicker selectedMonth="" dateModifier={ 2 } onChange={ jest.fn() } /> );

		expect( [ month().value, year().value ] ).toEqual( [ '02', '2027' ] );
	} );

	it( 'picks a month of the shown year, and a year with the shown month', () => {
		const onChange = jest.fn();

		render( <MonthPicker selectedMonth="2027-03" onChange={ onChange } /> );
		fireEvent.change( month(), { target: { value: '11' } } );
		fireEvent.change( year(), { target: { value: '2028' } } );

		expect( onChange.mock.calls ).toEqual( [ [ '2027-11' ], [ '2028-03' ] ] );
	} );

	it( 'saves no incomplete year, and shows the saved one again', () => {
		const onChange = jest.fn();

		render( <MonthPicker selectedMonth="2027-03" onChange={ onChange } /> );
		fireEvent.focus( year() );
		fireEvent.change( year(), { target: { value: '20' } } );
		expect( year().value ).toBe( '20' );
		fireEvent.click( screen.getByText( 'Clear' ) );
		expect( year().value ).toBe( '' );
		fireEvent.blur( year() );

		expect( onChange ).not.toHaveBeenCalled();
		expect( year().value ).toBe( '2027' );
	} );
} );
