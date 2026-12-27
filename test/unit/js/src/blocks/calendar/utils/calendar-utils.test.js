/**
 * External dependencies.
 */
import {
	afterEach,
	beforeEach,
	describe,
	expect,
	it,
	jest,
} from '@jest/globals';
import { select } from '@wordpress/data';
import { getSettings, setSettings } from '@wordpress/date';

/**
 * Internal dependencies.
 */
import {
	buildTaxQueryArgs,
	occurrencesById,
	entryKey,
	entryOccurrence,
	expandEventOccurrences,
	generateMonthOptions,
	getColumnsCount,
	getDayNames,
	getPostsPerPage,
	getStartOfWeek,
	getTimeSlotDuration,
	getWeekendDays,
	isWeekendDay,
} from '@src/blocks/calendar/utils/calendar-utils';

// The calendar reads the GatherPress editor settings from the core/editor store.
jest.mock( '@wordpress/data', () => ( { select: jest.fn() } ) );

// source-utils, reached through grid-builder and date-utils, imports the core store.
jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );

const TAXONOMIES = [
	{ slug: 'category', rest_base: 'categories' },
	{ slug: '_gatherpress_venue', rest_base: 'gatherpress_venues' },
];

// The date settings before a test changes them.
const originalDateSettings = getSettings();

/**
 * Make the core/editor store give these GatherPress editor settings.
 *
 * @param {Object|undefined} gatherpress The gatherpress key of the editor settings.
 *
 * @return {void}
 */
const setEditorSettings = ( gatherpress ) => {
	select.mockImplementation( ( storeName ) =>
		'core/editor' === storeName
			? { getEditorSettings: () => ( { gatherpress } ) }
			: undefined,
	);
};

/**
 * Set the start of week in the WordPress date settings.
 *
 * @param {number|undefined} startOfWeek Start of week (0-6).
 *
 * @return {void}
 */
const setDateStartOfWeek = ( startOfWeek ) => {
	setSettings( {
		...originalDateSettings,
		l10n: { ...originalDateSettings.l10n, startOfWeek },
	} );
};

beforeEach( () => {
	// Without a mock implementation, select() gives undefined, as when no
	// core/editor store is registered.
	select.mockReset();
} );

afterEach( () => {
	setSettings( originalDateSettings );
} );

describe( 'buildTaxQueryArgs', () => {
	it( 'maps include and exclude lists to the REST names, as core does', () => {
		expect(
			buildTaxQueryArgs(
				{
					include: { _gatherpress_venue: [ 15 ] },
					exclude: { category: [ 3 ] },
				},
				TAXONOMIES,
			),
		).toEqual( { gatherpress_venues: [ 15 ], categories_exclude: [ 3 ] } );
	} );

	it( 'reads a taxQuery saved before the include and exclude lists', () => {
		expect( buildTaxQueryArgs( { category: [ 3, 4 ] }, TAXONOMIES ) ).toEqual( {
			categories: [ 3, 4 ],
		} );
	} );

	it( 'leaves out unknown taxonomies, empty lists and a missing taxQuery', () => {
		expect(
			buildTaxQueryArgs(
				{ include: { unknown: [ 1 ], category: [] } },
				TAXONOMIES,
			),
		).toEqual( {} );
		expect( buildTaxQueryArgs( { include: { category: [ 3 ] } } ) ).toEqual(
			{},
		);
		expect( buildTaxQueryArgs( undefined, TAXONOMIES ) ).toEqual( {} );
		expect( buildTaxQueryArgs( 'category', TAXONOMIES ) ).toEqual( {} );
	} );

	it( 'reads an exclude list without an include list', () => {
		expect(
			buildTaxQueryArgs( { exclude: { category: [ 7 ] } }, TAXONOMIES ),
		).toEqual( { categories_exclude: [ 7 ] } );
	} );
} );

describe( 'occurrencesById', () => {
	it( 'keys each event\'s occurrences by its ID', () => {
		expect( occurrencesById( [ { id: 5, gatherpress_occurrences: [ { recurrence_id: 'a' } ] }, { id: 6 } ] ) ).toEqual( {
			5: [ { recurrence_id: 'a' } ],
			6: undefined,
		} );
	} );
} );

