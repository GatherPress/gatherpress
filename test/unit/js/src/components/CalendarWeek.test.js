/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { fireEvent, render, screen } from '@testing-library/react';

const mockContexts = [];

jest.mock( '@wordpress/block-editor', () => ( {
	BlockContextProvider: ( { value, children } ) => {
		mockContexts.push( value );
		return children;
	},
	__experimentalUseColorProps: ( { backgroundColor } ) =>
		backgroundColor
			? { className: `has-${ backgroundColor }-background-color`, style: { color: 'red' } }
			: {},
	__experimentalUseBorderProps: () => ( {} ),
	__experimentalGetSpacingClassesAndStyles: () => ( {} ),
	__experimentalGetShadowClassesAndStyles: () => ( {} ),
	__experimentalGetGapCSSValue: ( value, fallback ) => value ?? fallback,
	// Shows each block's name and text, in place of the editor's preview.
	__experimentalUseBlockPreview: ( { blocks, props } ) => ( {
		...props,
		'data-testid': 'preview',
		'data-blocks': JSON.stringify( blocks ),
	} ),
} ) );
jest.mock( '@wordpress/date', () => {
	const pad = ( number ) => String( number ).padStart( 2, '0' );

	return {
		date: () => '2026-12-16',
		dateI18n: ( format, day ) => `${ format }:${ day.getUTCFullYear() }-${ pad( day.getUTCMonth() + 1 ) }-${ pad( day.getUTCDate() ) }`,
		getSettings: () => ( { formats: { date: 'F j, Y' } } ),
	};
} );
jest.mock( '@src/blocks/calendar/utils/day-number', () => ( {
	FALLBACK_BLOCK_GAP: '0.5em',
	getLayoutProps: ( layout ) => ( { className: layout ? 'is-layout-flex' : '', style: {} } ),
	isDayNumberBindingBlock: ( block ) => Boolean( block.attributes?.metadata?.bindings ),
} ) );

/**
 * Internal dependencies
 */
import { CalendarDayPreview } from '@src/components/CalendarDayPreview';
import { CalendarWeek } from '@src/components/CalendarWeek';
import { CalendarWeekPreview } from '@src/components/CalendarWeekPreview';

const dayNumber = ( format ) => ( {
	name: 'core/paragraph',
	attributes: {
		metadata: { name: 'Day Number', bindings: { content: { source: 'gatherpress/calendar', args: { format } } } },
	},
} );
const entries = {
	name: 'gatherpress/calendar-entries',
	innerBlocks: [
		{ name: 'core/post-title' },
		{
			name: 'gatherpress/modal-manager',
			innerBlocks: [ { name: 'gatherpress/event-date' }, { name: 'gatherpress/modal' } ],
		},
	],
};
const day = ( number, extra = {} ) => ( { day: number, date: `2026-12-${ number }`, posts: [], ...extra } );

/**
 * Render a week whose live day is in another week, unless told otherwise.
 *
 * @param {Object} props The week's props.
 *
 * @return {Object} The render result, and the setter for the active date.
 */
const renderWeek = ( props ) => {
	const setActiveDate = jest.fn();
	const result = render(
		<table>
			<tbody>
				<CalendarWeek
					weekIndex={ 2 }
					weekNumber={ 0 }
					activeDate="2026-12-01"
					setActiveDate={ setActiveDate }
					liveWeekChildren={ <tr data-testid="live" /> }
					dayInnerBlocks={ [ dayNumber( '' ), entries ] }
					{ ...props }
				/>
			</tbody>
		</table>,
	);

	return { ...result, setActiveDate };
};

const cells = () => Array.from( document.querySelectorAll( 'td' ) );
const previewOf = ( cell ) => JSON.parse( cell.querySelector( '[data-testid="preview"]' ).dataset.blocks );

