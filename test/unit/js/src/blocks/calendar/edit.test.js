/**
 * External dependencies
 */
import { afterEach, beforeEach, describe, expect, it, jest } from '@jest/globals';
import { act, fireEvent, render, screen } from '@testing-library/react';

const mockSelectBlock = jest.fn();
let mockControls;
let mockTable;
let mockTemplate;
let mockSource;
let mockPosts;
let mockDataArgs;

jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );
jest.mock( '@wordpress/data', () => ( {
	select: () => undefined,
	useDispatch: () => ( { selectBlock: mockSelectBlock } ),
} ) );
jest.mock( '@wordpress/components', () => ( {
	PanelBody: ( { children } ) => children,
	Placeholder: ( { instructions } ) => <p>{ instructions }</p>,
	ToggleControl: ( { label, checked, onChange } ) => (
		<input type="checkbox" aria-label={ label } checked={ checked } onChange={ () => onChange( ! checked ) } />
	),
} ) );
jest.mock( '@wordpress/block-editor', () => ( {
	InspectorControls: ( { children } ) => <aside>{ children }</aside>,
	useBlockProps: ( props ) => ( { ...props, 'data-testid': 'calendar' } ),
	useInnerBlocksProps: ( props ) => ( { ...props, children: 'live week' } ),
	store: 'core/block-editor',
	__experimentalGetGapCSSValue: ( gap ) =>
		gap && 'object' === typeof gap ? `${ gap.top } ${ gap.left }` : gap,
} ) );
jest.mock( '@src/blocks/calendar/hooks/use-calendar-sync', () => ( { useCalendarSync: jest.fn() } ) );
jest.mock( '@src/blocks/calendar/hooks/use-calendar-data', () => ( {
	useCalendarData: ( ...args ) => {
		mockDataArgs = args;
		return { posts: mockPosts };
	},
} ) );
jest.mock( '@src/blocks/calendar/hooks/use-calendar-day-template', () => ( { useCalendarDayTemplate: () => mockTemplate } ) );
jest.mock( '@src/blocks/calendar/hooks/use-event-post-types', () => {
	const types = [ { slug: 'gatherpress_event' } ];

	return { useEventPostTypes: () => types };
} );
jest.mock( '@src/blocks/calendar/hooks/use-date-range-source-sync', () => ( {
	useDateRangeSourceSync: ( { attributes } ) => ( {
		sourcePostDates: { postTitle: 'Camp' },
		hasPostDates: false,
		effectiveUnitCount: attributes.unitCount ?? 1,
		effectiveSelectedDate: attributes.selectedDate ?? '',
		effectiveDateModifier: attributes.dateModifier ?? 0,
		hasCurrentSupport: false,
		...mockSource,
	} ),
} ) );
jest.mock( '@src/blocks/calendar/panels/date-controls', () => ( {
	DateControls: ( props ) => {
		mockControls = props;
		return null;
	},
} ) );
jest.mock( '@src/components/CalendarTable', () => ( {
	CalendarTable: ( props ) => {
		mockTable = props;
		return null;
	},
} ) );

/**
 * Internal dependencies
 */
import Edit from '@src/blocks/calendar/edit';

const setAttributes = jest.fn();
const renderCalendar = ( attributes = {}, query = { postType: 'gatherpress_event' } ) =>
	render( <Edit attributes={ attributes } setAttributes={ setAttributes } context={ { query } } clientId="calendar" /> );
const datesOf = ( calendar ) =>
	calendar.weeks
		.flat()
		.filter( ( { date } ) => date )
		.map( ( { date } ) => date );

