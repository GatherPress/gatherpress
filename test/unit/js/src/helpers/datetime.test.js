/**
 * External dependencies
 */
import { expect, test, jest, describe, beforeEach, afterEach } from '@jest/globals';
import 'moment-timezone';
import { addFilter, removeFilter } from '@wordpress/hooks';

/**
 * Mock @wordpress/data and @wordpress/core-data.
 *
 * Uses global.__gpDatetime as a mutable state holder so tests can
 * configure what select('gatherpress/datetime') returns.
 * Initialized inside the factory (which runs before module-level code)
 * to avoid hoisting issues.
 */
jest.mock( '@wordpress/data', () => {
	global.__gpDatetime = global.__gpDatetime || {
		dateTimeStart: '',
		dateTimeEnd: '',
		timezone: '',
		duration: null,
	};

	const mockSelect = jest.fn( ( storeName ) => {
		if ( 'gatherpress/datetime' === storeName ) {
			return {
				getDateTimeStart: () => global.__gpDatetime.dateTimeStart,
				getDateTimeEnd: () => global.__gpDatetime.dateTimeEnd,
				getTimezone: () => global.__gpDatetime.timezone,
				getDuration: () => global.__gpDatetime.duration,
			};
		}
		return {};
	} );

	return {
		select: mockSelect,
		// Run the user's mapSelect synchronously against our mocked
		// `select` so hooks like `useMatchedDuration` resolve to their
		// real values in tests without needing React infrastructure.
		useSelect: jest.fn( ( mapSelect ) => mapSelect( mockSelect ) ),
		dispatch: jest.fn(),
		subscribe: jest.fn(),
		createReduxStore: jest.fn(),
		register: jest.fn(),
		createSelector: jest.fn( ( fn ) => fn ),
	};
} );

// Stub `useMemo` to just invoke the factory — we don't need memoization
// semantics in unit tests, only the result.
jest.mock( '@wordpress/element', () => {
	const actual = jest.requireActual( '@wordpress/element' );
	return {
		...actual,
		useMemo: jest.fn( ( factory ) => factory() ),
	};
} );

jest.mock( '@wordpress/core-data', () => ( {
	store: 'core',
} ) );

/**
 * Internal dependencies
 */
import { getFromConfig, getFromSettings } from '@src/helpers/editor-settings';

jest.mock( '@src/helpers/editor-settings', () => ( {
	getFromSettings: jest.fn(),
	getFromConfig: jest.fn(),
} ) );

jest.mock( '@src/helpers/editor', () => ( {
	enableSave: jest.fn(),
} ) );

import {
	convertPHPToMomentFormat,
	createMomentWithTimezone,
	dateTimeLabelFormat,
	dateTimeOffset,
	dateTimePreview,
	defaultDateTimeEnd,
	defaultDateTimeStart,
	findMatchedDuration,
	getDateTimeEnd,
	getDateTimeOffset,
	getDefaultDuration,
	getDateTimeStart,
	getTimezone,
	getUtcOffset,
	isManualOffset,
	maybeConvertUtcOffsetForDatabase,
	maybeConvertUtcOffsetForDisplay,
	maybeConvertUtcOffsetForSelect,
	removeNonTimePHPFormatChars,
	removeTimePHPFormatChars,
	tokenizePHPDateFormat,
	updateDateTimeEnd,
	updateDateTimeStart,
	useMatchedDuration,
	dateLabelFormat,
	getTimeOfDay,
	toDayEnd,
	toDayStart,
	validateDateTimeEnd,
	validateDateTimeStart,
	withTimeOfDay,
} from '@src/helpers/datetime';
import { TEMPLATE as DATE_TEMPLATE } from '@src/blocks/occurrence-template/template';

/**
 * Coverage for dateTimeLabelFormat.
 */
test( 'dateTimeLabelFormat returns correct format', () => {
	getFromSettings.mockImplementation( ( key ) => {
		const settings = {
			dateFormat: 'F j, Y',
			timeFormat: 'g:i a',
		};
		return settings[ key ];
	} );

	expect( dateTimeLabelFormat() ).toBe( 'MMMM D, YYYY h:mm a' );
} );

/**
 * Coverage for getTimeZone.
 */
test( 'getTimeZone returns set timezone', () => {
	global.__gpDatetime = {
		timezone: 'America/New_York',
		dateTimeStart: '',
		dateTimeEnd: '',
	};

	expect( getTimezone() ).toBe( 'America/New_York' );
} );

test( 'getTimeZone returns GMT when timezone is not set', () => {
	global.__gpDatetime = {
		timezone: '',
		dateTimeStart: '',
		dateTimeEnd: '',
	};

	expect( getTimezone() ).toBe( 'GMT' );
} );

test( 'getTimeZone returns manual offset as-is', () => {
	global.__gpDatetime = {
		timezone: '+05:30',
		dateTimeStart: '',
		dateTimeEnd: '',
	};

	expect( getTimezone() ).toBe( '+05:30' );
} );

test( 'getTimeZone handles various manual offsets', () => {
	const offsets = [ '+00:00', '-12:00', '+14:00', '-05:30', '+08:45' ];

	offsets.forEach( ( offset ) => {
		global.__gpDatetime = {
			timezone: offset,
			dateTimeStart: '',
			dateTimeEnd: '',
		};

		expect( getTimezone() ).toBe( offset );
	} );
} );

/**
 * Coverage for isManualOffset.
 */
describe( 'isManualOffset', () => {
	test( 'detects positive manual offset strings', () => {
		expect( isManualOffset( '+00:00' ) ).toBe( true );
		expect( isManualOffset( '+05:30' ) ).toBe( true );
		expect( isManualOffset( '+12:00' ) ).toBe( true );
		expect( isManualOffset( '+14:00' ) ).toBe( true );
	} );

	test( 'detects negative manual offset strings', () => {
		expect( isManualOffset( '-00:00' ) ).toBe( true );
		expect( isManualOffset( '-05:00' ) ).toBe( true );
		expect( isManualOffset( '-12:00' ) ).toBe( true );
	} );

	test( 'rejects IANA timezone identifiers', () => {
		expect( isManualOffset( 'America/New_York' ) ).toBe( false );
		expect( isManualOffset( 'Europe/London' ) ).toBe( false );
		expect( isManualOffset( 'Asia/Kolkata' ) ).toBe( false );
		expect( isManualOffset( 'UTC' ) ).toBe( false );
		expect( isManualOffset( 'GMT' ) ).toBe( false );
	} );

	test( 'rejects invalid offset formats', () => {
		expect( isManualOffset( 'UTC+5' ) ).toBe( false );
		expect( isManualOffset( '+5:30' ) ).toBe( false );
		expect( isManualOffset( '+530' ) ).toBe( false );
		expect( isManualOffset( '' ) ).toBe( false );
	} );
} );

/**
 * Coverage for createMomentWithTimezone.
 */