describe( 'CalendarWeek', () => {
	beforeEach( () => {
		mockContexts.length = 0;
	} );

	it( 'shows the live blocks in the week with the active day', () => {
		renderWeek( { week: [ day( 15 ), day( 16 ) ], activeDate: '2026-12-16', weekContext: { query: { perPage: 5 } } } );

		expect( screen.getByTestId( 'live' ) ).toBeTruthy();
		expect( cells() ).toHaveLength( 0 );
		expect( mockContexts[ 0 ] ).toMatchObject( {
			query: { perPage: 5 },
			'gatherpress/weekIndex': 2,
			'gatherpress/activeDate': '2026-12-16',
			'gatherpress/numRibbonSlots': 0,
		} );
	} );

	it( 'shows any other week as a preview, whose days open for editing', () => {
		const { setActiveDate } = renderWeek( { week: [ day( 15 ), day( 16 ) ], weekNumber: 51 } );

		expect( screen.queryByTestId( 'live' ) ).toBeNull();
		expect( screen.getByRole( 'rowheader' ).textContent ).toBe( 'Week 51' );

		fireEvent.click( screen.getByRole( 'button', { name: 'Edit F j, Y:2026-12-16' } ) );

		expect( setActiveDate ).toHaveBeenCalledWith( '2026-12-16' );
	} );

	it( 'marks past, current and coming days', () => {
		renderWeek( { week: [ day( 15 ), day( 16 ), day( 17 ) ] } );

		expect( cells().map( ( cell ) => /gatherpress--is-(past|today|future)/.exec( cell.className )[ 1 ] ) ).toEqual( [
			'past',
			'today',
			'future',
		] );
	} );

	it( 'leaves the cells before the first and after the last day of the month empty', () => {
		renderWeek( { week: [ { isEmpty: true }, day( 16 ), { isEmpty: true } ] } );

		expect( cells().map( ( cell ) => cell.childElementCount ) ).toEqual( [ 0, 2, 0 ] );
	} );

	it( 'shows only the day number on a day without events', () => {
		renderWeek( { week: [ day( 15 ), day( 16, { posts: [ { id: 5 } ] } ) ] } );

		expect( previewOf( cells()[ 0 ] ).map( ( { name } ) => name ) ).toEqual( [ 'core/paragraph' ] );
		expect( previewOf( cells()[ 1 ] ).map( ( { name } ) => name ) ).toEqual( [
			'core/paragraph',
			'gatherpress/calendar-entries',
		] );
	} );

	it( 'gives each day its own number, in the block\'s format', () => {
		renderWeek( {
			week: [ day( 15 ), { day: 16, posts: [] }, { posts: [] } ],
			dayInnerBlocks: [ dayNumber( 'jS' ), dayNumber( '' ), dayNumber( undefined ) ],
		} );

		const numbers = cells().map( ( cell ) => previewOf( cell ).map( ( { attributes } ) => attributes.content ) );

		expect( numbers ).toEqual( [ [ 'jS:2026-12-15', '15', '15' ], [ '16', '16', '16' ], [ '', '', '' ] ] );
		expect( previewOf( cells()[ 0 ] )[ 0 ].attributes.metadata ).toEqual( { name: 'Day Number' } );
	} );

	it( 'adds the day number when the template has no block for it', () => {
		renderWeek( { week: [ { day: 16, posts: [] }, {} ], dayInnerBlocks: undefined } );

		expect( cells()[ 0 ].querySelector( '.gatherpress-calendar__day-number' ).textContent ).toBe( '16' );
		expect( cells()[ 0 ].querySelector( '[data-testid="preview"]' ) ).toBeNull();
		expect( screen.getByRole( 'button', { name: 'Edit 16' } ) ).toBeTruthy();
		expect( screen.getByRole( 'button', { name: 'Edit' } ) ).toBeTruthy();
	} );

	it( 'looks like the live week and day', () => {
		renderWeek( {
			week: [ day( 16 ) ],
			numRibbonSlots: 2,
			weekBlockAttributes: { backgroundColor: 'base' },
			dayBlockAttributes: { backgroundColor: 'accent', layout: { type: 'flex' } },
		} );

		const row = document.querySelector( 'tr' );

		expect( row.className ).toBe( 'gatherpress-calendar__week has-base-background-color' );
		expect( row.style.getPropertyValue( '--gatherpress-num-ribbon-slots' ) ).toBe( '2' );
		expect( cells()[ 0 ].className ).toContain( 'has-accent-background-color' );
		expect( screen.getByTestId( 'preview' ).className ).toBe( 'is-layout-flex' );
		expect( screen.getByTestId( 'preview' ).style.gap ).toBe( '0.5em' );
	} );

	it( 'has a column of hours in a time grid', () => {
		renderWeek( {
			week: [ day( 16 ) ],
			timeGridConfig: { enabled: true, slots: [ '8 am', '9 am' ] },
		} );

		const labels = document.querySelectorAll( '.gatherpress-calendar__time-slot-label' );

		expect( Array.from( labels, ( label ) => label.textContent ) ).toEqual( [ '8 am', '9 am' ] );
		expect( document.querySelector( 'tr' ).className ).toContain( 'gatherpress--has-time-grid' );
		expect( screen.getByTestId( 'preview' ).className ).toBe( 'gatherpress-calendar__day-preview' );
	} );

	it( 'has an empty column of hours before the hours are known', () => {
		renderWeek( { week: [ day( 16 ) ], timeGridConfig: { enabled: true } } );

		expect( document.querySelector( '.gatherpress-calendar__time-gutter' ).childElementCount ).toBe( 0 );
	} );
} );

