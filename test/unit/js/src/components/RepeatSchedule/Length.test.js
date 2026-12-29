/**
 * External dependencies
 */
import { describe, expect, it, jest, beforeEach } from '@jest/globals';
import { fireEvent, render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * Internal dependencies
 */
import Length from '@src/components/RepeatSchedule/Length';
import { printConfig } from '../../../print-config';

// The field has tests of its own, through the event's start and end; here only what it's given matters.
jest.mock( '@src/components/DateTimeField', () => ( { label, value, onChange, focusOnMount } ) => (
	<input data-focus={ focusOnMount } aria-label={ label } value={ value } onChange={ ( e ) => onChange( e.target.value ) } />
) );

/**
 * Coverage for the length of a new schedule's occurrences.
 *
 * @since TBD
 */
describe( 'Length', () => {
	const onChange = jest.fn();
	const show = ( length ) =>
		render( <Length start="2026-12-07 19:00" length={ length } timezone="America/New_York" onChange={ onChange } /> );
	const end = () => screen.getByLabelText( 'Date & time end' );
	const pick = ( value ) => fireEvent.change( end(), { target: { value } } );

	beforeEach( () => onChange.mockClear() );

	it( 'gives a preset\'s length in minutes', () => {
		show( 60 );

		expect( screen.getByLabelText( 'Duration' ) ).toHaveValue( '1' );
		fireEvent.change( screen.getByLabelText( 'Duration' ), { target: { value: '1.5' } } );
		expect( onChange ).toHaveBeenCalledWith( 90 );
	} );

	it( 'shows the end instead once the author chooses to set it', () => {
		show( 60 );

		fireEvent.change( screen.getByLabelText( 'Duration' ), { target: { value: 'false' } } );

		expect( onChange ).not.toHaveBeenCalled();
		expect( screen.queryByLabelText( 'Duration' ) ).not.toBeInTheDocument();
		expect( end() ).toHaveValue( '2026-12-07 20:00:00' );
		// It replaces the dropdown, which had focus.
		expect( end() ).toHaveAttribute( 'data-focus', 'true' );
	} );

	it( 'shows the end of a length that is no preset, and counts the length to the end picked', () => {
		show( 45 );

		expect( end() ).toHaveValue( '2026-12-07 19:45:00' );
		expect( end() ).toHaveAttribute( 'data-focus', 'false' );

		pick( '2026-12-07T21:15:00' );
		expect( onChange ).toHaveBeenLastCalledWith( 135 );

		pick( '2026-12-09T19:00:00' );
		expect( onChange ).toHaveBeenLastCalledWith( 2880 );
	} );

	it( 'counts the length by the clock on the night the clocks change', () => {
		render( <Length start="2027-03-13 22:00" length={ 345 } timezone="America/New_York" onChange={ onChange } /> );

		expect( end() ).toHaveValue( '2027-03-14 03:45:00' );
		pick( '2027-03-14T04:00:00' );
		expect( onChange ).toHaveBeenLastCalledWith( 360 );
	} );

	it( 'reads an end that isn\'t after the start as the next time the clock shows it', () => {
		show( 45 );

		pick( '2026-12-07T01:00:00' );
		expect( onChange ).toHaveBeenLastCalledWith( 360 );

		pick( '2026-12-07T19:00:00' );
		expect( onChange ).toHaveBeenLastCalledWith( 1440 );
	} );

	it( 'keeps to the longest length the server allows', () => {
		show( 45 );

		pick( '2030-01-01T19:00:00' );
		expect( onChange ).toHaveBeenLastCalledWith( 527040 );

		printConfig( { repeatMaxDuration: 2880 } );

		pick( '2031-01-01T19:00:00' );
		expect( onChange ).toHaveBeenLastCalledWith( 2880 );
	} );
} );