describe( 'createMomentWithTimezone', () => {
	test( 'handles manual offsets correctly', () => {
		const datetime = '2024-01-15 14:30:00';

		// Test various manual offsets.
		const result1 = createMomentWithTimezone( datetime, '+00:00' );
		expect( result1.format( 'YYYY-MM-DD HH:mm:ss' ) ).toBe( datetime );

		const result2 = createMomentWithTimezone( datetime, '+05:30' );
		expect( result2.format( 'YYYY-MM-DD HH:mm:ss' ) ).toBe( datetime );

		const result3 = createMomentWithTimezone( datetime, '-08:00' );
		expect( result3.format( 'YYYY-MM-DD HH:mm:ss' ) ).toBe( datetime );
	} );

	test( 'handles IANA timezone identifiers correctly', () => {
		const datetime = '2024-01-15 14:30:00';

		const result1 = createMomentWithTimezone( datetime, 'America/New_York' );
		expect( result1.format( 'YYYY-MM-DD HH:mm:ss' ) ).toBe( datetime );

		const result2 = createMomentWithTimezone( datetime, 'UTC' );
		expect( result2.format( 'YYYY-MM-DD HH:mm:ss' ) ).toBe( datetime );
	} );

	test( 'correctly applies manual offset for time calculations', () => {
		const datetime = '2024-01-15 12:00:00';

		// Create moment with +05:30 offset.
		const result = createMomentWithTimezone( datetime, '+05:30' );

		// Add 2 hours.
		result.add( 2, 'hours' );

		expect( result.format( 'YYYY-MM-DD HH:mm:ss' ) ).toBe( '2024-01-15 14:00:00' );
	} );

	test( 'handles various manual offset values from dropdown', () => {
		const datetime = '2024-01-15 12:00:00';

		// Test offsets that appear in the manual offset dropdown.
		const offsets = [
			'-12:00', // UTC-12
			'-11:30', // UTC-11.5
			'-11:00', // UTC-11
			'-05:00', // UTC-5
			'+00:00', // UTC+0
			'+05:30', // UTC+5.5 (India)
			'+05:45', // UTC+5.75 (Nepal)
			'+08:45', // UTC+8.75 (Eucla)
			'+12:00', // UTC+12
			'+12:45', // UTC+12.75 (Chatham Islands)
			'+13:00', // UTC+13
			'+14:00', // UTC+14
		];

		offsets.forEach( ( offset ) => {
			const result = createMomentWithTimezone( datetime, offset );
			expect( result.format( 'YYYY-MM-DD HH:mm:ss' ) ).toBe( datetime );
		} );
	} );
} );

/**
 * Coverage for getUtcOffset.
 */
test( 'getUtcOffset returns empty when not GMT', () => {
	global.__gpDatetime = {
		timezone: 'America/New_York',
		dateTimeStart: '',
		dateTimeEnd: '',
	};

	expect( getUtcOffset() ).toBe( '' );
} );

test( 'getUtcOffset returns offset in proper display format when timezone is GMT', () => {
	global.__gpDatetime = {
		timezone: '+02:00',
		dateTimeStart: '',
		dateTimeEnd: '',
	};

	// getUtcOffset only returns a value when getTimezone returns 'GMT'.
	// Since '+02:00' is a valid manual offset, getTimezone returns it as-is, not 'GMT'.
	// Therefore, getUtcOffset returns an empty string.
	expect( getUtcOffset( '+02:00' ) ).toBe( '' );
} );

test( 'getUtcOffset returns offset when timezone string is invalid and falls back to GMT', () => {
	global.__gpDatetime = {
		timezone: '+02:00',
		dateTimeStart: '',
		dateTimeEnd: '',
	};

	// When an invalid timezone string is passed, getTimezone returns 'GMT'.
	// In this case, getUtcOffset should return the offset from the global setting.
	expect( getUtcOffset( 'InvalidTimezone' ) ).toBe( '+0200' );
} );

test( 'getUtcOffset returns empty when GMT branch fires and store yields undefined', () => {
	// Drives both `?? ''` fallbacks in this code path: the default arg of
	// getTimezone() and the inner select(...).getTimezone() lookup. When the
	// store's selector returns undefined the helper resolves the timezone to
	// "GMT" with an empty offset string instead of throwing.
	global.__gpDatetime = {
		timezone: undefined,
		dateTimeStart: '',
		dateTimeEnd: '',
	};

	expect( getUtcOffset() ).toBe( '' );
} );

/**
 * Coverage for maybeConvertUtcOffsetForDisplay.
 */
test( 'maybeConvertUtcOffsetForDisplay converts offset correctly for display', () => {
	const offset = '+01:00';

	expect( maybeConvertUtcOffsetForDisplay( offset ) ).toBe( '+0100' );
} );

test( 'maybeConvertUtcOffsetForDisplay does not convert with empty argument', () => {
	expect( maybeConvertUtcOffsetForDisplay() ).toBe( '' );
} );

/**
 * Coverage for maybeConvertUtcOffsetForDatabase.
 */
test( 'maybeConvertUtcOffsetForDatabase converts UTC+9.5 to correct format', () => {
	const offset = 'UTC+9.5';

	expect( maybeConvertUtcOffsetForDatabase( offset ) ).toBe( '+09:30' );
} );

test( 'maybeConvertUtcOffsetForDatabase does not convert UTC', () => {
	const offset = 'UTC';

	expect( maybeConvertUtcOffsetForDatabase( offset ) ).toBe( 'UTC' );
} );

test( 'maybeConvertUtcOffsetForDatabase converts UTC-1.75 to correct format', () => {
	const offset = 'UTC-1.75';

	expect( maybeConvertUtcOffsetForDatabase( offset ) ).toBe( '-01:45' );
} );

test( 'maybeConvertUtcOffsetForDatabase converts UTC-1.75 to correct format', () => {
	const offset = 'UTC-1.75';

	expect( maybeConvertUtcOffsetForDatabase( offset ) ).toBe( '-01:45' );
} );

test( 'maybeConvertUtcOffsetForDatabase converts UTC+12 to correct format', () => {
	const offset = 'UTC+12';

	expect( maybeConvertUtcOffsetForDatabase( offset ) ).toBe( '+12:00' );
} );

test( 'maybeConvertUtcOffsetForDatabase does not convert default empty argument', () => {
	expect( maybeConvertUtcOffsetForDatabase() ).toBe( '' );
} );

/**
 * Coverage for maybeConvertUtcOffsetForSelect.
 */
test( 'maybeConvertUtcOffsetForSelect converts +04:30 to correct format', () => {
	const offset = '+04:30';

	expect( maybeConvertUtcOffsetForSelect( offset ) ).toBe( 'UTC+4.5' );
} );

test( 'maybeConvertUtcOffsetForSelect converts +00:00 to correct format', () => {
	const offset = '+00:00';

	expect( maybeConvertUtcOffsetForSelect( offset ) ).toBe( 'UTC+0' );
} );

test( 'maybeConvertUtcOffsetForSelect converts -01:15 to correct format', () => {
	const offset = '-01:15';

	expect( maybeConvertUtcOffsetForSelect( offset ) ).toBe( 'UTC-1.25' );
} );

test( 'maybeConvertUtcOffsetForSelect does not convert non-pattern', () => {
	const offset = 'UTC';

	expect( maybeConvertUtcOffsetForSelect( offset ) ).toBe( 'UTC' );
} );

test( 'maybeConvertUtcOffsetForSelect does not convert non-pattern (default empty argument)', () => {
	expect( maybeConvertUtcOffsetForSelect() ).toBe( '' );
} );

/**
 * Coverage for getDateTimeStart.
 */
