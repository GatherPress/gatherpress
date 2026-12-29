/**
 * External dependencies
 */
import { describe, expect, it, jest } from '@jest/globals';
import 'moment-timezone';

/**
 * WordPress dependencies
 */
import { useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import {
	dateFieldOrder,
	defaultEndDate,
	defaultPattern,
	earlierTime,
	editablePattern,
	formatDate,
	datesChanged,
	hasStarted,
	intervalLabel,
	listOf,
	matchingChoice,
	maxYear,
	monthlyChoices,
	monthlyLabel,
	onOrdinalWeekday,
	onWeekday,
	repeatField,
	summarize,
	summarizeEarlier,
	timeAndLength,
	toRequest,
	tomorrowIn,
	typedDate,
	useIsStartedSeries,
	weekdayCodes,
	weekdayName,
	weekdayOf,
} from '@src/helpers/repeat';
import { printConfig } from '../../print-config';

// A Proxy replaces only useSelect, since the datetime helpers need the real store.
jest.mock( '@wordpress/data', () => {
	const mockActual = jest.requireActual( '@wordpress/data' );
	const mockHooks = { useSelect: jest.fn() };

	return new Proxy( mockActual, {
		get: ( target, prop ) =>
			prop in mockHooks ? mockHooks[ prop ] : target[ prop ],
	} );
} );

describe( 'repeat helpers', () => {
	it( 'names weekdays and reads a date\'s weekday', () => {
		expect( weekdayName( 'FR' ) ).toBe( 'Friday' );
		expect( weekdayName( 'XX' ) ).toBe( 'XX' );
		expect( weekdayOf( '2026-12-11' ) ).toBe( 'FR' );
		expect( weekdayOf( '2026-12-13 19:00:00' ) ).toBe( 'SU' );
	} );

	it( 'names a weekday as it follows "on"', () => {
		expect( [ 'MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU' ].map( onWeekday ) ).toEqual( [
			'Monday',
			'Tuesday',
			'Wednesday',
			'Thursday',
			'Friday',
			'Saturday',
			'Sunday',
		] );
		expect( onWeekday( 'XX' ) ).toBe( 'XX' );
	} );

	it( 'names a weekday\'s place in its month as it follows "on"', () => {
		expect( [ 1, 2, 3, 4, -1 ].map( ( place ) => onOrdinalWeekday( place, 'FR' ) ) ).toEqual( [
			'the first Friday',
			'the second Friday',
			'the third Friday',
			'the fourth Friday',
			'the last Friday',
		] );
		expect( [ 'MO', 'TU', 'WE', 'TH', 'SA', 'SU' ].map( ( code ) => onOrdinalWeekday( 2, code ) ) ).toEqual( [
			'the second Monday',
			'the second Tuesday',
			'the second Wednesday',
			'the second Thursday',
			'the second Saturday',
			'the second Sunday',
		] );
		expect( onOrdinalWeekday( 5, 'FR' ) ).toBe( '' );
	} );

	it( 'labels a monthly choice from its own day', () => {
		expect( monthlyLabel( { month_day: 11 } ) ).toBe( 'On day 11' );
		expect( monthlyLabel( { ordinal_weekday: [ -1, 'TU' ] } ) ).toBe( 'On the last Tuesday' );
		expect( monthlyLabel( null ) ).toBe( 'On day 1' );
	} );

	it( 'offers the monthly choices a date allows', () => {
		// Friday, December 11, 2026 is the second Friday.
		expect( monthlyChoices( '2026-12-11' ).map( ( c ) => c.label ) ).toEqual( [
			'On day 11',
			'On the second Friday',
		] );

		// Thursday, December 31, 2026 is the fifth Thursday, so only "last".
		expect( monthlyChoices( '2026-12-31' ).map( ( c ) => c.value ) ).toEqual( [ 'day', 'last' ] );

		// Thursday, February 25, 2027 is the fourth and the last Thursday.
		const both = monthlyChoices( '2027-02-25' );

		expect( both.map( ( c ) => c.value ) ).toEqual( [ 'day', 'weekday', 'last' ] );
		expect( both[ 1 ].pattern ).toEqual( { month_day: null, ordinal_weekday: [ 4, 'TH' ] } );
		expect( both[ 2 ].pattern ).toEqual( { month_day: null, ordinal_weekday: [ -1, 'TH' ] } );
	} );

	it( 'finds which of a date\'s choices a pattern is', () => {
		const choices = monthlyChoices( '2026-12-11' );

		expect( matchingChoice( choices, { month_day: 11, ordinal_weekday: null } ) ).toBe( 'day' );
		expect( matchingChoice( choices, { ordinal_weekday: [ 2, 'FR' ] } ) ).toBe( 'weekday' );
		expect( matchingChoice( choices, { month_day: 29 } ) ).toBeNull();
	} );

	it( 'builds a pattern\'s defaults and an end date', () => {
		expect( defaultPattern( 'WEEKLY', '2026-12-11' ).weekdays ).toEqual( [ 'FR' ] );
		expect( defaultPattern( 'MONTHLY', '2026-12-11' ).month_day ).toBe( 11 );
		expect( defaultPattern( 'DAILY', '2026-12-11' ) ).toEqual( {
			frequency: 'DAILY',
			interval: 1,
			weekdays: [],
			month_day: null,
			ordinal_weekday: null,
			ends_on: null,
		} );
		expect( defaultEndDate( '2026-12-11 19:00:00' ) ).toBe( '2027-03-11' );
	} );

	it( 'reads the editable parts of a pattern the field described', () => {
		expect( editablePattern( null ) ).toBeNull();
		expect( editablePattern( { frequency: null } ) ).toBeNull();
		expect( editablePattern( { frequency: 'DAILY' } ) ).toEqual( {
			frequency: 'DAILY',
			interval: 1,
			weekdays: [],
			month_day: null,
			ordinal_weekday: null,
			ends_on: null,
		} );
		expect(
			editablePattern( {
				frequency: 'WEEKLY',
				interval: 2,
				weekdays: [ 'MO' ],
				ends_on: '2027-03-01',
				times: [ '19:00' ],
				duration: 90,
				starts_on: '2026-12-07',
			} ),
		).toEqual( {
			frequency: 'WEEKLY',
			interval: 2,
			weekdays: [ 'MO' ],
			month_day: null,
			ordinal_weekday: null,
			ends_on: '2027-03-01',
			times: [ '19:00' ],
			duration: 90,
		} );
		// A zero length is kept; a missing one is left out.
		expect( editablePattern( { frequency: 'DAILY', duration: 0 } ).duration ).toBe( 0 );
		expect( editablePattern( { frequency: 'DAILY', duration: null } ) ).not.toHaveProperty( 'duration' );
		expect( editablePattern( { frequency: 'DAILY', venue: 8, venue_name: 'Park' } ).venue ).toBe( 8 );
		expect( editablePattern( { frequency: 'DAILY', venue: 0 } ) ).not.toHaveProperty( 'venue' );
	} );

	it( 'labels the interval field for each frequency', () => {
		expect( [ 'DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY' ].map( intervalLabel ) ).toEqual( [
			'Every how many days',
			'Every how many weeks',
			'Every how many months',
			'Every how many years',
		] );
	} );

	it( 'gives a pattern\'s time with its preset length or its end', () => {
		expect( timeAndLength( { times: [ '19:00' ], duration: 90 } ) ).toBe( '7:00 pm, 1.5 hours' );
		expect( timeAndLength( { times: [ '09:05' ], duration: 45 } ) ).toBe( '9:05 am to 9:50 am' );
		expect( timeAndLength( { times: [ '19:00' ], duration: 360 } ) ).toBe( '7:00 pm to 1:00 am, 1 day later' );
		expect( timeAndLength( { times: [ '19:00' ], duration: 2880 } ) ).toBe( '7:00 pm to 7:00 pm, 2 days later' );
		expect( timeAndLength( { times: [ '19:00' ], duration: 0 } ) ).toBe( '7:00 pm' );
		expect( timeAndLength( { times: [ '19:00' ] } ) ).toBe( '7:00 pm' );
		expect( timeAndLength( {} ) ).toBe( '' );
	} );

	it( 'summarizes each frequency in whole sentences, singular and plural', () => {
		const cases = [
			[ null, 'Does not repeat.' ],
			[ { frequency: 'DAILY' }, 'Every day.' ],
			[ { frequency: 'DAILY', interval: 3 }, 'Every 3 days.' ],
			[ { frequency: 'WEEKLY' }, 'Every week.' ],
			[ { frequency: 'WEEKLY', interval: 2 }, 'Every 2 weeks.' ],
			[ { frequency: 'WEEKLY', weekdays: [ 'MO' ] }, 'Every week on Monday.' ],
			[
				{ frequency: 'WEEKLY', interval: 2, weekdays: [ 'MO', 'WE', 'FR' ] },
				'Every 2 weeks on Monday, Wednesday and Friday.',
			],
			[ { frequency: 'MONTHLY', ordinal_weekday: [ 2, 'FR' ] }, 'Every month on the second Friday.' ],
			[
				{ frequency: 'MONTHLY', interval: 2, ordinal_weekday: [ -1, 'TU' ] },
				'Every 2 months on the last Tuesday.',
			],
			[ { frequency: 'MONTHLY', month_day: 31 }, 'Every month on day 31.' ],
			[ { frequency: 'MONTHLY', interval: 3, month_day: 1 }, 'Every 3 months on day 1.' ],
			[ { frequency: 'MONTHLY', ordinal_weekday: [ 9, 'FR' ] }, 'Every month.' ],
			[ { frequency: 'MONTHLY', interval: 6 }, 'Every 6 months.' ],
			[ { frequency: 'YEARLY' }, 'Every year.' ],
			[ { frequency: 'YEARLY', interval: 2 }, 'Every 2 years.' ],
		];

		cases.forEach( ( [ pattern, sentence ] ) => expect( summarize( pattern ) ).toBe( sentence ) );
		expect( summarize( { frequency: 'YEARLY', ends_on: '2030-12-11' } ) ).toMatch( /^Every year, until .+\.$/ );
		expect( formatDate( '2030-12-11' ) ).toContain( '2030' );
	} );

	it( 'formats a rule date as its calendar day, whatever the browser\'s timezone', () => {
		expect( formatDate( '2027-03-01' ) ).toBe( 'March 1, 2027' );
	} );

	it( 'orders a date\'s fields as a date format does', () => {
		expect( dateFieldOrder( 'F j, Y' ) ).toEqual( [ 'month', 'day', 'year' ] );
		expect( dateFieldOrder( 'Y-m-d' ) ).toEqual( [ 'year', 'month', 'day' ] );
		expect( dateFieldOrder( 'd/m/Y' ) ).toEqual( [ 'day', 'month', 'year' ] );
		expect( dateFieldOrder( 'n/j/y' ) ).toEqual( [ 'month', 'day', 'year' ] );
		// An escaped letter is text: "\\d\\e" here is the word "de", not a day.
		expect( dateFieldOrder( 'Y \\d\\e F j' ) ).toEqual( [ 'year', 'month', 'day' ] );
		// A part the format leaves out comes last, and parts left out together keep their usual order.
		expect( dateFieldOrder( 'F Y' ) ).toEqual( [ 'month', 'year', 'day' ] );
		expect( dateFieldOrder( 'Y' ) ).toEqual( [ 'year', 'day', 'month' ] );
		expect( dateFieldOrder( '' ) ).toEqual( [ 'day', 'month', 'year' ] );
	} );

	it( 'makes a date of a typed day, month and year', () => {
		expect( typedDate( { day: 5, month: 3, year: 2029 } ) ).toBe( '2029-03-05' );
		expect( typedDate( { day: 31, month: 12, year: 9000 } ) ).toBe( '9000-12-31' );
		// A year before 1000 is the year typed, not one in the 1900s.
		expect( typedDate( { day: 1, month: 1, year: 29 } ) ).toBe( '0029-01-01' );
		// A day past the month's end is its last day.
		expect( typedDate( { day: 31, month: 2, year: 2028 } ) ).toBe( '2028-02-29' );
		expect( typedDate( { day: 31, month: 2, year: 2029 } ) ).toBe( '2029-02-28' );
		expect( typedDate( { day: 99, month: 4, year: 2029 } ) ).toBe( '2029-04-30' );
	} );

	it( 'makes no date of parts that are missing or out of range', () => {
		expect( typedDate( { day: NaN, month: 3, year: 2029 } ) ).toBeNull();
		expect( typedDate( { day: 5, month: NaN, year: 2029 } ) ).toBeNull();
		expect( typedDate( { day: 5, month: 3, year: NaN } ) ).toBeNull();
		expect( typedDate( { day: 1.5, month: 3, year: 2029 } ) ).toBeNull();
		expect( typedDate( { day: 0, month: 3, year: 2029 } ) ).toBeNull();
		expect( typedDate( { day: 5, month: 0, year: 2029 } ) ).toBeNull();
		expect( typedDate( { day: 5, month: 13, year: 2029 } ) ).toBeNull();
		expect( typedDate( { day: 5, month: 3, year: 0 } ) ).toBeNull();
		expect( typedDate( { day: 5, month: 3, year: 10000 } ) ).toBeNull();
	} );

	it( 'makes no date past the latest year the server allows', () => {
		printConfig( { repeatMaxYear: 8000 } );

		expect( maxYear() ).toBe( 8000 );
		expect( typedDate( { day: 31, month: 12, year: 8000 } ) ).toBe( '8000-12-31' );
		expect( typedDate( { day: 1, month: 1, year: 8001 } ) ).toBeNull();
	} );

	it( 'has the same latest year without the server\'s value', () => {
		expect( maxYear() ).toBe( 9000 );
		expect( typedDate( { day: 1, month: 1, year: 9001 } ) ).toBeNull();
	} );

	it( 'reads weekdays, statuses and the field the server sends', () => {
		const past = JSON.stringify( { dateTimeStart: '2020-01-10 19:00:00', timezone: 'UTC' } );

		printConfig( {
			repeatField: 'other_field',
			repeatPublishedStatuses: [ 'live' ],
			repeatWeekdays: [ '1', '2', '3', '4', '5', '6', '7' ],
		} );

		expect( repeatField() ).toBe( 'other_field' );
		expect( hasStarted( 'live', past ) ).toBe( true );
		expect( hasStarted( 'publish', past ) ).toBe( false );
		expect( weekdayName( '5' ) ).toBe( 'Friday' );
		expect( weekdayOf( '2026-12-11' ) ).toBe( '5' );
	} );

	it( 'has the same weekdays, statuses and field without the server\'s values', () => {
		const past = JSON.stringify( { dateTimeStart: '2020-01-10 19:00:00', timezone: 'UTC' } );

		expect( repeatField() ).toBe( 'gatherpress_repeat' );
		expect( hasStarted( 'publish', past ) ).toBe( true );
		expect( hasStarted( 'private', past ) ).toBe( true );
		expect( hasStarted( 'draft', past ) ).toBe( false );
		expect( weekdayCodes() ).toEqual( [ 'MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU' ] );
	} );

	it( 'joins a list for a sentence', () => {
		expect( listOf( [] ) ).toBe( '' );
		expect( listOf( [ 'Monday' ] ) ).toBe( 'Monday' );
		expect( listOf( [ 'Monday', 'Friday' ] ) ).toBe( 'Monday and Friday' );
		expect( listOf( [ 'Monday', 'Wednesday', 'Friday' ] ) ).toBe( 'Monday, Wednesday and Friday' );
	} );

	it( 'finds tomorrow in a named zone or a manual offset', () => {
		// 03:00 UTC on December 7 is still December 6 in New York, and noon on December 7 at +10:00.
		jest.useFakeTimers( { now: new Date( '2026-12-07T03:00:00Z' ), doNotFake: [ 'nextTick', 'setTimeout' ] } );

		try {
			expect( tomorrowIn( 'America/New_York' ) ).toBe( '2026-12-07' );
			expect( tomorrowIn( '+10:00' ) ).toBe( '2026-12-08' );
		} finally {
			jest.useRealTimers();
		}
	} );

	it( 'tells whether a saved event has started', () => {
		const past = JSON.stringify( { dateTimeStart: '2020-01-10 19:00:00', timezone: 'UTC' } );
		const future = JSON.stringify( { dateTimeStart: '2099-01-10 19:00:00', timezone: 'UTC' } );

		expect( hasStarted( 'publish', past ) ).toBe( true );
		expect( hasStarted( 'private', past ) ).toBe( true );
		expect( hasStarted( 'draft', past ) ).toBe( false );
		expect( hasStarted( 'publish', future ) ).toBe( false );
		expect( hasStarted( 'publish', '{not json' ) ).toBe( false );
		expect( hasStarted( 'publish', '' ) ).toBe( false );
		expect( hasStarted( 'publish', JSON.stringify( { dateTimeStart: '2020-01-10 19:00:00' } ) ) ).toBe( true );
	} );

	it( 'tells whether the edited dates differ from the saved ones', () => {
		const saved = JSON.stringify( { dateTimeStart: '2099-01-10 19:00:00', dateTimeEnd: '2099-01-10 20:00:00', timezone: 'UTC' } );
		const edit = ( changes ) => JSON.stringify( { ...JSON.parse( saved ), ...changes } );

		expect( datesChanged( saved, edit( { dateTimeStart: '2099-01-11 19:00:00' } ) ) ).toBe( true );
		expect( datesChanged( saved, edit( { dateTimeEnd: '2099-01-10 21:00:00' } ) ) ).toBe( true );
		expect( datesChanged( saved, edit( { timezone: 'Asia/Tokyo' } ) ) ).toBe( true );
		// The same dates written in another form, or with other keys, aren't a change.
		expect(
			datesChanged( saved, JSON.stringify( { timezone: 'UTC', dateTimeEnd: '2099-01-10 20:00:00', dateTimeStart: '2099-01-10 19:00:00', other: 1 } ) ),
		).toBe( false );
		expect( datesChanged( saved, saved ) ).toBe( false );
		expect( datesChanged( undefined, saved ) ).toBe( false );
		expect( datesChanged( saved, undefined ) ).toBe( false );
		expect( datesChanged( saved, '{not json' ) ).toBe( false );
		expect( datesChanged( saved, 'null' ) ).toBe( true );
	} );

	it( 'builds the field value to save', () => {
		const timed = { frequency: 'DAILY', times: [ '20:00' ], duration: 60 };

		expect( toRequest( null ) ).toEqual( { pattern: null } );
		expect( toRequest( null, { rsvps: { default: 'next' } } ) ).toEqual( {
			pattern: null,
			rsvps: { default: 'next' },
		} );
		expect( toRequest( timed ) ).toEqual( { pattern: { frequency: 'DAILY' } } );
		expect( toRequest( timed, { from: '2027-01-01' } ) ).toEqual( { pattern: timed, from: '2027-01-01' } );
		expect( toRequest( timed, { from: '2027-01-01', cancel: true } ) ).toEqual( {
			pattern: timed,
			from: '2027-01-01',
			scheduled: null,
		} );
	} );

	it( 'sums up an earlier schedule with its dates', () => {
		const weekly = { frequency: 'WEEKLY', interval: 1, weekdays: [ 'MO' ], starts_on: '2026-11-02', ends_on: '2026-11-30' };

		expect( summarizeEarlier( weekly ) ).toBe( 'November 2, 2026 to November 30, 2026: Every week on Monday.' );
		// Changed after its first occurrence.
		expect( summarizeEarlier( { ...weekly, ends_on: '2026-11-02' } ) ).toBe( 'November 2, 2026: Every week on Monday.' );
		// An event that didn't repeat at first.
		expect( summarizeEarlier( { frequency: null, starts_on: '2026-11-02', ends_on: '2026-11-02' } ) ).toBe(
			'November 2, 2026',
		);
	} );

	it( 'gives an earlier schedule\'s time, or what stands in for it', () => {
		const timed = { times: [ '19:00' ], duration: 60, is_all_day: false, showable: true };

		expect( earlierTime( timed ) ).toBe( '7:00 pm, 1 hour' );
		expect( earlierTime( { ...timed, times: [], is_all_day: true } ) ).toBe( 'All day' );
		expect( earlierTime( { is_all_day: true, duration: 1440 } ) ).toBe( 'All day' );
		expect( earlierTime( { is_all_day: true, duration: 2880 } ) ).toBe( 'All day, 2 days' );
		expect( earlierTime( { is_all_day: true } ) ).toBe( 'All day' );
		expect( earlierTime( { ...timed, times: [ '09:00', '19:00' ], showable: false } ) ).toBe(
			'Its times can\'t be shown here.',
		);
	} );

	it( 'tells whether the edited event is a started series', () => {
		const past = JSON.stringify( { dateTimeStart: '2020-01-10 19:00:00', timezone: 'UTC' } );
		const editor = ( current, edited = {} ) => ( {
			getCurrentPostAttribute: ( key ) => current[ key ],
			getEditedPostAttribute: ( key ) => edited[ key ],
		} );
		const started = { status: 'publish', meta: { gatherpress_datetime: past } };

		useSelect.mockImplementation( ( callback ) =>
			callback( () => editor( { ...started, [ repeatField() ]: { pattern: { frequency: 'WEEKLY' } } } ) ),
		);
		expect( useIsStartedSeries() ).toBe( true );

		useSelect.mockImplementation( ( callback ) =>
			callback( () => editor( started, { [ repeatField() ]: { pattern: { frequency: 'DAILY' } } } ) ),
		);
		expect( useIsStartedSeries() ).toBe( true );

		useSelect.mockImplementation( ( callback ) => callback( () => editor( started ) ) );
		expect( useIsStartedSeries() ).toBe( false );

		useSelect.mockImplementation( ( callback ) => callback( () => ( {} ) ) );
		expect( useIsStartedSeries() ).toBe( false );
	} );
} );