describe( 'entryKey', () => {
	it( 'keys one occurrence of a series by its event, recurrence ID and timezone', () => {
		const date = ( timezone ) => ( {
			id: 5,
			gatherpress_recurrence_id: '20261216T180000',
			meta: { gatherpress_timezone: timezone },
		} );

		expect( entryKey( date( 'UTC' ), 0 ) ).toBe( '5-20261216T180000-UTC' );
		expect( entryKey( date( 'UTC' ), 0 ) ).not.toBe( entryKey( date( 'Asia/Tokyo' ), 1 ) );
		expect( entryKey( { id: 5, gatherpress_recurrence_id: '20261216' }, 0 ) ).toBe( '5-20261216-' );
	} );

	it( 'keys other entries by their ID or place', () => {
		expect( entryKey( { id: 6 }, 2 ) ).toBe( 6 );
		expect( entryKey( undefined, 2 ) ).toBe( 2 );
	} );
} );

describe( 'entryOccurrence', () => {
	it( 'gives an entry for one occurrence of a series that occurrence', () => {
		const post = {
			id: 5,
			gatherpress_recurrence_id: '20261216T180000',
			meta: {
				gatherpress_datetime_start: '2026-12-16 18:00:00',
				gatherpress_datetime_end: '2026-12-16 19:00:00',
				gatherpress_timezone: 'America/New_York',
			},
		};

		expect( entryOccurrence( post, 5, false ) ).toEqual( {
			post_id: 5,
			recurrence_id: '20261216T180000',
			start: '2026-12-16 18:00:00',
			end: '2026-12-16 19:00:00',
			is_all_day: false,
			timezone: 'America/New_York',
		} );
		expect( entryOccurrence( { gatherpress_recurrence_id: '20261216' }, 5, true ) ).toMatchObject( {
			start: undefined,
			is_all_day: true,
		} );
	} );

	it( 'gives an entry what its occurrence sets for itself', () => {
		const override = { title: 'Holiday special' };

		expect( entryOccurrence( { gatherpress_recurrence_id: '20261216', gatherpress_occurrence_override: override }, 5, false ) ).toMatchObject( {
			post_id: 5,
			override,
		} );
	} );

	it( 'gives an entry the status of its occurrence', () => {
		const entry = { gatherpress_recurrence_id: '20261216', gatherpress_occurrence_status: 'canceled' };

		expect( entryOccurrence( entry, 5, false ).status ).toBe( 'canceled' );
	} );

	it( 'gives other entries no occurrence', () => {
		expect( entryOccurrence( { id: 5 }, 5, false ) ).toBeUndefined();
		expect( entryOccurrence( 5, 5, false ) ).toBeUndefined();
	} );
} );

describe( 'expandEventOccurrences', () => {
	it( 'returns the posts until the occurrences load', () => {
		const posts = [ { id: 1 } ];

		expect( expandEventOccurrences( posts, null ) ).toBe( posts );
	} );

	it( 'gives an event one entry per listed occurrence', () => {
		const post = {
			id: 5,
			meta: { gatherpress_datetime_start: '2026-12-02 18:00:00', gatherpress_is_all_day: false },
		};
		const other = { id: 6 };
		const empty = { id: 7 };
		const expanded = expandEventOccurrences( [ post, other, empty ], {
			5: [
				{ recurrence_id: '20261216T180000', start: '2026-12-16 18:00:00', end: '2026-12-16 19:00:00', is_all_day: false },
				{ recurrence_id: '20261223', start: '2026-12-23 00:00:00', end: '2026-12-23 23:59:59', is_all_day: true, timezone: 'Europe/Paris' },
			],
			7: [],
		} );

		// Two occurrences and the event without a list; an event with an empty list has none to show.
		expect( expanded ).toHaveLength( 3 );
		expect( expanded ).not.toContain( empty );
		expect( expanded[ 1 ] ).toMatchObject( {
			id: 5,
			gatherpress_recurrence_id: '20261223',
			meta: {
				gatherpress_datetime_start: '2026-12-23 00:00:00',
				gatherpress_datetime_end: '2026-12-23 23:59:59',
				gatherpress_is_all_day: true,
				gatherpress_timezone: 'Europe/Paris',
			},
		} );
		expect( expanded[ 0 ] ).not.toHaveProperty( 'gatherpress_occurrence_override' );
		expect( expanded[ 2 ] ).toBe( other );
		expect( post.meta.gatherpress_datetime_start ).toBe( '2026-12-02 18:00:00' );
	} );

	it( 'keeps what an occurrence sets for itself on its entry', () => {
		const override = { title: 'Holiday special', terms: { gatherpress_topic: [ 3 ] } };
		const expanded = expandEventOccurrences( [ { id: 5, meta: {} } ], {
			5: [
				{ recurrence_id: '20261216T180000', start: '2026-12-16 18:00:00', override, status: 'canceled' },
				{ recurrence_id: '20261223T180000', start: '2026-12-23 18:00:00' },
			],
		} );

		expect( expanded[ 0 ].gatherpress_occurrence_override ).toBe( override );
		expect( expanded[ 0 ].gatherpress_occurrence_status ).toBe( 'canceled' );
		expect( expanded[ 1 ] ).not.toHaveProperty( 'gatherpress_occurrence_status' );
		expect( expanded[ 1 ] ).not.toHaveProperty( 'gatherpress_occurrence_override' );
	} );
} );