test( 'getDateTimeStart converts format of date/time start from global', () => {
	global.__gpDatetime = {
		dateTimeStart: '2023-12-28 12:26:00',
		dateTimeEnd: '',
		timezone: '',
	};

	expect( getDateTimeStart() ).toBe( '2023-12-28 12:26:00' );
} );

test( 'getDateTimeStart converts format of date/time start from default', () => {
	global.__gpDatetime = {
		dateTimeStart: '',
		dateTimeEnd: '',
		timezone: '',
	};

	expect( getDateTimeStart() ).toBe( defaultDateTimeStart );
} );

test( 'getDateTimeStart falls back to default when store yields undefined', () => {
	// Exercises the `?? ''` branch on the optional-chained store call: when the
	// store selector returns undefined (e.g. before the store has hydrated) the
	// helper should still return the documented default rather than crashing.
	global.__gpDatetime = {
		dateTimeStart: undefined,
		dateTimeEnd: '',
		timezone: '',
	};

	expect( getDateTimeStart() ).toBe( defaultDateTimeStart );
} );

/**
 * Coverage for getDateTimeEnd.
 */
test( 'getDateTimeEnd converts format of date/time end from global', () => {
	global.__gpDatetime = {
		dateTimeEnd: '2023-12-28 12:26:00',
		dateTimeStart: '',
		timezone: '',
	};

	expect( getDateTimeEnd() ).toBe( '2023-12-28 12:26:00' );
} );

test( 'getDateTimeEnd converts format of date/time end from default', () => {
	global.__gpDatetime = {
		dateTimeEnd: '',
		dateTimeStart: '',
		timezone: '',
	};

	expect( getDateTimeEnd() ).toBe( defaultDateTimeEnd );
} );

test( 'getDateTimeEnd falls back to default when store yields undefined', () => {
	// Same `?? ''` fallback case as getDateTimeStart, exercised on the end side.
	global.__gpDatetime = {
		dateTimeEnd: undefined,
		dateTimeStart: '',
		timezone: '',
	};

	expect( getDateTimeEnd() ).toBe( defaultDateTimeEnd );
} );

/**
 * Coverage for updateDateTimeStart.
 */
test( 'updateDateTimeStart with second argument', () => {
	const date = '2023-12-29 12:26:00';
	const setDateTimeStart = ( arg ) => {
		return arg;
	};

	updateDateTimeStart( date, setDateTimeStart );
} );

test( 'updateDateTimeStart without second argument', () => {
	const date = '2023-12-28 12:26:00';

	updateDateTimeStart( date );
} );

/**
 * Coverage for updateDateTimeEnd.
 */
test( 'updateDateTimeEnd with second argument', () => {
	const date = '2023-12-29 12:26:00';
	const setDateTimeEnd = ( arg ) => {
		return arg;
	};

	updateDateTimeEnd( date, setDateTimeEnd );
} );

test( 'updateDateTimeEnd without second argument', () => {
	const date = '2023-12-28 12:26:00';

	updateDateTimeEnd( date );
} );

/**
 * Coverage for convertPHPToMomentFormat.
 */
test( 'convertPHPToMomentFormat returns correct date format', () => {
	const format = convertPHPToMomentFormat( 'F j, Y' );

	expect( format ).toBe( 'MMMM D, YYYY' );
} );

test( 'convertPHPToMomentFormat returns correct time format', () => {
	const format = convertPHPToMomentFormat( 'g:i a' );

	expect( format ).toBe( 'h:mm a' );
} );

test( 'convertPHPToMomentFormat returns correct format that contains escaped chars, like ES or DE needs', () => {
	const format = convertPHPToMomentFormat( 'G:i \\U\\h\\r' ); // "20 Uhr" is german for "8 o'clock" (in the evening).

	expect( format ).toBe( 'H:mm [Uhr]' );
} );

test( 'convertPHPToMomentFormat converts escaped characters in date and time to Moment brackets', () => {
	expect( convertPHPToMomentFormat( 'j. F Y, H:i \\U\\h\\r' ) ).toBe(
		'D. MMMM YYYY, HH:mm [Uhr]',
	);
	expect( convertPHPToMomentFormat( 'j \\d\\e F \\d\\e Y, H:i' ) ).toBe(
		'D [de] MMMM [de] YYYY, HH:mm',
	);
} );

/**
 * Coverage for relative mode (duration) functionality.
 */