describe( 'the previews without a time grid or ribbon rows', () => {
	it( 'have neither by default', () => {
		const { container } = render(
			<table>
				<tbody>
					<CalendarWeekPreview week={ [ day( 16 ) ] } weekNumber={ 0 } />
					<tr>
						<CalendarDayPreview day={ day( 17 ) } />
					</tr>
				</tbody>
			</table>,
		);

		expect( cells() ).toHaveLength( 2 );
		expect( container.querySelector( '.gatherpress--has-time-grid' ) ).toBeNull();
		expect( cells()[ 1 ].style.getPropertyValue( '--gatherpress-num-ribbon-slots' ) ).toBe( '0' );
	} );
} );

describe( 'an event of several days in a week', () => {
	/**
	 * The entries each day of a rendered week gets.
	 *
	 * @param {Object[]} week  The week.
	 * @param {Object}   props More props.
	 *
	 * @return {Object[]} The first entry of each day with one.
	 */
	const entriesOf = ( week, props = {} ) => {
		mockContexts.length = 0;
		renderWeek( { week, ...props } );

		return mockContexts[ 0 ][ 'gatherpress/weekDays' ].flatMap( ( { posts } ) => posts?.slice( 0, 1 ) ?? [] );
	};
	const part = ( dayIndex, totalDays = 6 ) => ( { posts: [ { id: 5, dayIndex, totalDays } ] } );

	it( 'spans the days left in the week, and says where it goes on', () => {
		expect( entriesOf( [ day( 14, part( 3 ) ), day( 15, part( 4 ) ), day( 16, part( 5 ) ) ] ) ).toEqual( [
			expect.objectContaining( { rowSpan: 3, isContinued: true, isContinues: false } ),
			expect.objectContaining( { rowSpan: 2, isContinued: false, isContinues: false } ),
			expect.objectContaining( { rowSpan: 1, isContinued: false, isContinues: true } ),
		] );
	} );

	it( 'stops where the month does', () => {
		expect( entriesOf( [ { isEmpty: true }, day( 14, part( 3 ) ), day( 15, part( 4 ) ), { isEmpty: true } ] ) ).toEqual( [
			expect.objectContaining( { rowSpan: 2, isContinued: true } ),
			expect.objectContaining( { rowSpan: 1, isContinues: true } ),
		] );
	} );

	it( 'takes one column when it has no number of days, and starts on its first day without a day number', () => {
		expect( entriesOf( [ day( 14, { posts: [ { id: 5 } ] } ), day( 15, part( undefined, 2 ) ), day( 16 ) ] ) ).toEqual( [
			{ id: 5, rowSpan: 1 },
			expect.objectContaining( { rowSpan: 2, isContinued: false, isContinues: false } ),
		] );
	} );

	it( 'shows no date in the Ribbon style, where the entry spans its days', () => {
		const week = [ day( 14, part( 1, 2 ) ), day( 15, { posts: [ { id: 6, isAllDay: true } ] } ), day( 16, { posts: [ { id: 7 } ] } ) ];
		const modalOf = ( cell ) => previewOf( cell )[ 1 ].innerBlocks[ 1 ].innerBlocks.map( ( { name } ) => name );

		renderWeek( { week, dayBlockAttributes: { className: 'is-style-ribbon' } } );

		expect( cells().map( modalOf ) ).toEqual( [
			[ 'gatherpress/modal' ],
			[ 'gatherpress/modal' ],
			[ 'gatherpress/event-date', 'gatherpress/modal' ],
		] );
	} );
} );
