/**
 * External dependencies
 */
import { describe, expect, it } from '@jest/globals';
import { fireEvent, render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';
import 'moment-timezone';

/**
 * Internal dependencies
 */
import EarlierSchedules from '@src/components/RepeatSchedule/EarlierSchedules';

const schedules = [
	{
		frequency: 'WEEKLY',
		interval: 1,
		weekdays: [ 'TU' ],
		starts_on: '2026-11-03',
		ends_on: '2026-11-24',
		times: [ '18:00' ],
		duration: 120,
		venue: '_town-hall',
		venue_name: 'Town Hall',
		is_all_day: false,
		showable: true,
	},
	{
		frequency: null,
		interval: 1,
		weekdays: [],
		starts_on: '2026-10-05',
		ends_on: '2026-10-05',
		times: [ '19:00' ],
		duration: 60,
		is_all_day: false,
		showable: true,
	},
];

describe( 'EarlierSchedules component', () => {
	it( 'shows nothing without earlier schedules', () => {
		const { container, rerender } = render( <EarlierSchedules schedules={ [] } /> );

		expect( container ).toBeEmptyDOMElement();

		rerender( <EarlierSchedules /> );
		expect( container ).toBeEmptyDOMElement();
	} );

	it( 'lists the schedules once opened, in the order given, and closes again', () => {
		render( <EarlierSchedules schedules={ schedules } /> );

		const toggle = screen.getByRole( 'button', { name: 'Earlier schedules (2)' } );

		expect( toggle ).toHaveAttribute( 'aria-expanded', 'false' );
		expect( toggle ).not.toHaveAttribute( 'aria-controls' );
		expect( screen.queryByRole( 'list' ) ).not.toBeInTheDocument();

		fireEvent.click( toggle );

		expect( toggle ).toHaveAttribute( 'aria-expanded', 'true' );
		expect( toggle ).toHaveAttribute( 'aria-controls', screen.getByRole( 'list' ).id );
		// Safari drops the list's own role with its bullets.
		expect( screen.getByRole( 'list' ) ).toHaveAttribute( 'role', 'list' );
		expect( screen.getAllByRole( 'listitem' ).map( ( item ) => item.textContent ) ).toEqual( [
			'November 3, 2026 to November 24, 2026: Every week on Tuesday.6:00 pm, 2 hoursAt Town Hall',
			'October 5, 20267:00 pm, 1 hour',
		] );

		fireEvent.click( toggle );
		expect( screen.queryByRole( 'list' ) ).not.toBeInTheDocument();
	} );
} );