describe( 'Relative mode duration tests', () => {
	beforeEach( () => {
		// Reset global state before each test.
		global.__gpDatetime = {
			timezone: 'America/New_York',
			dateTimeStart: '2023-11-28 18:00:00',
			dateTimeEnd: '2023-11-28 20:00:00',
		};
	} );

	test( 'dateTimeOffset calculates correct end time based on duration', () => {
		global.__gpDatetime.dateTimeStart = '2023-11-26 18:00:00';
		const result = dateTimeOffset( 2 ); // 2 hours offset.
		expect( result ).toBe( '2023-11-26 20:00:00' );
	} );

	test( 'getDateTimeOffset returns correct duration when end matches offset', () => {
		// Start: 18:00, End: 20:00 = 2 hour duration.
		const duration = getDateTimeOffset();
		expect( duration ).toBe( 2 );
	} );

	test( 'getDateTimeOffset returns false when end does not match any duration option', () => {
		// Set end time to something that doesn't match standard durations.
		global.__gpDatetime.dateTimeEnd = '2023-11-28 22:30:00';
		const duration = getDateTimeOffset();
		expect( duration ).toBe( false );
	} );

	test( 'updateDateTimeStart maintains relative offset in relative mode', () => {
		const setDateTimeStart = jest.fn( ( val ) => {
			global.__gpDatetime.dateTimeStart = val;
		} );
		const setDateTimeEnd = jest.fn( ( val ) => {
			global.__gpDatetime.dateTimeEnd = val;
		} );

		// Initial setup: 2-hour duration (18:00-20:00).
		// Set start to match the new start date so validateDateTimeEnd does not trigger.
		global.__gpDatetime.dateTimeStart = '2023-11-26 18:00:00';
		global.__gpDatetime.dateTimeEnd = '2023-11-26 20:00:00';
		const newStartDate = '2023-11-26 18:00:00';

		updateDateTimeStart( newStartDate, setDateTimeStart, setDateTimeEnd );

		expect( setDateTimeStart ).toHaveBeenCalledWith( newStartDate );
		// Should maintain 2-hour offset.
		expect( setDateTimeEnd ).toHaveBeenCalledWith( '2023-11-26 20:00:00' );
	} );

	test( 'updateDateTimeStart does not update end time in absolute mode', () => {
		const setDateTimeStart = jest.fn( ( val ) => {
			global.__gpDatetime.dateTimeStart = val;
		} );
		const setDateTimeEnd = jest.fn( ( val ) => {
			global.__gpDatetime.dateTimeEnd = val;
		} );

		// Set start to match new start so validateDateTimeEnd sees correct state.
		global.__gpDatetime.dateTimeStart = '2023-11-26 18:00:00';
		// Set end time to not match any duration option (absolute mode) and after start.
		global.__gpDatetime.dateTimeEnd = '2023-11-29 22:30:00';

		const newStartDate = '2023-11-26 18:00:00';

		updateDateTimeStart( newStartDate, setDateTimeStart, setDateTimeEnd );

		expect( setDateTimeStart ).toHaveBeenCalledWith( newStartDate );
		// End time should not be updated since we're in absolute mode.
		expect( setDateTimeEnd ).not.toHaveBeenCalled();
	} );

	test( 'updateDateTimeStart validates when start >= end in absolute mode', () => {
		const setDateTimeStart = jest.fn( ( val ) => {
			global.__gpDatetime.dateTimeStart = val;
		} );
		const setDateTimeEnd = jest.fn( ( val ) => {
			global.__gpDatetime.dateTimeEnd = val;
		} );

		// Set start to match the new start so validateDateTimeEnd sees correct state.
		global.__gpDatetime.dateTimeStart = '2023-11-26 18:00:00';
		// Set end time to not match any duration option (absolute mode) and before start.
		global.__gpDatetime.dateTimeEnd = '2023-11-26 17:00:00';

		// Try to set start after end.
		const newStartDate = '2023-11-26 18:00:00';

		updateDateTimeStart( newStartDate, setDateTimeStart, setDateTimeEnd );

		expect( setDateTimeStart ).toHaveBeenCalledWith( newStartDate );
		// Should update end to be 2 hours after start due to validation.
		expect( setDateTimeEnd ).toHaveBeenCalledWith( '2023-11-26 20:00:00' );
	} );

	test( 'validateDateTimeStart respects numeric duration in relative mode', () => {
		const setDateTimeEnd = jest.fn();

		// Test with 3-hour duration.
		validateDateTimeStart( '2023-11-30 18:00:00', setDateTimeEnd, 3 );

		// Should add 3 hours to the new start time.
		expect( setDateTimeEnd ).toHaveBeenCalledWith( '2023-11-30 21:00:00' );
	} );

	test( 'validateDateTimeStart uses default 2 hours when duration is false', () => {
		const setDateTimeEnd = jest.fn();

		// Duration is false (absolute mode).
		validateDateTimeStart( '2023-11-30 18:00:00', setDateTimeEnd, false );

		// Should default to 2 hours.
		expect( setDateTimeEnd ).toHaveBeenCalledWith( '2023-11-30 20:00:00' );
	} );

	test( 'validateDateTimeStart does not update end when start < end in absolute mode', () => {
		const setDateTimeEnd = jest.fn();

		global.__gpDatetime.dateTimeEnd = '2023-11-30 22:00:00';

		// Start is before end, no validation needed.
		validateDateTimeStart( '2023-11-30 18:00:00', setDateTimeEnd, false );

		// Should not call setDateTimeEnd.
		expect( setDateTimeEnd ).not.toHaveBeenCalled();
	} );

	test( 'validateDateTimeStart with only dateTimeStart parameter', () => {
		global.__gpDatetime.dateTimeEnd = '2023-11-30 16:00:00';
		global.__gpDatetime.dateTimeStart = '2023-11-30 14:00:00';

		validateDateTimeStart( '2023-11-30 18:00:00' );
	} );

	test( 'validateDateTimeStart without currentDuration parameter calls getDateTimeOffset', () => {
		const setDateTimeEnd = jest.fn();
		global.__gpDatetime.dateTimeEnd = '2023-11-30 16:00:00';
		global.__gpDatetime.dateTimeStart = '2023-11-30 14:00:00';

		validateDateTimeStart( '2023-11-30 18:00:00', setDateTimeEnd );

		expect( setDateTimeEnd ).toHaveBeenCalledWith( '2023-11-30 20:00:00' );
	} );

	test( 'validateDateTimeStart tolerates an undefined stored end (?? fallback)', () => {
		// Drives the `?? ''` fallback on the optional-chained store call inside
		// validateDateTimeStart. With `dateTimeEnd` undefined the helper falls
		// back to an empty string, which moment() treats as an invalid date — all
		// numeric comparisons against NaN are false so no adjustment is made and
		// the function returns without throwing.
		const setDateTimeEnd = jest.fn();
		global.__gpDatetime.dateTimeStart = '2023-11-30 14:00:00';
		global.__gpDatetime.dateTimeEnd = undefined;

		expect( () =>
			validateDateTimeStart( '2023-11-30 18:00:00', setDateTimeEnd, 2 ),
		).not.toThrow();
		expect( setDateTimeEnd ).not.toHaveBeenCalled();
	} );

	test( 'relative mode works with different duration values', () => {
		const setDateTimeStart = jest.fn( ( val ) => {
			global.__gpDatetime.dateTimeStart = val;
		} );
		const setDateTimeEnd = jest.fn( ( val ) => {
			global.__gpDatetime.dateTimeEnd = val;
		} );

		// Test with 1 hour duration. Set start to match new start.
		global.__gpDatetime.dateTimeStart = '2023-11-26 18:00:00';
		global.__gpDatetime.dateTimeEnd = '2023-11-26 19:00:00';

		const newStartDate = '2023-11-26 18:00:00';
		updateDateTimeStart( newStartDate, setDateTimeStart, setDateTimeEnd );

		// Should maintain 1-hour offset.
		expect( setDateTimeEnd ).toHaveBeenCalledWith( '2023-11-26 19:00:00' );
	} );

	test( 'relative mode works with 1.5 hour duration', () => {
		const setDateTimeStart = jest.fn( ( val ) => {
			global.__gpDatetime.dateTimeStart = val;
		} );
		const setDateTimeEnd = jest.fn( ( val ) => {
			global.__gpDatetime.dateTimeEnd = val;
		} );

		// Test with 1.5 hour duration. Set start to match new start.
		global.__gpDatetime.dateTimeStart = '2023-11-26 18:00:00';
		global.__gpDatetime.dateTimeEnd = '2023-11-26 19:30:00';

		const newStartDate = '2023-11-26 18:00:00';
		updateDateTimeStart( newStartDate, setDateTimeStart, setDateTimeEnd );

		// Should maintain 1.5-hour offset.
		expect( setDateTimeEnd ).toHaveBeenCalledWith( '2023-11-26 19:30:00' );
	} );

	test( 'relative mode works with 3 hour duration', () => {
		const setDateTimeStart = jest.fn( ( val ) => {
			global.__gpDatetime.dateTimeStart = val;
		} );
		const setDateTimeEnd = jest.fn( ( val ) => {
			global.__gpDatetime.dateTimeEnd = val;
		} );

		// Test with 3 hour duration. Set start to match new start.
		global.__gpDatetime.dateTimeStart = '2023-11-26 18:00:00';
		global.__gpDatetime.dateTimeEnd = '2023-11-26 21:00:00';

		const newStartDate = '2023-11-26 18:00:00';
		updateDateTimeStart( newStartDate, setDateTimeStart, setDateTimeEnd );

		// Should maintain 3-hour offset.
		expect( setDateTimeEnd ).toHaveBeenCalledWith( '2023-11-26 21:00:00' );
	} );

	test( '#1607: year-down on start picker in relative mode does not recurse', () => {
		// Regression test for the recursive validation cascade introduced when
		// the global GatherPress object was removed in 7772acf9. Before the
		// fix, moving the start backward in relative mode (e.g. pressing Down
		// on the year input) led to an infinite recursion: the new end was
		// computed as `(new start) + duration`, which is BEFORE the OLD store
		// start; `validateDateTimeEnd` then read the stale store start, saw
		// `new end < old start`, and recursively called `updateDateTimeStart`
		// to fix the gap — and recursed forever because the store was never
		// updated inside the synchronous chain. The editor crashed with a
		// "Maximum call stack size exceeded" inside moment.tz.
		//
		// The fix dispatches `setDateTimeStart(date)` BEFORE the validation
		// cascade runs, so when validateDateTimeEnd reads the store it sees
		// the new start and the inequality is false. Asserts that each
		// dispatcher is called exactly once with the expected value.
		const setDateTimeStart = jest.fn( ( val ) => {
			global.__gpDatetime.dateTimeStart = val;
		} );
		const setDateTimeEnd = jest.fn( ( val ) => {
			global.__gpDatetime.dateTimeEnd = val;
		} );

		// Initial state: 2025-04-29 6pm to 8pm = preset 2-hour duration.
		global.__gpDatetime.dateTimeStart = '2025-04-29 18:00:00';
		global.__gpDatetime.dateTimeEnd = '2025-04-29 20:00:00';

		// User presses Down on the year input — picker emits the new start
		// one year earlier than the stored start.
		const newStartDate = '2024-04-29 18:00:00';

		expect( () =>
			updateDateTimeStart( newStartDate, setDateTimeStart, setDateTimeEnd ),
		).not.toThrow();

		expect( setDateTimeStart ).toHaveBeenCalledTimes( 1 );
		expect( setDateTimeStart ).toHaveBeenCalledWith( newStartDate );
		expect( setDateTimeEnd ).toHaveBeenCalledTimes( 1 );
		expect( setDateTimeEnd ).toHaveBeenCalledWith( '2024-04-29 20:00:00' );
	} );
} );

