/**
 * WordPress dependencies
 */
import { __, _n, _x, sprintf } from '@wordpress/i18n';
import { dateI18n, getSettings } from '@wordpress/date';
import { useSelect } from '@wordpress/data';

/**
 * External dependencies
 */
import moment from 'moment';

/**
 * Internal dependencies
 */
import { getConfig } from './config';
import { createMomentWithTimezone, durationOptions, isManualOffset } from './datetime';

/**
 * The REST field the schedule is read and saved through, as the server sends it from `Field::FIELD`.
 *
 * @since TBD
 *
 * @return {string} The field's name.
 */
export const repeatField = () => getConfig( 'repeatField', 'gatherpress_repeat' );

/**
 * The id of the note that says a started series' first date can't change.
 *
 * @since TBD
 *
 * @type {string}
 */
export const FROZEN_NOTE_ID = 'gatherpress-repeat-schedule-frozen';

/**
 * Weekday codes, in week order from Monday, as the server sends them from `Rules::WEEKDAYS`.
 *
 * @since TBD
 *
 * @return {string[]} The codes.
 */
export const weekdayCodes = () =>
	getConfig( 'repeatWeekdays', [ 'MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU' ] );

/**
 * The statuses whose dates people may already have seen, as the server sends them from `Rules::PUBLISHED_STATUSES`.
 *
 * @since TBD
 *
 * @return {string[]} The statuses.
 */
export const publishedStatuses = () => getConfig( 'repeatPublishedStatuses', [ 'publish', 'private' ] );

/**
 * The latest year a repeating event's dates can be in, as the server sends it from `Year_Limit::MAX_YEAR`.
 *
 * Without the server's value it's 9000, the same limit, so the field never takes a
 * year a save would refuse.
 *
 * @since TBD
 *
 * @return {number} The year.
 */
export const maxYear = () => getConfig( 'repeatMaxYear', 9000 );

/**
 * A weekday's full name.
 *
 * @since TBD
 *
 * @param {string} code A weekday code, such as `MO`.
 *
 * @return {string} The translated name.
 */
export function weekdayName( code ) {
	const index = weekdayCodes().indexOf( code );

	// WordPress lists the translated names from Sunday; the codes run from Monday.
	return -1 === index ? code : getSettings().l10n.weekdays[ ( index + 1 ) % 7 ];
}

/**
 * The weekday code of a date.
 *
 * @since TBD
 *
 * @param {string} date A date, as `YYYY-MM-DD` or a datetime starting with it.
 *
 * @return {string} The code, such as `MO`.
 */
export function weekdayOf( date ) {
	// moment's isoWeekday() runs 1 (Monday) to 7 (Sunday).
	return weekdayCodes()[ moment( date.slice( 0, 10 ) ).isoWeekday() - 1 ];
}

/**
 * A weekday as it follows "on" in a repeat schedule, such as "Monday" in "Every week on Monday".
 *
 * Each has its own string, apart from the weekday's name, so a translator
 * can give it the form the sentence needs, and a preposition of its own.
 *
 * @since TBD
 *
 * @param {string} code A weekday code, such as `MO`.
 *
 * @return {string} The weekday, or the code when unknown.
 */
export function onWeekday( code ) {
	const weekdays = {
		MO: _x( 'Monday', 'weekday after "on" in a repeat schedule', 'gatherpress' ),
		TU: _x( 'Tuesday', 'weekday after "on" in a repeat schedule', 'gatherpress' ),
		WE: _x( 'Wednesday', 'weekday after "on" in a repeat schedule', 'gatherpress' ),
		TH: _x( 'Thursday', 'weekday after "on" in a repeat schedule', 'gatherpress' ),
		FR: _x( 'Friday', 'weekday after "on" in a repeat schedule', 'gatherpress' ),
		SA: _x( 'Saturday', 'weekday after "on" in a repeat schedule', 'gatherpress' ),
		SU: _x( 'Sunday', 'weekday after "on" in a repeat schedule', 'gatherpress' ),
	};

	return weekdays[ code ] ?? code;
}

/**
 * A weekday's place in its month as it follows "on", such as "the second Friday".
 *
 * Each place and weekday has its own string, so a translator can make the
 * ordinal agree with the weekday and give it a preposition of its own.
 *
 * @since TBD
 *
 * @param {number} place 1 to 4, or -1 for the last.
 * @param {string} code  A weekday code.
 *
 * @return {string} The phrase, or empty for an unknown place.
 */