describe( 'Calendar Edit', () => {
	beforeEach( () => {
		jest.useFakeTimers().setSystemTime( new Date( 2026, 11, 16, 12 ) );
		jest.clearAllMocks();
		mockPosts = [];
		mockSource = {};
		mockTemplate = { dayClientId: 'day', dayInnerBlocks: [], dayBlockAttributes: {}, weekBlockAttributes: {} };
	} );

	afterEach( () => {
		jest.useRealTimers();
	} );

	it( 'asks for a Query Loop around it', () => {
		render( <Edit attributes={ {} } setAttributes={ setAttributes } context={ {} } clientId="calendar" /> );

		expect( screen.getByText( 'This block must be used inside a Query Loop block.' ) ).toBeTruthy();
	} );

	it( 'shows the current month, with today live', () => {
		renderCalendar();

		const dates = datesOf( mockTable.calendar );

		expect( [ dates.length, dates[ 0 ], dates.at( -1 ) ] ).toEqual( [ 31, '2026-12-01', '2026-12-31' ] );
		expect( mockTable.activeDate ).toBe( '2026-12-16' );
		expect( mockTable.captions ).toEqual( [ expect.stringContaining( '2026' ) ] );
		expect( mockTable.showWeekdays ).toBe( true );
		expect( screen.getByTestId( 'calendar' ).className ).toBe( 'gatherpress--is-view-month' );
		expect( mockDataArgs[ 1 ] ).toMatchObject( { startDate: expect.stringContaining( '2026-12-01' ) } );
		expect( mockDataArgs[ 2 ] ).toBe( false );
	} );

	it( 'puts an event on its day', () => {
		mockPosts = [
			{
				id: 5,
				type: 'gatherpress_event',
				meta: { gatherpress_datetime_start: '2026-12-20 18:00:00', gatherpress_datetime_end: '2026-12-20 20:00:00' },
			},
		];
		renderCalendar();

		const busy = mockTable.calendar.weeks.flat().filter( ( { posts } ) => posts.length );

		expect( busy.map( ( { date } ) => date ) ).toEqual( [ '2026-12-20' ] );
	} );

	it( 'names each month of several', () => {
		renderCalendar( { unitCount: 2, selectedDate: '2026-12' } );

		expect( mockTable.captions ).toHaveLength( 2 );
		expect( mockTable.captions[ 1 ] ).toContain( '2027' );
		expect( screen.getByTestId( 'calendar' ).className ).toContain( 'gatherpress--has-multiple-units' );
		expect( screen.getByTestId( 'calendar' ).style.getPropertyValue( '--gatherpress-calendar-units' ) ).toBe( '2' );
	} );

	it( 'makes the day an organizer opens live, and selects it', () => {
		const { rerender } = renderCalendar();

		act( () => mockTable.setActiveDate( '2026-12-20' ) );

		expect( mockTable.activeDate ).toBe( '2026-12-20' );
		expect( mockSelectBlock ).toHaveBeenCalledWith( 'day' );

		// Another month doesn't have that day.
		rerender(
			<Edit
				attributes={ { selectedDate: '2027-03' } }
				setAttributes={ setAttributes }
				context={ { query: {} } }
				clientId="calendar"
			/>,
		);
		expect( mockTable.activeDate ).toBe( '2027-03-01' );
	} );

	it( 'selects nothing while the day block is missing', () => {
		mockTemplate.dayClientId = '';
		renderCalendar();

		act( () => mockTable.setActiveDate( '2026-12-20' ) );

		expect( mockSelectBlock ).not.toHaveBeenCalled();
	} );

	it( 'shows a time grid for a week in date order, with the hours of its blocks', () => {
		mockTemplate.weekBlockAttributes = { dayStartHour: 9, dayEndHour: 12 };
		mockTemplate.dayBlockAttributes = { slotHeight: 60 };
		renderCalendar( { viewType: 'week', enableTimeGrid: true }, { orderBy: 'datetime' } );

		expect( screen.getByTestId( 'calendar' ).className ).toContain( 'gatherpress--has-time-grid' );
		expect( mockTable.timeGridConfig ).toMatchObject( { enabled: true, startHour: 9, endHour: 12 } );
		expect( mockTable.style ).toMatchObject( {
			'--gatherpress-calendar-slot-height': '60px',
			'--gatherpress-total-quarter-slots': 12,
		} );
		expect( mockTable.weekContext[ 'gatherpress/enableTimeGrid' ] ).toBe( true );
		expect( mockTable.captions ).toHaveLength( 1 );
	} );

	it.each( [
		[ 'a month', { viewType: 'month', enableTimeGrid: true }, { orderBy: 'datetime' } ],
		[ 'another order', { viewType: 'day', enableTimeGrid: true }, { orderby: 'title' } ],
		[ 'the time grid off', { viewType: 'day' }, { orderby: 'datetime' } ],
	] )( 'shows no time grid for %s', ( label, attributes, query ) => {
		renderCalendar( attributes, query );

		expect( mockTable.timeGridConfig.enabled ).toBe( false );
		expect( mockTable.style ).not.toHaveProperty( '--gatherpress-calendar-slot-height' );
	} );

	it.each( [
		[ '8px', '8px', '8px' ],
		[ '0', '0', '0px' ],
		[ { top: '4px', left: '6px' }, '4px 6px', '6px' ],
		[ { top: '4px' }, '4px undefined', '1px' ],
		[ undefined, undefined, undefined ],
	] )( 'spaces the days by a block gap of %o', ( blockGap, gap, columnGap ) => {
		renderCalendar( { style: { spacing: { blockGap } } } );

		expect( mockTable.style.gap ).toBe( gap );
		expect( mockTable.style[ '--gatherpress-calendar-column-gap' ] ).toBe( columnGap );
	} );

	describe( 'its settings', () => {
		const saved = ( callback ) => {
			setAttributes.mockClear();
			callback();
			return setAttributes.mock.calls[ 0 ][ 0 ];
		};

		it( 'saves what the date controls change', () => {
			renderCalendar( { dateModifier: 2 } );

			expect( saved( () => mockControls.onViewTypeChange( 'week' ) ) ).toEqual( { viewType: 'week' } );
			expect( saved( () => mockControls.onSourceChange( 'selected' ) ) ).toEqual( { dateRangeSource: 'selected' } );
			expect( saved( () => mockControls.onPostIdChange( 5 ) ) ).toEqual( { postId: 5 } );
			expect( saved( () => mockControls.onTimeGridChange( true ) ) ).toEqual( { enableTimeGrid: true } );
			// A picked date takes the place of the offset.
			expect( saved( () => mockControls.onDateChange( '2027-03' ) ) ).toEqual( { selectedDate: '2027-03', dateModifier: 0 } );
			// The chosen event isn't of the new post type.
			expect( saved( () => mockControls.onPostTypeChange( 'session' ) ) ).toEqual( { sourcePostType: 'session', postId: 0 } );
		} );

		it.each( [ [ '-3', -3 ], [ '', 0 ], [ '-', 0 ] ] )( 'saves an offset of "%s" as %i', ( value, dateModifier ) => {
			renderCalendar();

			expect( saved( () => mockControls.onModifierChange( value ) ) ).toEqual( { dateModifier } );
		} );

		it.each( [ [ '3', 3 ], [ '0', 1 ], [ '', 1 ] ] )( 'saves a count of "%s" as %i', ( value, unitCount ) => {
			renderCalendar();

			expect( saved( () => mockControls.onUnitCountChange( value ) ) ).toEqual( { unitCount } );
		} );

		it( 'shows the range of the event it follows', () => {
			renderCalendar( { selectedDate: '2027-03' } );
			expect( mockControls.selectedDate ).toBe( '2027-03' );

			mockSource = { hasPostDates: true, effectiveSelectedDate: '2027-03-01' };
			renderCalendar( { selectedDate: '2027-03' } );
			expect( mockControls.selectedDate ).toBe( '2027-03-01 – 2027-03-31' );
			expect( mockControls.postTitle ).toBe( 'Camp' );
		} );

		it( 'turns the weekday names, weekends and scheduled posts on and off', () => {
			renderCalendar();

			expect( saved( () => fireEvent.click( screen.getByLabelText( 'Show Weekdays' ) ) ) ).toEqual( { showWeekdays: false } );
			expect( saved( () => fireEvent.click( screen.getByLabelText( 'Show Weekends' ) ) ) ).toEqual( { showWeekends: false } );
			expect( saved( () => fireEvent.click( screen.getByLabelText( 'Show Scheduled Posts' ) ) ) ).toEqual( { showScheduled: true } );
		} );

		it( 'offers no weekends for a single day', () => {
			renderCalendar( { viewType: 'day' } );

			expect( screen.queryByLabelText( 'Show Weekends' ) ).toBeNull();
		} );
	} );
} );