/**
 * Coverage for validateDateTimeEnd.
 */
describe( 'validateDateTimeEnd', () => {
	test( 'validateDateTimeEnd updates start when end <= start', () => {
		const setDateTimeStart = jest.fn( ( val ) => {
			global.__gpDatetime.dateTimeStart = val;
		} );
		// Set start after end so validation triggers.
		// Set end to a non-standard-duration value so absolute mode is used,
		// avoiding recursive updateDateTimeEnd calls.
		global.__gpDatetime.dateTimeStart = '2023-11-30 18:00:00';
		global.__gpDatetime.dateTimeEnd = '2023-11-30 18:17:00';

		validateDateTimeEnd( '2023-11-30 16:00:00', setDateTimeStart );

		expect( setDateTimeStart ).toHaveBeenCalledWith( '2023-11-30 14:00:00' );
	} );

	test( 'validateDateTimeEnd with only dateTimeEnd parameter does not throw', () => {
		global.__gpDatetime.dateTimeStart = '2023-11-30 14:00:00';
		global.__gpDatetime.dateTimeEnd = '2023-11-30 20:00:00';

		// End is after start, so no adjustment is needed.
		validateDateTimeEnd( '2023-11-30 16:00:00' );
	} );

	test( 'validateDateTimeEnd tolerates an undefined stored start (?? fallback)', () => {
		// Drives the `?? ''` fallback on the optional-chained store call inside
		// validateDateTimeEnd. With `dateTimeStart` undefined the helper falls
		// back to an empty string; moment('') is invalid so the start-adjustment
		// branch is skipped and the function returns without throwing.
		const setDateTimeStart = jest.fn();
		global.__gpDatetime.dateTimeStart = undefined;
		global.__gpDatetime.dateTimeEnd = '2023-11-30 18:17:00';

		expect( () =>
			validateDateTimeEnd( '2023-11-30 16:00:00', setDateTimeStart ),
		).not.toThrow();
		expect( setDateTimeStart ).not.toHaveBeenCalled();
	} );

	test( 'validateDateTimeEnd does not update start when end > start', () => {
		const setDateTimeStart = jest.fn();
		global.__gpDatetime.dateTimeStart = '2023-11-30 18:00:00';

		validateDateTimeEnd( '2023-11-30 20:00:00', setDateTimeStart );

		expect( setDateTimeStart ).not.toHaveBeenCalled();
	} );
} );

/**
 * Coverage for removeNonTimePHPFormatChars.
 */