describe( 'getStartOfWeek', () => {
	it( 'uses the start of week that GatherPress gives the editor', () => {
		setEditorSettings( { startOfWeek: 3 } );

		expect( getStartOfWeek() ).toBe( 3 );
		expect( select ).toHaveBeenCalledWith( 'core/editor' );
	} );

	it( 'keeps Sunday (0) from the editor settings', () => {
		setEditorSettings( { startOfWeek: 0 } );
		setDateStartOfWeek( 5 );

		expect( getStartOfWeek() ).toBe( 0 );
	} );

	it( 'uses the WordPress date settings when the editor has no GatherPress value', () => {
		setDateStartOfWeek( 5 );

		expect( getStartOfWeek() ).toBe( 5 );

		setEditorSettings( {} );

		expect( getStartOfWeek() ).toBe( 5 );
	} );

	it( 'uses Sunday when no setting gives a start of week', () => {
		setDateStartOfWeek( undefined );

		expect( getStartOfWeek() ).toBe( 0 );
	} );
} );

describe( 'getWeekendDays', () => {
	it( 'uses Saturday and Sunday when the editor has no weekend days', () => {
		expect( getWeekendDays() ).toEqual( [ 0, 6 ] );

		setEditorSettings( {} );

		expect( getWeekendDays() ).toEqual( [ 0, 6 ] );
	} );

	it( 'uses the weekend days that GatherPress gives the editor', () => {
		setEditorSettings( { weekendDays: [ 5 ] } );

		expect( getWeekendDays() ).toEqual( [ 5 ] );
	} );

	it( 'ignores weekend days that are not a list', () => {
		setEditorSettings( { weekendDays: '5,6' } );

		expect( getWeekendDays() ).toEqual( [ 0, 6 ] );
	} );
} );

describe( 'isWeekendDay', () => {
	it( 'checks the day against the default weekend', () => {
		expect( isWeekendDay( 0 ) ).toBe( true );
		expect( isWeekendDay( 6 ) ).toBe( true );
		expect( isWeekendDay( 5 ) ).toBe( false );
	} );

	it( 'checks the day against the weekend from the editor settings', () => {
		setEditorSettings( { weekendDays: [ 5, 6 ] } );

		expect( isWeekendDay( 5 ) ).toBe( true );
		expect( isWeekendDay( 6 ) ).toBe( true );
		expect( isWeekendDay( 0 ) ).toBe( false );
	} );
} );

describe( 'getPostsPerPage', () => {
	it( 'uses the positive number that GatherPress gives the editor', () => {
		setEditorSettings( { postsPerPage: 50 } );

		expect( getPostsPerPage() ).toBe( 50 );

		setEditorSettings( { postsPerPage: '120' } );

		expect( getPostsPerPage() ).toBe( 120 );
	} );

	it( 'uses 500 when the editor value is missing, zero, negative or not a number', () => {
		expect( getPostsPerPage() ).toBe( 500 );

		[ undefined, 0, -10, 'many' ].forEach( ( postsPerPage ) => {
			setEditorSettings( { postsPerPage } );

			expect( getPostsPerPage() ).toBe( 500 );
		} );
	} );
} );