export function onOrdinalWeekday( place, code ) {
	// Places beyond these aren't rule values.
	const phrases = {
		'1MO': _x( 'the first Monday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
		'1TU': _x( 'the first Tuesday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
		'1WE': _x( 'the first Wednesday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
		'1TH': _x( 'the first Thursday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
		'1FR': _x( 'the first Friday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
		'1SA': _x( 'the first Saturday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
		'1SU': _x( 'the first Sunday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
		'2MO': _x( 'the second Monday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
		'2TU': _x( 'the second Tuesday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
		'2WE': _x( 'the second Wednesday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
		'2TH': _x( 'the second Thursday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
		'2FR': _x( 'the second Friday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
		'2SA': _x( 'the second Saturday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
		'2SU': _x( 'the second Sunday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
		'3MO': _x( 'the third Monday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
		'3TU': _x( 'the third Tuesday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
		'3WE': _x( 'the third Wednesday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
		'3TH': _x( 'the third Thursday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
		'3FR': _x( 'the third Friday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
		'3SA': _x( 'the third Saturday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
		'3SU': _x( 'the third Sunday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
		'4MO': _x( 'the fourth Monday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
		'4TU': _x( 'the fourth Tuesday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
		'4WE': _x( 'the fourth Wednesday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
		'4TH': _x( 'the fourth Thursday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
		'4FR': _x( 'the fourth Friday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
		'4SA': _x( 'the fourth Saturday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
		'4SU': _x( 'the fourth Sunday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
		'-1MO': _x( 'the last Monday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
		'-1TU': _x( 'the last Tuesday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
		'-1WE': _x( 'the last Wednesday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
		'-1TH': _x( 'the last Thursday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
		'-1FR': _x( 'the last Friday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
		'-1SA': _x( 'the last Saturday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
		'-1SU': _x( 'the last Sunday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
	};

	return phrases[ `${ place }${ code }` ] ?? '';
}

/**
 * The label of a monthly choice, from its day of the month or its weekday's place.
 *
 * @since TBD
 *
 * @param {Object} part A pattern's `month_day` and `ordinal_weekday`.
 *
 * @return {string} Such as "On day 11" or "On the second Friday".
 */
export function monthlyLabel( part ) {
	const ordinal = part?.ordinal_weekday;

	if ( Array.isArray( ordinal ) ) {
		return sprintf(
			/* translators: %s: A weekday in the month, such as "the second Friday", in its form after "on". */
			__( 'On %s', 'gatherpress' ),
			onOrdinalWeekday( ordinal[ 0 ], ordinal[ 1 ] ),
		);
	}

	/* translators: %d: Day of the month. */
	return sprintf( __( 'On day %d', 'gatherpress' ), part?.month_day ?? 1 );
}

/**
 * The ways a monthly pattern can follow a date.
 *
 * By its day of the month, by its weekday's place in the month (the
 * second Friday), and by being the last such weekday. A fifth weekday can
 * only be the last, and a fourth that is also the last offers both.
 *
 * @since TBD
 *
 * @param {string} date A date, as `YYYY-MM-DD` or a datetime starting with it.
 *
 * @return {Array<{value: string, label: string, pattern: Object}>} The choices.
 */
export function monthlyChoices( date ) {
	const day = moment( date.slice( 0, 10 ) );
	const weekday = weekdayOf( date );
	const place = Math.ceil( day.date() / 7 );
	const parts = [ { value: 'day', pattern: { month_day: day.date(), ordinal_weekday: null } } ];

	if ( 4 >= place ) {
		parts.push( { value: 'weekday', pattern: { month_day: null, ordinal_weekday: [ place, weekday ] } } );
	}

	if ( day.clone().add( 7, 'days' ).month() !== day.month() ) {
		parts.push( { value: 'last', pattern: { month_day: null, ordinal_weekday: [ -1, weekday ] } } );
	}

	return parts.map( ( part ) => ( { ...part, label: monthlyLabel( part.pattern ) } ) );
}

/**
 * Which of a date's monthly choices a pattern is, if any.
 *
 * @since TBD
 *
 * @param {Array<Object>} choices The choices.
 * @param {Object}        pattern The pattern.
 *
 * @return {string|null} The choice's value, or null when the pattern picks another day.
 */
export function matchingChoice( choices, pattern ) {
	const same = ( a, b ) => JSON.stringify( a ?? null ) === JSON.stringify( b ?? null );
	const match = choices.find(
		( choice ) =>
			same( choice.pattern.month_day, pattern?.month_day ) &&
			same( choice.pattern.ordinal_weekday, pattern?.ordinal_weekday ),
	);

	return match ? match.value : null;
}

/**
 * A new pattern for a frequency, taking its days from a date.
 *
 * @since TBD
 *
 * @param {string} frequency `DAILY`, `WEEKLY`, `MONTHLY` or `YEARLY`.
 * @param {string} date      A date, as `YYYY-MM-DD` or a datetime starting with it.
 *
 * @return {Object} The pattern.
 */
export function defaultPattern( frequency, date ) {
	const pattern = {
		frequency,
		interval: 1,
		weekdays: [],
		month_day: null,
		ordinal_weekday: null,
		ends_on: null,
	};

	if ( 'WEEKLY' === frequency ) {
		pattern.weekdays = [ weekdayOf( date ) ];
	} else if ( 'MONTHLY' === frequency ) {
		pattern.month_day = moment( date.slice( 0, 10 ) ).date();
	}

	return pattern;
}

/**
 * An end date to start from when a pattern is given one: three months after a date.
 *
 * @since TBD
 *
 * @param {string} date A date, as `YYYY-MM-DD` or a datetime starting with it.
 *
 * @return {string} The date, as `YYYY-MM-DD`.
 */
export function defaultEndDate( date ) {
	return moment( date.slice( 0, 10 ) ).add( 3, 'months' ).format( 'YYYY-MM-DD' );
}

/**
 * The order of a date's day, month and year fields, from a date format.
 *
 * A part the format leaves out comes after the parts it has.
 *
 * @since TBD
 *
 * @param {string} format A PHP date format, such as `F j, Y`.
 *
 * @return {string[]} `day`, `month` and `year`, in the format's order.
 */
export function dateFieldOrder( format ) {
	// An escaped character is text, not a part of the date.
	const parts = format.replaceAll( /\\./g, '' );
	const places = {
		day: parts.search( /[dj]/ ),
		month: parts.search( /[FMmn]/ ),
		year: parts.search( /[Yy]/ ),
	};

	/**
	 * Where a part sorts: its place in the format, or last when it's left out.
	 *
	 * @since TBD
	 *
	 * @param {string} part The part.
	 *
	 * @return {number} The place.
	 */
	const place = ( part ) => ( -1 === places[ part ] ? Infinity : places[ part ] );

	return [ 'day', 'month', 'year' ].sort( ( a, b ) => {
		if ( place( a ) === place( b ) ) {
			return 0;
		}

		return place( a ) < place( b ) ? -1 : 1;
	} );
}

/**
 * The date typed into day, month and year fields.
 *
 * A day past the month's end becomes its last day, as February 31 becomes
 * February 28 or 29.
 *
 * @since TBD
 *
 * @param {Object} parts       The typed parts.
 * @param {number} parts.day   The day of the month, from 1.
 * @param {number} parts.month The month, from 1 to 12.
 * @param {number} parts.year  The year, from 1 to `maxYear()`.
 *
 * @return {string|null} The date, as `YYYY-MM-DD`, or null when the parts don't make one.
 */
export function typedDate( { day, month, year } ) {
	if (
		! [ day, month, year ].every( Number.isInteger ) ||
		1 > day ||
		1 > month ||
		12 < month ||
		1 > year ||
		maxYear() < year
	) {
		return null;
	}

	// Years before 1000 are read as written, which a Date built from numbers wouldn't do.
	const first = moment.utc( `${ String( year ).padStart( 4, '0' ) }-${ String( month ).padStart( 2, '0' ) }-01` );

	return first.date( Math.min( day, first.daysInMonth() ) ).format( 'YYYY-MM-DD' );
}

/**
 * The parts of a pattern the editor edits, from a pattern the field read.
 *
 * @since TBD
 *
 * @param {Object|null} pattern The pattern, as the field describes a rule.
 *
 * @return {Object|null} The editable pattern, or null when the event doesn't repeat.
 */
export function editablePattern( pattern ) {
	if ( ! pattern?.frequency ) {
		return null;
	}

	return {
		frequency: pattern.frequency,
		interval: pattern.interval ?? 1,
		weekdays: pattern.weekdays ?? [],
		month_day: pattern.month_day ?? null,
		ordinal_weekday: pattern.ordinal_weekday ?? null,
		ends_on: pattern.ends_on ?? null,
		...( pattern.times ? { times: pattern.times } : {} ),
		...( null === ( pattern.duration ?? null ) ? {} : { duration: pattern.duration } ),
		...( pattern.venue ? { venue: pattern.venue } : {} ),
	};
}

/**
 * The label of the interval field for a frequency.
 *
 * @since TBD
 *
 * @param {string} frequency The frequency.
 *
 * @return {string} Such as "Every how many weeks".
 */
export function intervalLabel( frequency ) {
	switch ( frequency ) {
		case 'DAILY':
			return __( 'Every how many days', 'gatherpress' );
		case 'WEEKLY':
			return __( 'Every how many weeks', 'gatherpress' );
		case 'MONTHLY':
			return __( 'Every how many months', 'gatherpress' );
		default:
			return __( 'Every how many years', 'gatherpress' );
	}
}

/**
 * A date in the site's date format.
 *
 * @since TBD
 *
 * @param {string} date A date, as `YYYY-MM-DD`.
 *
 * @return {string} The formatted date.
 */
export function formatDate( date ) {
	// A rule date is a calendar day: read and format it in UTC, so no timezone moves it.
	return dateI18n( getSettings().formats.date, `${ date }T00:00:00Z`, true );
}

/**
 * How often a pattern repeats, as a sentence's start, such as "Every 2 weeks on Monday and Friday".
 *
 * Each frequency and form has a whole string with its plural forms, so a
 * translator controls the word order and agreement.
 *
 * @since TBD
 *
 * @param {Object} pattern The pattern.
 *
 * @return {string} The phrase.
 */
export function repeatPhrase( pattern ) {
	const count = pattern.interval ?? 1;

	if ( 'WEEKLY' === pattern.frequency ) {
		return weeklyPhrase( pattern, count );
	}

	if ( 'MONTHLY' === pattern.frequency ) {
		return monthlyPhrase( pattern, count );
	}

	if ( 'DAILY' === pattern.frequency ) {
		if ( 1 === count ) {
			return __( 'Every day', 'gatherpress' );
		}

		/* translators: %d: A number of days. */
		return sprintf( _n( 'Every %d day', 'Every %d days', count, 'gatherpress' ), count );
	}

	if ( 1 === count ) {
		return __( 'Every year', 'gatherpress' );
	}

	/* translators: %d: A number of years. */
	return sprintf( _n( 'Every %d year', 'Every %d years', count, 'gatherpress' ), count );
}

/**
 * How often a weekly pattern repeats, such as "Every 2 weeks on Monday and Friday".
 *
 * @since TBD
 *
 * @param {Object} pattern A weekly pattern.
 * @param {number} count   Its interval.
 *
 * @return {string} The phrase.
 */
export function weeklyPhrase( pattern, count ) {
	const days = listOf( ( pattern.weekdays ?? [] ).map( onWeekday ) );

	if ( ! days && 1 === count ) {
		return __( 'Every week', 'gatherpress' );
	}

	if ( ! days ) {
		/* translators: %d: A number of weeks. */
		return sprintf( _n( 'Every %d week', 'Every %d weeks', count, 'gatherpress' ), count );
	}

	if ( 1 === count ) {
		/* translators: %s: Weekdays, each in its form after "on", with any preposition it needs. */
		return sprintf( __( 'Every week on %s', 'gatherpress' ), days );
	}

	return sprintf(
		/* translators: 1: A number of weeks. 2: Weekdays, each in its form after "on". */
		_n( 'Every %1$d week on %2$s', 'Every %1$d weeks on %2$s', count, 'gatherpress' ),
		count,
		days,
	);
}

/**
 * How often a monthly pattern repeats, such as "Every month on the second Friday".
 *
 * @since TBD
 *
 * @param {Object} pattern A monthly pattern.
 * @param {number} count   Its interval.
 *
 * @return {string} The phrase.
 */
export function monthlyPhrase( pattern, count ) {
	const ordinal = pattern.ordinal_weekday;
	const place = Array.isArray( ordinal ) ? onOrdinalWeekday( ordinal[ 0 ], ordinal[ 1 ] ) : '';

	if ( place && 1 === count ) {
		/* translators: %s: A weekday in the month, such as "the second Friday", in its form after "on". */
		return sprintf( __( 'Every month on %s', 'gatherpress' ), place );
	}

	if ( place ) {
		return sprintf(
			/* translators: 1: A number of months. 2: A weekday in the month, in its form after "on". */
			_n( 'Every %1$d month on %2$s', 'Every %1$d months on %2$s', count, 'gatherpress' ),
			count,
			place,
		);
	}

	if ( pattern.month_day && 1 === count ) {
		/* translators: %d: Day of the month. */
		return sprintf( __( 'Every month on day %d', 'gatherpress' ), pattern.month_day );
	}

	if ( pattern.month_day ) {
		return sprintf(
			/* translators: 1: A number of months. 2: Day of the month. */
			_n( 'Every %1$d month on day %2$d', 'Every %1$d months on day %2$d', count, 'gatherpress' ),
			count,
			pattern.month_day,
		);
	}

	if ( 1 === count ) {
		return __( 'Every month', 'gatherpress' );
	}

	/* translators: %d: A number of months. */
	return sprintf( _n( 'Every %d month', 'Every %d months', count, 'gatherpress' ), count );
}

/**
 * A sentence describing a pattern, such as "Every 2 weeks on Monday and Friday, until March 1, 2027."
 *
 * @since TBD
 *
 * @param {Object|null} pattern The pattern.
 *
 * @return {string} The sentence, or "Does not repeat."
 */
export function summarize( pattern ) {
	if ( ! pattern ) {
		return __( 'Does not repeat.', 'gatherpress' );
	}

	if ( ! pattern.ends_on ) {
		/* translators: %s: How often an event repeats, such as "Every week on Monday". */
		return sprintf( __( '%s.', 'gatherpress' ), repeatPhrase( pattern ) );
	}

	return sprintf(
		/* translators: 1: How often an event repeats, such as "Every week on Monday". 2: A date. */
		__( '%1$s, until %2$s.', 'gatherpress' ),
		repeatPhrase( pattern ),
		formatDate( pattern.ends_on ),
	);
}

/**
 * The longest an occurrence can last, in minutes, as the server sends it from `Rule::MAX_DURATION`.
 *
 * @since TBD
 *
 * @return {number} The length.
 */
export const maxLength = () => getConfig( 'repeatMaxDuration', 527040 );

/**
 * The most days, weeks, months or years between occurrences, as the server sends it from `Rule::MAX_INTERVAL`.
 *
 * @since TBD
 *
 * @return {number} The interval.
 */
export const maxInterval = () => getConfig( 'repeatMaxInterval', 1000 );

/**
 * The Duration dropdown's preset for a length.
 *
 * @since TBD
 *
 * @param {number} length The length, in minutes.
 *
 * @return {Object|undefined} The option, or undefined when the length is none of them.
 */
export function presetFor( length ) {
	return durationOptions().find( ( { value } ) => value && Math.round( value * 60 ) === length );
}

/**
 * A time of day in the site's time format.
 *
 * @since TBD
 *
 * @param {moment.Moment} time The time, in UTC.
 *
 * @return {string} Such as "7:00 pm".
 */
const formatTime = ( time ) => dateI18n( getSettings().formats.time, time.toISOString(), true );

/**
 * A pattern's time of day and length, such as "7:00 pm, 1 hour" or "7:00 pm to 8:45 pm".
 *
 * @since TBD
 *
 * @param {Object} pattern The pattern, as the field describes a rule.
 *
 * @return {string} The start, with the length's name in the Duration dropdown or else the end, or empty without a time.
 */
export function timeAndLength( pattern ) {
	const time = pattern.times?.[ 0 ];

	if ( ! time ) {
		return '';
	}

	// A time of day alone: read and formatted in UTC, so no timezone moves it.
	const start = moment.utc( `2001-01-01T${ time }` );
	const length = pattern.duration ?? 0;

	if ( ! length ) {
		return formatTime( start );
	}

	const preset = presetFor( length );

	if ( preset ) {
		/* translators: 1: A time of day. 2: A length, such as "1.5 hours". */
		return sprintf( __( '%1$s, %2$s', 'gatherpress' ), formatTime( start ), preset.label );
	}

	const end = start.clone().add( length, 'minutes' );
	/* translators: 1: The time of day something starts. 2: The time of day it ends. */
	const range = sprintf( __( '%1$s to %2$s', 'gatherpress' ), formatTime( start ), formatTime( end ) );
	const days = end.clone().startOf( 'day' ).diff( start.clone().startOf( 'day' ), 'days' );

	if ( ! days ) {
		return range;
	}

	return sprintf(
		/* translators: 1: A start and end time, such as "7:00 pm to 1:00 am". 2: A number of days. */
		_n( '%1$s, %2$d day later', '%1$s, %2$d days later', days, 'gatherpress' ),
		range,
		days,
	);
}

/**
 * Where a schedule with a venue of its own is held.
 *
 * @since TBD
 *
 * @param {Object} pattern The schedule, as the field describes a rule.
 *
 * @return {string} Such as "At Town Hall", or that the venue was deleted, which leaves its dates without one.
 */
export function atVenue( pattern ) {
	if ( ! pattern.venue_name ) {
		return __( 'Its venue was deleted, so its dates have none.', 'gatherpress' );
	}

	/* translators: %s: A venue's name. */
	return sprintf( __( 'At %s', 'gatherpress' ), pattern.venue_name );
}

/**
 * An earlier schedule's dates and how it repeated, such as "November 2, 2026 to November 30, 2026: Every week on Monday."
 *
 * @since TBD
 *
 * @param {Object} schedule The schedule, as the field describes one.
 *
 * @return {string} The sentence, or only the date for an event that didn't repeat.
 */
export function summarizeEarlier( schedule ) {
	const { starts_on: first, ends_on: last } = schedule;
	const dates = first === last
		? formatDate( first )
		: sprintf(
			/* translators: 1: The date of a schedule's first occurrence. 2: The date of its last one. */
			_x( '%1$s to %2$s', 'dates of an earlier schedule', 'gatherpress' ),
			formatDate( first ),
			formatDate( last ),
		);

	if ( ! schedule.frequency ) {
		return dates;
	}

	return sprintf(
		/* translators: 1: A date or range of dates. 2: A repeating pattern, such as "Every week on Monday." */
		_x( '%1$s: %2$s', 'earlier schedule', 'gatherpress' ),
		dates,
		// The dates say when it ended.
		summarize( { ...schedule, ends_on: null } ),
	);
}

/**
 * An earlier schedule's time of day and length.
 *
 * @since TBD
 *
 * @param {Object} schedule The schedule, as the field describes one.
 *
 * @return {string} Such as "7:00 pm, 1 hour", or what stands in for a time.
 */
export function earlierTime( schedule ) {
	if ( schedule.is_all_day ) {
		// An all-day length is whole days.
		const days = Math.round( ( schedule.duration ?? 0 ) / 1440 );

		if ( 1 >= days ) {
			return __( 'All day', 'gatherpress' );
		}

		/* translators: %d: How many days each occurrence of an all-day event lasts. */
		return sprintf( _n( 'All day, %d day', 'All day, %d days', days, 'gatherpress' ), days );
	}

	// Several times a day, or a time in another timezone than the event's.
	return schedule.showable ? timeAndLength( schedule ) : __( 'Its times can\'t be shown here.', 'gatherpress' );
}

/**
 * A list of names joined for a sentence.
 *
 * @since TBD
 *
 * @param {string[]} names The names.
 *
 * @return {string} Such as "Monday, Wednesday and Friday".
 */
export function listOf( names ) {
	if ( 1 >= names.length ) {
		return names[ 0 ] ?? '';
	}

	return sprintf(
		/* translators: 1: A comma-separated list. 2: The last item. */
		__( '%1$s and %2$s', 'gatherpress' ),
		names.slice( 1, -1 ).reduce(
			( list, name ) =>
				sprintf(
					/* translators: 1: The items so far. 2: The next item. A language can join them with "、". */
					_x( '%1$s, %2$s', 'list of items', 'gatherpress' ),
					list,
					name,
				),
			names[ 0 ],
		),
		names.at( -1 ),
	);
}

/**
 * Tomorrow in a timezone, the earliest a change to a started series can apply.
 *
 * @since TBD
 *
 * @param {string} timezone The event's timezone.
 *
 * @return {string} The date, as `YYYY-MM-DD`.
 */
export function tomorrowIn( timezone ) {
	// moment.tz() can't read a manual offset such as +10:00.
	const now = isManualOffset( timezone ) ? moment().utcOffset( timezone ) : moment().tz( timezone );

	return now.add( 1, 'day' ).format( 'YYYY-MM-DD' );
}

/**
 * Whether the edited dates differ from the saved ones: the start, the end or the timezone.
 *
 * Each is read, not the whole meta, since the editor writes the meta back
 * in its own form when an event opens.
 *
 * @since TBD
 *
 * @param {string|undefined} savedJson  The saved `gatherpress_datetime` meta.
 * @param {string|undefined} editedJson The edited `gatherpress_datetime` meta.
 *
 * @return {boolean} True when a save would change the event's dates.
 */
export function datesChanged( savedJson, editedJson ) {
	if ( ! savedJson || ! editedJson || savedJson === editedJson ) {
		return false;
	}

	const read = ( json ) => {
		try {
			const { dateTimeStart, dateTimeEnd, timezone } = JSON.parse( json ) ?? {};

			return [ dateTimeStart, dateTimeEnd, timezone ];
		} catch {
			// Unreadable meta isn't a change the preview can show.
			return null;
		}
	};
	const saved = read( savedJson );
	const edited = read( editedJson );

	return Boolean( saved && edited ) && saved.some( ( part, index ) => part !== edited[ index ] );
}

/**
 * Whether a saved event was published and its saved start has passed.
 *
 * The saved state decides, as on the server, so the first publish of an
 * event isn't treated as a change to a running series.
 *
 * @since TBD
 *
 * @param {string} status    The saved post status.
 * @param {string} savedJson The saved `gatherpress_datetime` meta.
 *
 * @return {boolean} True for a started, published event.
 */
export function hasStarted( status, savedJson ) {
	let saved = {};

	try {
		saved = savedJson ? JSON.parse( savedJson ) : {};
	} catch {
		// Without a readable saved start, the event isn't treated as started.
		return false;
	}

	if ( ! publishedStatuses().includes( status ) || ! saved?.dateTimeStart ) {
		return false;
	}

	return createMomentWithTimezone( saved.dateTimeStart, saved.timezone || 'UTC' ).isSameOrBefore( moment() );
}

/**
 * The field's value to save for an edited pattern.
 *
 * Without a change date, the event's own dates give the rule's time and
 * length, so the pattern's are left out.
 *
 * @since TBD
 *
 * @param {Object|null} pattern        The edited pattern, or null to stop repeating.
 * @param {Object}      options        Options.
 * @param {string}      options.from   The date a change to a started series applies, if any.
 * @param {boolean}     options.cancel Whether to cancel a scheduled change.
 * @param {Object|null} options.rsvps  What happens to the RSVPs of occurrences the change removes, if chosen.
 *
 * @return {Object} The value.
 */
export function toRequest( pattern, { from = null, cancel = false, rsvps = null } = {} ) {
	let next = pattern;

	if ( pattern && ! from ) {
		next = { ...pattern };
		delete next.times;
		delete next.duration;
	}

	return {
		pattern: next,
		...( from ? { from } : {} ),
		...( cancel ? { scheduled: null } : {} ),
		...( rsvps ? { rsvps } : {} ),
	};
}

/**
 * Whether the edited event is a repeating series whose first date has passed, which freezes that date.
 *
 * A pattern picked but not saved yet counts too, since the save that adds
 * it can't also move the first date.
 *
 * @since TBD
 *
 * @return {boolean} True for a started, published series.
 */
export function useIsStartedSeries() {
	return useSelect( ( select ) => {
		const editor = select( 'core/editor' );
		const repeats =
			editor.getCurrentPostAttribute?.( repeatField() )?.pattern ||
			editor.getEditedPostAttribute?.( repeatField() )?.pattern;

		return (
			Boolean( repeats ) &&
			hasStarted(
				editor.getCurrentPostAttribute?.( 'status' ),
				editor.getCurrentPostAttribute?.( 'meta' )?.gatherpress_datetime,
			)
		);
	}, [] );
}
