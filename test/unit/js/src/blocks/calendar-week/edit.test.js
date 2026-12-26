/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { fireEvent, render, screen } from '@testing-library/react';

const mockContexts = [];
const mockBlocks = {};

jest.mock( '@wordpress/block-editor', () => ( {
	BlockContextProvider: ( { value, children } ) => {
		mockContexts.push( value );
		return children;
	},
	InspectorControls: ( { children } ) => <tr><td data-testid="inspector">{ children }</td></tr>,
	useBlockProps: ( props ) => props,
	useInnerBlocksProps: ( props ) => ( { ...props, children: <td data-testid="live" /> } ),
	store: 'core/block-editor',
} ) );
jest.mock( '@wordpress/data', () => ( {
	select: jest.fn(),
	useSelect: ( callback ) => callback( () => ( { getBlocks: ( clientId ) => mockBlocks[ clientId ] ?? [] } ) ),
} ) );
jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );
jest.mock( '@wordpress/components', () => ( {
	PanelBody: ( { title, children } ) => <section aria-label={ title }>{ children }</section>,
	RangeControl: ( { label, value, min, max, onChange } ) => (
		<input
			type="range"
			aria-label={ label }
			value={ value }
			min={ min }
			max={ max }
			onChange={ ( event ) => onChange( Number( event.target.value ) ) }
		/>
	),
} ) );
jest.mock( '@src/components/CalendarDayPreview', () => ( {
	CalendarDayPreview: ( { day, innerBlocks, dayBlockAttributes, onActivateDay, isTimeGrid } ) => (
		<td
			data-testid="preview"
			data-props={ JSON.stringify( { innerBlocks, dayBlockAttributes, isTimeGrid } ) }
		>
			<button onClick={ () => onActivateDay( day.date ) }>{ day.date }</button>
		</td>
	),
} ) );

/**
 * Internal dependencies
 */
import Edit from '@src/blocks/calendar-week/edit';

const WEEK = [
	{ date: '2026-12-15', day: 15, posts: [] },
	{ date: '2026-12-16', day: 16, posts: [ { id: 5 } ], isToday: true, weekday: 'wednesday' },
	{ isEmpty: true, posts: [] },
];

const renderWeek = ( context, props = {} ) =>
	render(
		<table>
			<tbody>
				<Edit attributes={ {} } clientId="week" context={ context } { ...props } />
			</tbody>
		</table>,
	);

describe( 'Calendar Week Edit', () => {
	beforeEach( () => {
		mockContexts.length = 0;
		Object.keys( mockBlocks ).forEach( ( key ) => delete mockBlocks[ key ] );
	} );

	it( 'puts the live day among previews of the others', () => {
		const setActiveDate = jest.fn();

		mockBlocks.week = [ { clientId: 'day', attributes: { backgroundColor: 'accent' } } ];
		mockBlocks.day = [ { name: 'core/paragraph' } ];

		renderWeek( {
			'gatherpress/weekDays': WEEK,
			'gatherpress/activeDate': '2026-12-16',
			'gatherpress/setActiveDate': setActiveDate,
			'gatherpress/weekNumber': 51,
		} );

		expect( screen.getAllByRole( 'cell' ).map( ( cell ) => cell.dataset.testid ) ).toEqual( [ 'preview', 'live', 'preview' ] );
		expect( mockContexts[ 0 ] ).toMatchObject( {
			'gatherpress/dayDate': '2026-12-16',
			'gatherpress/dayNumber': 16,
			'gatherpress/dayPosts': [ { id: 5 } ],
			'gatherpress/isToday': true,
			'gatherpress/isEmpty': false,
			'gatherpress/weekday': 'wednesday',
			'gatherpress/dayStartHour': 8,
			'gatherpress/dayEndHour': 20,
			'gatherpress/enableTimeGrid': false,
		} );
		expect( JSON.parse( screen.getAllByTestId( 'preview' )[ 0 ].dataset.props ) ).toEqual( {
			innerBlocks: [ { name: 'core/paragraph' } ],
			dayBlockAttributes: { backgroundColor: 'accent' },
			isTimeGrid: false,
		} );
		expect( screen.getByRole( 'rowheader' ).textContent ).toBe( 'Week 51' );

		fireEvent.click( screen.getByText( '2026-12-15' ) );
		expect( setActiveDate ).toHaveBeenCalledWith( '2026-12-15' );
	} );

	it( 'gives the live day empty values for what it lacks', () => {
		renderWeek( { 'gatherpress/weekDays': [ {} ], 'gatherpress/activeDate': undefined }, { attributes: undefined } );
		// Without an active date, no day is live.
		expect( mockContexts ).toHaveLength( 0 );
		fireEvent.click( screen.getByRole( 'button' ) );

		renderWeek( { 'gatherpress/weekDays': [ { date: '' } ] } );
		expect( mockContexts[ 0 ] ).toMatchObject( {
			'gatherpress/dayDate': '',
			'gatherpress/dayNumber': 0,
			'gatherpress/dayPosts': [],
			'gatherpress/weekday': '',
		} );
	} );

	it( 'is an empty row outside a calendar', () => {
		renderWeek( undefined );

		expect( screen.getByRole( 'row' ).childElementCount ).toBe( 0 );
		expect( screen.queryByTestId( 'inspector' ) ).toBeNull();
	} );

	describe( 'with a time grid', () => {
		const GRID = {
			'gatherpress/weekDays': WEEK,
			'gatherpress/viewType': 'week',
			'gatherpress/enableTimeGrid': true,
			'gatherpress/timeGridConfig': { slots: [ '9 am', '10 am' ] },
			query: { orderBy: 'datetime' },
		};

		it( 'shows the hours, and lets the organizer change them', () => {
			const setAttributes = jest.fn();

			renderWeek( GRID, { attributes: { dayStartHour: 9, dayEndHour: 17 }, setAttributes } );

			expect( screen.getByText( '10 am' ) ).toBeTruthy();
			expect( screen.getAllByRole( 'row' )[ 1 ].className ).toContain( 'gatherpress--has-time-grid' );

			const [ starts, ends ] = screen.getAllByRole( 'slider' );

			// The day can't end before it starts.
			expect( starts.max ).toBe( '16' );
			expect( ends.min ).toBe( '10' );

			fireEvent.change( starts, { target: { value: '7' } } );
			fireEvent.change( ends, { target: { value: '22' } } );

			expect( setAttributes.mock.calls ).toEqual( [ [ { dayStartHour: 7 } ], [ { dayEndHour: 22 } ] ] );
		} );

		it( 'has no hours before the calendar has built them', () => {
			const { container } = renderWeek( { ...GRID, 'gatherpress/timeGridConfig': undefined } );

			expect( container.querySelector( '.gatherpress-calendar__time-gutter' ).childElementCount ).toBe( 0 );
		} );

		it.each( [
			[ 'a month', { 'gatherpress/viewType': 'month' } ],
			[ 'events not in date order', { query: { orderby: 'title' } } ],
			[ 'the time grid off', { 'gatherpress/enableTimeGrid': false } ],
		] )( 'is off with %s', ( label, context ) => {
			const { container } = renderWeek( { ...GRID, ...context } );

			expect( container.querySelector( '.gatherpress-calendar__time-gutter' ) ).toBeNull();
		} );

		it( 'is on for a day too', () => {
			const { container } = renderWeek( { ...GRID, 'gatherpress/viewType': 'day' } );

			expect( container.querySelector( '.gatherpress-calendar__time-gutter' ) ).not.toBeNull();
		} );
	} );
} );