describe( 'removeNonTimePHPFormatChars', () => {
	// The list PHP sends, from `Utility::non_time_format_chars()`.
	const nonTimeChars = [
		'd', 'D', 'j', 'l', 'N', 'S', 'w', 'z', 'W', 'F', 'm', 'M', 'n',
		't', 'L', 'o', 'X', 'x', 'Y', 'y', 'e', 'I', 'O', 'P', 'p', 'T',
		'Z', 'c', 'r', 'U', ',',
	];

	const timeChars = [
		'a', 'A', 'B', 'g', 'G', 'h', 'H', 'i', 's', 'u', 'v',
		'e', 'I', 'O', 'P', 'p', 'T', 'Z', 'c', 'r', 'U',
	];

	beforeEach( () => {
		getFromConfig.mockImplementation( ( key ) => {
			if ( 'nonTimeFormatChars' === key ) {
				return nonTimeChars;
			}
			if ( 'timeFormatChars' === key ) {
				return timeChars;
			}
			return undefined;
		} );
	} );

	test( 'leaves the format alone when the editor sent no list', () => {
		getFromConfig.mockReturnValue( undefined );

		expect( removeNonTimePHPFormatChars( 'F j, Y g:i a' ) ).toBe(
			'F j, Y g:i a',
		);
	} );

	test( 'leaves the format alone when the editor sent only one list', () => {
		getFromConfig.mockImplementation( ( key ) =>
			'timeFormatChars' === key ? timeChars : undefined,
		);

		expect( removeNonTimePHPFormatChars( 'F j, Y g:i a' ) ).toBe(
			'F j, Y g:i a',
		);
	} );

	test( 'removes non-time format characters from PHP datetime format', () => {
		// Format with both date and time characters.
		const format = 'Y-m-d H:i:s';
		const result = removeNonTimePHPFormatChars( format );

		// Should remove date characters (Y, m, d) and leading delimiters, keeping time (H:i:s).
		expect( result ).toBe( 'H:i:s' );
	} );

	test( 'preserves time format characters', () => {
		// Format with only time characters.
		const format = 'H:i:s';
		const result = removeNonTimePHPFormatChars( format );

		// Should keep all time characters and separators.
		expect( result ).toBe( 'H:i:s' );
	} );

	test( 'handles format with only date characters', () => {
		// Format with only date characters.
		const format = 'Y-m-d';
		const result = removeNonTimePHPFormatChars( format );

		// Should report empty string when no time characters exist.
		expect( result ).toBe( '' );
	} );

	test( 'preserves escaped characters belonging to the time', () => {
		expect( removeNonTimePHPFormatChars( 'j. F Y, H:i \\U\\h\\r' ) ).toBe(
			'H:i \\U\\h\\r',
		);
		expect( removeNonTimePHPFormatChars( 'H:i \\U\\h\\r' ) ).toBe(
			'H:i \\U\\h\\r',
		);
	} );

	test( 'strips escaped characters belonging to the date', () => {
		expect( removeNonTimePHPFormatChars( 'j \\d\\e F \\d\\e Y, H:i' ) ).toBe(
			'H:i',
		);
	} );

	test( 'drops timezone format tokens from the time portion', () => {
		expect( removeNonTimePHPFormatChars( 'D, M j, Y, g:i a T' ) ).toBe(
			'g:i a',
		);
		expect( removeNonTimePHPFormatChars( 'g:i a T' ) ).toBe( 'g:i a' );
	} );

	test.each( [
		[ 'abbreviation', 'F j, Y g:i a (T)', 'g:i a' ],
		[ 'square brackets', 'F j, Y g:i a [T]', 'g:i a' ],
		[ 'identifier', 'F j, Y g:i a (e)', 'g:i a' ],
		[ 'offset', 'F j, Y g:i a (P)', 'g:i a' ],
		[ 'two of them', 'F j, Y g:i a (T, P)', 'g:i a' ],
		[ 'with a divider', 'F j, Y g:i a (T | P)', 'g:i a' ],
		[ 'spaces in the brackets', 'F j, Y g:i a ( T )', 'g:i a' ],
		[ 'no space before them', 'F j, Y g:i a(T)', 'g:i a' ],
		[ 'before the time', 'F j, Y (T) g:i a', 'g:i a' ],
		[ 'at the start', '(T) g:i a', 'g:i a' ],
		[ 'text after them', 'F j, Y H:i (T) \\U\\h\\r', 'H:i \\U\\h\\r' ],
		[ 'escaped brackets', 'F j, Y g:i a \\(T\\)', 'g:i a' ],
		[ 'escaped brackets by escaped text', 'F j, Y g:i a \\(T\\)\\h', 'g:i a\\h' ],
		[ 'any space, as in PHP', 'F j, Y g:i a (T\u0085\uFEFF)', 'g:i a' ],
		[ 'U+0085 before them', 'H:i\u0085(T)', 'H:i' ],
		[ 'U+FEFF before them', 'H:i\uFEFF(T)', 'H:i' ],
		[ 'U+180E before them', 'H:i\u180E(T)', 'H:i' ],
	] )( 'drops the brackets around a timezone: %s', ( name, format, expected ) => {
		expect( removeNonTimePHPFormatChars( format ) ).toBe( expected );
	} );

	test.each( [
		[ 'around the time', 'F j, Y (g:i a T)', '(g:i a)' ],
		[ 'with text in them', 'g:i a (\\U\\T\\C P)', 'g:i a (\\U\\T\\C)' ],
		[ 'without a timezone', 'H:i ()', 'H:i ()' ],
		[ 'with only punctuation', 'H:i (---)', 'H:i (---)' ],
		[ 'left open', 'H:i (T', 'H:i (' ],
		[ 'with one left open in them', 'H:i (T[)', 'H:i ([)' ],
		[ 'that do not match', 'H:i (T]', 'H:i (]' ],
		[ 'closed before the first character', ') H:i', ') H:i' ],
	] )( 'keeps other brackets: %s', ( name, format, expected ) => {
		expect( removeNonTimePHPFormatChars( format ) ).toBe( expected );
	} );

	test( 'excludes boundary literals between date and time', () => {
		expect(
			removeNonTimePHPFormatChars( 'j. F Y \\u\\m H:i \\U\\h\\r' ),
		).toBe( 'H:i \\U\\h\\r' );
		expect( removeNonTimePHPFormatChars( 'j F Y, \\U\\h\\r H:i' ) ).toBe(
			'H:i',
		);
	} );

	test( 'handles reversed order where time comes before date', () => {
		expect(
			removeNonTimePHPFormatChars( 'H:i \\U\\h\\r, j. F Y' ),
		).toBe( 'H:i \\U\\h\\r' );
	} );

	test( 'keeps the whole time when the date is around it or inside it', () => {
		expect( removeNonTimePHPFormatChars( 'F j g:i a, Y' ) ).toBe( 'g:i a' );
		expect( removeNonTimePHPFormatChars( 'g F j, Y i' ) ).toBe( 'g i' );
		expect( removeNonTimePHPFormatChars( 'F j, Y g:i a (l)' ) ).toBe( 'g:i a' );
		expect( removeNonTimePHPFormatChars( 'F j, Y g:i a\\,' ) ).toBe( 'g:i a\\,' );
		expect( removeNonTimePHPFormatChars( 'F j, Y (g:i a)' ) ).toBe( '(g:i a)' );
		expect(
			removeNonTimePHPFormatChars( 'F j, Y g:i a - F j, Y g:i a' ),
		).toBe( 'g:i a - g:i a' );
		expect( removeNonTimePHPFormatChars( '\\a\\t' ) ).toBe( '' );
	} );

	test( 'handles format with mixed characters', () => {
		// Format like "F j, Y g:i a".
		const format = 'F j, Y g:i a';
		const result = removeNonTimePHPFormatChars( format );

		// Should remove date characters (F, j, Y) but keep time (g, i, a) and separators.
		// The leading space after F j, gets trimmed.
		expect( result ).toBe( 'g:i a' );
	} );

	test( 'handles empty format string', () => {
		const result = removeNonTimePHPFormatChars( '' );

		expect( result ).toBe( '' );
	} );

	test( 'trims whitespace from result', () => {
		// Format that results in leading/trailing spaces.
		const format = 'Y H:i';
		const result = removeNonTimePHPFormatChars( format );

		// Should be trimmed.
		expect( result ).toBe( 'H:i' );
	} );
} );

/**
 * Coverage for dateTimePreview.
 */
describe( 'dateTimePreview', () => {
	test( 'handles empty result when no elements found', () => {
		// Mock document.querySelectorAll to return empty NodeList.
		document.querySelectorAll = jest.fn().mockReturnValue( [] );

		// Should not throw when no elements are found.
		expect( () => dateTimePreview() ).not.toThrow();
	} );

	test( 'processes elements with data attributes', () => {
		// Create mock element with data attribute.
		const mockElement = {
			dataset: {
				gatherpress_component_attrs: JSON.stringify( {
					dateTimeStart: '2024-01-01 12:00:00',
					dateTimeEnd: '2024-01-01 14:00:00',
				} ),
			},
		};

		// Mock querySelectorAll to return array with mock element.
		document.querySelectorAll = jest
			.fn()
			.mockReturnValue( [ mockElement ] );

		// Mock createRoot to prevent actual React rendering.
		const mockRender = jest.fn();
		const mockCreateRoot = jest.fn().mockReturnValue( {
			render: mockRender,
		} );

		// Need to mock the React import.
		jest.mock( '@wordpress/element', () => ( {
			createRoot: mockCreateRoot,
		} ) );

		// Call function - will attempt to render but won't fail.
		// The function execution itself provides coverage.
		try {
			dateTimePreview();
		} catch {
			// Expected to fail because createRoot isn't properly mocked.
			// But the lines inside the function are still executed and covered.
		}

		// Verify querySelectorAll was called with correct selector.
		expect( document.querySelectorAll ).toHaveBeenCalledWith(
			'[data-gatherpress_component_name="datetime-preview"]',
		);
	} );
} );

/**
 * Coverage for findMatchedDuration.
 *
 * Pure matching logic that backs `useMatchedDuration`. The hook is just a
 * `useSelect` + `useMemo` wrapper around this function — keeping the logic
 * here lets us cover the matching branches without React infrastructure.
 */