describe( 'getTimeSlotDuration', () => {
	it( 'uses the hours per row that GatherPress gives the editor', () => {
		setEditorSettings( { timeSlotDuration: 2 } );

		expect( getTimeSlotDuration() ).toBe( 2 );

		setEditorSettings( { timeSlotDuration: '3' } );

		expect( getTimeSlotDuration() ).toBe( 3 );
	} );

	it( 'cuts a fraction to a whole number, as the PHP (int) cast does', () => {
		setEditorSettings( { timeSlotDuration: 2.7 } );

		expect( getTimeSlotDuration() ).toBe( 2 );
	} );

	it( 'uses 1 when the editor value is missing, below 1 or not a number', () => {
		expect( getTimeSlotDuration() ).toBe( 1 );

		[ undefined, 0, 0.5, -2, 'long' ].forEach( ( timeSlotDuration ) => {
			setEditorSettings( { timeSlotDuration } );

			expect( getTimeSlotDuration() ).toBe( 1 );
		} );
	} );
} );

describe( 'getColumnsCount', () => {
	it( 'gives seven columns to a month by default', () => {
		expect( getColumnsCount() ).toBe( 7 );
		expect( getColumnsCount( 'month', true, 3 ) ).toBe( 7 );
	} );

	it( 'gives a day view one column for each day', () => {
		expect( getColumnsCount( 'day', true, 3 ) ).toBe( 3 );
		expect( getColumnsCount( 'day', false, '2' ) ).toBe( 2 );
	} );

	it( 'gives a day view at least one column', () => {
		expect( getColumnsCount( 'day', true, 0 ) ).toBe( 1 );
		expect( getColumnsCount( 'day', true, 'all' ) ).toBe( 1 );
		expect( getColumnsCount( 'day', true, -2 ) ).toBe( 1 );
	} );

	it( 'leaves out the weekend days when weekends are hidden', () => {
		expect( getColumnsCount( 'month', false ) ).toBe( 5 );
		expect( getColumnsCount( 'week', false ) ).toBe( 5 );

		setEditorSettings( { weekendDays: [ 5 ] } );

		expect( getColumnsCount( 'month', false ) ).toBe( 6 );
	} );

	it( 'adds a time gutter column only to day and week views', () => {
		expect( getColumnsCount( 'week', true, 1, true ) ).toBe( 8 );
		expect( getColumnsCount( 'week', false, 1, true ) ).toBe( 6 );
		expect( getColumnsCount( 'day', true, 3, true ) ).toBe( 4 );
		expect( getColumnsCount( 'month', true, 1, true ) ).toBe( 7 );
	} );
} );

describe( 'getDayNames', () => {
	it( 'starts the week on Sunday by default', () => {
		expect( getDayNames() ).toEqual( [
			'Sun',
			'Mon',
			'Tue',
			'Wed',
			'Thu',
			'Fri',
			'Sat',
		] );
	} );

	it( 'starts the week on the given day', () => {
		expect( getDayNames( 1 ) ).toEqual( [
			'Mon',
			'Tue',
			'Wed',
			'Thu',
			'Fri',
			'Sat',
			'Sun',
		] );
	} );

	it( 'leaves out the weekend days when weekends are hidden', () => {
		expect( getDayNames( 1, false ) ).toEqual( [
			'Mon',
			'Tue',
			'Wed',
			'Thu',
			'Fri',
		] );
	} );

	it( 'leaves out the weekend days from the editor settings', () => {
		setEditorSettings( { weekendDays: [ 5, 6 ] } );

		expect( getDayNames( 6, false ) ).toEqual( [
			'Sun',
			'Mon',
			'Tue',
			'Wed',
			'Thu',
		] );
	} );
} );

describe( 'generateMonthOptions', () => {
	it( 'gives the twelve months with two-digit values and month names', () => {
		const options = generateMonthOptions();

		expect( options ).toHaveLength( 12 );
		expect( options.map( ( option ) => option.value ) ).toEqual( [
			'01',
			'02',
			'03',
			'04',
			'05',
			'06',
			'07',
			'08',
			'09',
			'10',
			'11',
			'12',
		] );
		expect( options[ 0 ] ).toEqual( { value: '01', label: 'January' } );
		expect( options[ 1 ].label ).toBe( 'February' );
		expect( options[ 11 ] ).toEqual( { value: '12', label: 'December' } );
	} );
} );
