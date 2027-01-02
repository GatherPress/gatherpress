/**
 * External dependencies.
 */
import { describe, expect, it, jest } from '@jest/globals';
import { fireEvent, render, screen } from '@testing-library/react';

jest.mock( '@src/blocks/calendar/panels/source-post-controls', () => ( {
	SourcePostControls: () => null,
} ) );

jest.mock( '@src/blocks/calendar/panels/shadow-source-filter-controls', () => ( {
	ShadowSourceFilterControls: () => null,
} ) );

jest.mock( '@src/blocks/calendar/hooks/use-date-offset-help', () => ( {
	useDateOffsetHelp: () => '',
} ) );

/**
 * Internal dependencies.
 */
import { DateControls } from '@src/blocks/calendar/panels/date-controls';
import { printConfig } from '../../../../print-config';

describe( 'DateControls', () => {
	it( 'shows the offset of a saved date with an offset', () => {
		render(
			<DateControls
				clientId="calendar"
				viewType="week"
				unitCount={ 1 }
				selectedDate="2026-10-15"
				dateModifier={ 2 }
				onViewTypeChange={ jest.fn() }
				onUnitCountChange={ jest.fn() }
				onDateChange={ jest.fn() }
				onModifierChange={ jest.fn() }
			/>,
		);

		expect(
			screen.getByText( 'Current Selection' ).nextElementSibling.textContent,
		).toBe( '2026-10-15 +2 week(s)' );
	} );

	const handlers = () => ( {
		onViewTypeChange: jest.fn(),
		onUnitCountChange: jest.fn(),
		onDateChange: jest.fn(),
		onModifierChange: jest.fn(),
		onTimeGridChange: jest.fn(),
	} );
	const renderControls = ( props ) => {
		const on = handlers();

		render(
			<DateControls
				clientId="calendar"
				viewType="month"
				unitCount={ 1 }
				selectedDate=""
				dateModifier={ 0 }
				{ ...on }
				{ ...props }
			/>,
		);

		return on;
	};
	const selection = () => screen.getByText( 'Current Selection' ).nextElementSibling.textContent;

	it.each( [
		[ 'month', 'Number of months to show', 'Months from current', 'Current Month -1 month(s)' ],
		[ 'week', 'Number of weeks to show', 'Weeks from current', 'Current Week -1 week(s)' ],
		[ 'day', 'Number of days to show', 'Days from current', 'Current Day -1 day(s)' ],
	] )( 'speaks of the units of a %s', ( viewType, count, offset, current ) => {
		renderControls( { viewType, dateModifier: -1 } );

		expect( screen.getByLabelText( count ) ).toBeTruthy();
		expect( screen.getByLabelText( offset ) ).toBeTruthy();
		expect( selection() ).toBe( current );
	} );

	it( 'names a picked month, and gives any other date as it is', () => {
		renderControls( { selectedDate: '2027-03' } );
		expect( selection() ).toContain( '2027' );
		expect( selection() ).not.toBe( '2027-03' );

		document.body.innerHTML = '';
		renderControls( { selectedDate: 'someday' } );
		expect( selection() ).toBe( 'someday' );
	} );

	it.each( [
		[ 'selected', { hasPostDates: true, postTitle: 'Camp', selectedDate: '2027-03-01' }, 'Camp (2027-03-01)' ],
		[ 'selected', { hasPostDates: true, selectedDate: '2027-03-01' }, '2027-03-01' ],
		[ 'selected', { postId: 5 }, 'Loading event dates…' ],
		[ 'selected', {}, 'No source post selected.' ],
		[ 'context', { hasPostDates: true, postTitle: 'Camp', selectedDate: '2027-03-01' }, 'Camp (2027-03-01)' ],
		[ 'context', { hasPostDates: true, selectedDate: '2027-03-01' }, '2027-03-01' ],
		[ 'context', {}, 'No event dates detected on the current post.' ],
	] )( 'takes its dates from the %s event with %o', ( dateRangeSource, props, expected ) => {
		renderControls( { dateRangeSource, ...props } );

		expect( selection() ).toBe( expected );
		// The event decides the dates, so there is nothing to pick.
		expect( screen.queryByRole( 'button' ) ).toBeNull();
	} );

	it( 'lowers the number of units to what the new view allows', () => {
		const on = renderControls( { unitCount: 12 } );

		fireEvent.change( screen.getByLabelText( 'Calendar View' ), { target: { value: 'week' } } );
		expect( on.onUnitCountChange ).toHaveBeenCalledWith( 5 );
		expect( on.onViewTypeChange ).toHaveBeenCalledWith( 'week' );

		on.onUnitCountChange.mockClear();
		fireEvent.change( screen.getByLabelText( 'Calendar View' ), { target: { value: 'month' } } );
		expect( on.onUnitCountChange ).not.toHaveBeenCalled();
	} );

	it( 'allows no more units than the view does', () => {
		const on = renderControls( { viewType: 'day' } );
		const count = screen.getByLabelText( 'Number of days to show' );

		fireEvent.change( count, { target: { value: '4' } } );
		expect( on.onUnitCountChange ).toHaveBeenLastCalledWith( '4' );
		fireEvent.change( count, { target: { value: '30' } } );
		expect( on.onUnitCountChange ).toHaveBeenLastCalledWith( 7 );
	} );

	it( 'uses the limits the server sends', () => {
		printConfig( { calendarMaxUnits: { month: 6, week: 2, day: 3 } } );

		const on = renderControls( { unitCount: 5 } );

		fireEvent.change( screen.getByLabelText( 'Number of months to show' ), { target: { value: '30' } } );
		expect( on.onUnitCountChange ).toHaveBeenLastCalledWith( 6 );
		fireEvent.change( screen.getByLabelText( 'Calendar View' ), { target: { value: 'week' } } );
		expect( on.onUnitCountChange ).toHaveBeenLastCalledWith( 2 );
	} );

	it( 'treats an unknown view as months', () => {
		const on = renderControls( { viewType: 'year', unitCount: 20 } );

		fireEvent.change( screen.getByLabelText( 'Number of months to show' ), { target: { value: '30' } } );
		expect( on.onUnitCountChange ).toHaveBeenLastCalledWith( 12 );
	} );

	it( 'resets the date, and the offset', () => {
		const picked = renderControls( { selectedDate: '2027-03' } );
		fireEvent.click( screen.getByText( 'Reset to Current' ) );
		expect( picked.onDateChange ).toHaveBeenCalledWith( '' );
		expect( screen.queryByText( 'Reset Offset' ) ).toBeNull();

		const moved = renderControls( { dateModifier: 2 } );
		fireEvent.click( screen.getByText( 'Reset Offset' ) );
		expect( moved.onModifierChange ).toHaveBeenCalledWith( 0 );
	} );

	it( 'offers the time grid only for days and weeks in date order', () => {
		const query = { orderBy: 'datetime' };

		renderControls( { context: { query } } );
		renderControls( { viewType: 'week', context: { query: { orderBy: 'title' } } } );
		renderControls( { viewType: 'week', context: undefined } );
		expect( screen.queryByLabelText( 'Show Time Grid' ) ).toBeNull();

		const on = renderControls( { viewType: 'week', context: { query: { orderby: 'datetime' } } } );
		fireEvent.click( screen.getByLabelText( 'Show Time Grid' ) );
		expect( on.onTimeGridChange ).toHaveBeenCalledWith( true );
	} );
} );