describe( 'findMatchedDuration', () => {
	test( 'returns false when duration is explicitly false', () => {
		expect(
			findMatchedDuration(
				'2024-06-15 10:00:00',
				'2024-06-15 12:00:00',
				'America/New_York',
				false,
			),
		).toBe( false );
	} );

	test( 'returns matched preset value when end equals start + N hours', () => {
		// 2 hours apart should match the 2-hour preset under any tz.
		expect(
			findMatchedDuration(
				'2024-06-15 10:00:00',
				'2024-06-15 12:00:00',
				'America/New_York',
				null,
			),
		).toBe( 2 );
	} );

	test( 'returns matched preset under a manual UTC offset timezone', () => {
		expect(
			findMatchedDuration(
				'2024-06-15 10:00:00',
				'2024-06-15 12:00:00',
				'+00:00',
				null,
			),
		).toBe( 2 );
	} );

	test( 'returns false when end does not match any preset', () => {
		// 2h 17m apart — no preset matches.
		expect(
			findMatchedDuration(
				'2024-06-15 10:00:00',
				'2024-06-15 12:17:00',
				'America/New_York',
				null,
			),
		).toBe( false );
	} );
} );

/**
 * Coverage for useMatchedDuration.
 *
 * Thin `useSelect` + `useMemo` wrapper around `findMatchedDuration`. With
 * `useSelect` mocked to call its mapSelect synchronously and `useMemo`
 * stubbed to invoke its factory, calling the hook in plain Jest exercises
 * the wiring end-to-end.
 */
describe( 'useMatchedDuration', () => {
	test( 'reads inputs from the store and returns the matched preset', () => {
		global.__gpDatetime = {
			dateTimeStart: '2024-06-15 10:00:00',
			dateTimeEnd: '2024-06-15 12:00:00',
			timezone: 'America/New_York',
			duration: null,
		};

		expect( useMatchedDuration() ).toBe( 2 );
	} );

	test( 'returns false when the user opts out via setDuration(false)', () => {
		global.__gpDatetime = {
			dateTimeStart: '2024-06-15 10:00:00',
			dateTimeEnd: '2024-06-15 12:00:00',
			timezone: 'America/New_York',
			duration: false,
		};

		expect( useMatchedDuration() ).toBe( false );
	} );
} );

/**
 * Coverage for getDefaultDuration.
 *
 * Resolves the default event duration from the (possibly filtered)
 * durationOptions: prefer 2h when offered, else the first real (numeric)
 * option, else 2 as a last resort. Drives the new-event default end so the
 * Duration select renders even when a filter omits 2 (#1706).
 */
describe( 'getDefaultDuration', () => {
	afterEach( () => {
		removeFilter( 'gatherpress.durationOptions', 'test/duration-options' );
		removeFilter( 'gatherpress.durationDefault', 'test/duration-default' );
	} );

	test( 'returns 2 when 2h is among the options (default option set)', () => {
		expect( getDefaultDuration() ).toBe( 2 );
	} );

	test( 'honors the gatherpress.durationDefault filter when it is a valid option', () => {
		addFilter(
			'gatherpress.durationDefault',
			'test/duration-default',
			() => 3,
		);

		// 3h is in the default option set, so the filtered preference wins.
		expect( getDefaultDuration() ).toBe( 3 );
	} );

	test( 'ignores a filtered default that is not a selectable option', () => {
		addFilter(
			'gatherpress.durationDefault',
			'test/duration-default',
			() => 99,
		);

		// 99h is not an option, so it falls back to the first real duration.
		expect( getDefaultDuration() ).toBe( 1 );
	} );

	test( 'falls back to the first numeric option when 2 is filtered out', () => {
		addFilter(
			'gatherpress.durationOptions',
			'test/duration-options',
			() => [
				{ label: '3 hours', value: 3 },
				{ label: '15 hours', value: 15 },
				{ label: 'Set an end time…', value: false },
			],
		);

		expect( getDefaultDuration() ).toBe( 3 );
	} );

	test( 'skips the false sentinel and picks the first real duration', () => {
		addFilter(
			'gatherpress.durationOptions',
			'test/duration-options',
			() => [
				{ label: 'Set an end time…', value: false },
				{ label: '5 hours', value: 5 },
			],
		);

		expect( getDefaultDuration() ).toBe( 5 );
	} );

	test( 'returns 2 as a last resort when no numeric option exists', () => {
		addFilter(
			'gatherpress.durationOptions',
			'test/duration-options',
			() => [ { label: 'Set an end time…', value: false } ],
		);

		expect( getDefaultDuration() ).toBe( 2 );
	} );
} );

describe( 'all-day helpers', () => {
	describe( 'dateLabelFormat', () => {
		test( 'is the date format with no time in it', () => {
			// The site keeps its date and time formats separately, so an
			// all-day event simply uses the date one.
			getFromSettings.mockImplementation( ( key ) =>
				( { dateFormat: 'F j, Y', timeFormat: 'g:i a' } )[ key ],
			);

			expect( dateLabelFormat() ).toBe( 'MMMM D, YYYY' );
		} );
	} );

	describe( 'toDayStart', () => {
		test( 'snaps to the beginning of the day', () => {
			expect( toDayStart( '2026-08-29 14:30:00' ) ).toBe(
				'2026-08-29 00:00:00',
			);
		} );

		test( 'leaves a datetime already at the beginning alone', () => {
			expect( toDayStart( '2026-08-29 00:00:00' ) ).toBe(
				'2026-08-29 00:00:00',
			);
		} );
	} );

	describe( 'toDayEnd', () => {
		test( 'snaps to the end of the day', () => {
			expect( toDayEnd( '2026-08-29 14:30:00' ) ).toBe(
				'2026-08-29 23:59:59',
			);
		} );

		test( 'keeps each end on its own day', () => {
			// A multi-day event ends on the last day, not the first.
			expect( toDayEnd( '2026-08-31 09:00:00' ) ).toBe(
				'2026-08-31 23:59:59',
			);
		} );
	} );

	describe( 'getTimeOfDay', () => {
		test( 'reads the time out of a datetime', () => {
			expect( getTimeOfDay( '2026-08-29 14:30:15' ) ).toBe( '14:30:15' );
		} );

		test( 'reads midnight as midnight', () => {
			expect( getTimeOfDay( '2026-08-29 00:00:00' ) ).toBe( '00:00:00' );
		} );
	} );

	describe( 'withTimeOfDay', () => {
		test( 'puts a time onto the datetime own date', () => {
			expect( withTimeOfDay( '2026-08-29 00:00:00', '18:00:00' ) ).toBe(
				'2026-08-29 18:00:00',
			);
		} );

		test( 'keeps the date that is selected now', () => {
			// Restoring a remembered time must not also undo a date the
			// author changed while the event was all day.
			expect( withTimeOfDay( '2026-09-04 00:00:00', '09:30:00' ) ).toBe(
				'2026-09-04 09:30:00',
			);
		} );
	} );
} );

