/**
 * External dependencies
 */
import { render, screen } from '@testing-library/react';
import { describe, expect, it, jest } from '@jest/globals';

/**
 * Internal dependencies
 */
import { CalendarTable } from '@src/components/CalendarTable';

jest.mock( '@src/components/CalendarWeek', () => ( {
	CalendarWeek: ( { numRibbonSlots } ) => (
		<tr data-ribbon-slots={ numRibbonSlots } />
	),
} ) );

/**
 * Returns the ribbon row count each rendered week was given.
 *
 * @param {Object} calendar Calendar data structure.
 *
 * @return {Array<string>} Ribbon row counts in week order.
 */
const renderRibbonSlots = ( calendar ) => {
	const { container } = render( <CalendarTable calendar={ calendar } /> );

	return Array.from(
		container.querySelectorAll( 'tr[data-ribbon-slots]' ),
		( row ) => row.dataset.ribbonSlots,
	);
};

const weeks = [ [], [] ];

describe( 'CalendarTable', () => {
	it( 'gives each week its own ribbon rows', () => {
		expect(
			renderRibbonSlots( {
				units: [
					{
						dayNames: [],
						weeks,
						numRibbonSlots: 2,
						weekRibbonSlots: [ 0, 2 ],
					},
				],
			} ),
		).toEqual( [ '0', '2' ] );
	} );

	it( 'falls back to the unit ribbon rows', () => {
		expect(
			renderRibbonSlots( {
				numRibbonSlots: 3,
				units: [ { dayNames: [], weeks, numRibbonSlots: 1 } ],
			} ),
		).toEqual( [ '1', '1' ] );
	} );

	it( 'falls back to the calendar ribbon rows, then none', () => {
		expect(
			renderRibbonSlots( { dayNames: [], weeks, numRibbonSlots: 3 } ),
		).toEqual( [ '3', '3' ] );
		expect( renderRibbonSlots( { dayNames: [], weeks } ) ).toEqual( [
			'0',
			'0',
		] );
	} );

	it( 'names each table and its days', () => {
		const { container } = render(
			<CalendarTable
				showWeekdays
				captions={ [ 'December 2026' ] }
				calendar={ { units: [ { dayNames: [ 'Mon', 'Tue' ], weeks }, { dayNames: [], weeks: [] } ] } }
			/>,
		);

		expect( screen.getByRole( 'table', { name: 'December 2026' } ) ).toBeTruthy();
		expect( container.querySelectorAll( 'caption' ) ).toHaveLength( 1 );
		expect( screen.getAllByRole( 'columnheader' ).map( ( header ) => header.textContent ) ).toEqual( [ 'Mon', 'Tue' ] );
		expect( container.querySelector( 'thead' ).className ).toBe( '' );
	} );

	it( 'keeps the days for screen readers when they are not shown', () => {
		const { container } = render( <CalendarTable calendar={ { dayNames: [ 'Mon' ], weeks: [] } } /> );

		expect( container.querySelector( 'thead' ).className ).toBe( 'gatherpress--screen-reader-text' );
	} );

	it( 'has headers for the hours and the week numbers when it shows them', () => {
		const { container } = render(
			<CalendarTable
				calendar={ { units: [ { dayNames: [ 'Mon' ], weeks, weekNumbers: [ 50 ] } ] } }
				timeGridConfig={ { enabled: true } }
			/>,
		);

		expect( container.querySelector( 'table' ).className ).toContain( 'gatherpress--has-time-grid' );
		expect( container.querySelectorAll( '.gatherpress-calendar__time-gutter-header' ) ).toHaveLength( 1 );
		expect( Array.from( container.querySelectorAll( 'th' ), ( header ) => header.textContent ) ).toEqual( [ '', 'Week', 'Mon' ] );
	} );
} );