describe( 'removeTimePHPFormatChars', () => {
	// The list PHP sends, from `Event::PHP_TIME_FORMAT_CHARS`.
	const timeChars = [
		'a', 'A', 'B', 'g', 'G', 'h', 'H', 'i', 's', 'u', 'v',
		'e', 'I', 'O', 'P', 'p', 'T', 'Z', 'c', 'r', 'U',
	];

	const nonTimeChars = [
		'd', 'D', 'j', 'l', 'N', 'S', 'w', 'z', 'W', 'F', 'm', 'M', 'n',
		't', 'L', 'o', 'X', 'x', 'Y', 'y', 'e', 'I', 'O', 'P', 'p', 'T',
		'Z', 'c', 'r', 'U', ',',
	];

	beforeEach( () => {
		getFromConfig.mockImplementation( ( key ) => {
			if ( 'timeFormatChars' === key ) {
				return timeChars;
			}
			if ( 'nonTimeFormatChars' === key ) {
				return nonTimeChars;
			}
			return undefined;
		} );
	} );

	test( 'leaves the format alone when the editor sent no list', () => {
		getFromConfig.mockReturnValue( undefined );

		expect( removeTimePHPFormatChars( 'F j, Y g:i a' ) ).toBe( 'F j, Y g:i a' );
	} );

	test( 'keeps the date and drops the time', () => {
		expect( removeTimePHPFormatChars( 'F j, Y g:i a' ) ).toBe( 'F j, Y' );
	} );

	test( 'drops the escaped "@" in the Occurrence Template\'s default format', () => {
		expect( removeTimePHPFormatChars( DATE_TEMPLATE[ 0 ][ 1 ].startDateFormat ) ).toBe( 'M j' );
	} );

	test( 'reports nothing for a format that is only a time', () => {
		expect( removeTimePHPFormatChars( 'g:i a' ) ).toBe( '' );
	} );

	test( 'drops the timezone with the time', () => {
		expect( removeTimePHPFormatChars( 'F j, Y T' ) ).toBe( 'F j, Y' );
		expect( removeTimePHPFormatChars( 'T F j, Y' ) ).toBe( 'F j, Y' );
		expect( removeTimePHPFormatChars( 'F j,T Y' ) ).toBe( 'F j, Y' );
		expect( removeTimePHPFormatChars( 'D, M j, Y, g:i a T' ) ).toBe(
			'D, M j, Y',
		);
	} );

	test( 'leaves a date-only format alone', () => {
		expect( removeTimePHPFormatChars( 'M j' ) ).toBe( 'M j' );
	} );

	test( 'handles an empty format', () => {
		expect( removeTimePHPFormatChars( '' ) ).toBe( '' );
	} );

	test( 'preserves escaped characters in date and strips time with escaped characters', () => {
		expect( removeTimePHPFormatChars( 'j. F Y, H:i \\U\\h\\r' ) ).toBe(
			'j. F Y',
		);
		expect( removeTimePHPFormatChars( 'j \\d\\e F \\d\\e Y, H:i' ) ).toBe(
			'j \\d\\e F \\d\\e Y',
		);
		expect( removeTimePHPFormatChars( 'H:i \\U\\h\\r' ) ).toBe( '' );
	} );

	test( 'excludes boundary literals between date and time', () => {
		expect(
			removeTimePHPFormatChars( 'j. F Y \\u\\m H:i \\U\\h\\r' ),
		).toBe( 'j. F Y' );
		expect( removeTimePHPFormatChars( 'j F Y, \\U\\h\\r H:i' ) ).toBe(
			'j F Y',
		);
	} );

	test.each( [
		[ 'time before the year', 'F j g:i a, Y', 'F j, Y' ],
		[ 'time after the weekday', 'l g:i a, F j', 'l, F j' ],
		[ 'time in two pieces around the date', 'g F j, Y i', 'F j, Y' ],
		[ 'comma before the middle time', 'F j, g:i a Y', 'F j, Y' ],
		[ 'middle time with escaped words', 'j. F \\u\\m H:i \\U\\h\\r, Y', 'j. F, Y' ],
		[ 'middle time with a timezone', 'F j g:i a T, Y', 'F j, Y' ],
		[ 'middle time with a timezone in brackets', 'F j g:i a (T), Y', 'F j, Y' ],
		[ 'timezone in brackets after the date', 'g:i a F j, Y (T)', 'F j, Y' ],
		[ 'time in two places', 'l g a, F j H:i, Y', 'l, F j, Y' ],
		[ 'middle time in japanese', 'Y年 H:i n月j日', 'Y年 n月j日' ],
		[ 'french with an escaped accent', 'j F Y \\à G \\h i', 'j F Y' ],
		[ 'non-breaking space after the middle time', 'F j g:i a\u00a0Y', 'F j Y' ],
		[ 'non-breaking space before the middle time', 'F j\u00a0g:i a, Y', 'F j, Y' ],
		[ 'non-breaking space at the end', 'F j, Y\u00a0g:i a', 'F j, Y' ],
		[ 'middle time and nothing between', 'mHd', 'm d' ],
		[ 'weekday in brackets after the time', 'F j, Y g:i a (l)', 'F j, Y (l)' ],
		[ 'date in brackets after the time', 'D g:i a [F j]', 'D [F j]' ],
		[ 'time in brackets', 'F j, Y (g:i a)', 'F j, Y' ],
		[ 'dash before the middle time', 'F j - g:i a Y', 'F j - Y' ],
	] )( 'puts the date back together: %s', ( name, format, expected ) => {
		expect( removeTimePHPFormatChars( format ) ).toBe( expected );
	} );

	test( 'keeps unescaped day suffixes such as Japanese and Korean', () => {
		expect( removeTimePHPFormatChars( 'Y年n月j日 H:i' ) ).toBe( 'Y年n月j日' );
		expect( removeTimePHPFormatChars( 'Y년 n월 j일 H:i' ) ).toBe(
			'Y년 n월 j일',
		);
	} );
} );

/**
 * Coverage for tokenizePHPDateFormat.
 */
describe( 'tokenizePHPDateFormat', () => {
	test( 'does not split an escaped emoji', () => {
		expect( tokenizePHPDateFormat( '\\🎉 j' ) ).toEqual( [
			{ type: 'literal', value: '\\🎉' },
			{ type: 'char', value: ' ' },
			{ type: 'char', value: 'j' },
		] );
	} );

	test( 'keeps a run of escaped characters as one literal', () => {
		const tokens = tokenizePHPDateFormat( 'j. F Y, H:i \\U\\h\\r' );

		expect( tokens ).toEqual( [
			{ type: 'char', value: 'j' },
			{ type: 'char', value: '.' },
			{ type: 'char', value: ' ' },
			{ type: 'char', value: 'F' },
			{ type: 'char', value: ' ' },
			{ type: 'char', value: 'Y' },
			{ type: 'char', value: ',' },
			{ type: 'char', value: ' ' },
			{ type: 'char', value: 'H' },
			{ type: 'char', value: ':' },
			{ type: 'char', value: 'i' },
			{ type: 'char', value: ' ' },
			{ type: 'literal', value: '\\U\\h\\r' },
		] );
	} );

	test( 'returns no tokens for an empty format', () => {
		expect( tokenizePHPDateFormat( '' ) ).toEqual( [] );
	} );

	test( 'handles a trailing backslash', () => {
		expect( tokenizePHPDateFormat( 'H:i\\' ) ).toEqual( [
			{ type: 'char', value: 'H' },
			{ type: 'char', value: ':' },
			{ type: 'char', value: 'i' },
			{ type: 'literal', value: '\\' },
		] );
	} );
} );
