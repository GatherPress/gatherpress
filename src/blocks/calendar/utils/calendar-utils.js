/**
 * Core calendar calculation and configuration utilities.
 *
 * @package
 * @since 0.37.0
 */

import { dateI18n, getSettings } from '@wordpress/date';
import { select } from '@wordpress/data';

import { getConfig } from '../../../helpers/config';

// Re-export decomposed helpers so existing imports remain backward-compatible:
export * from './grid-builder';
export * from './block-sync-utils';

/**
 * The names of the days of the week, from Sunday (0) to Saturday (6), as the server sends them from `Week::DAY_SLUGS`.
 *
 * @since TBD
 *
 * @return {string[]} Lowercase English names.
 */
export const weekdaySlugs = () =>
	getConfig( 'calendarWeekdays', [
		'sunday',
		'monday',
		'tuesday',
		'wednesday',
		'thursday',
		'friday',
		'saturday',
	] );

/**
 * The most units each view shows, as the server sends them from `Date_Range::MAX_UNITS`.
 *
 * @since TBD
 *
 * @return {{month: number, week: number, day: number}} The limits, by view type.
 */
export const maxViewUnits = () =>
	getConfig( 'calendarMaxUnits', { month: 12, week: 5, day: 7 } );

/**
 * Retrieves the start of week setting, syncing directly with PHP's setting.
 *
 * @return {number} Start of week index (0 = Sunday, 1 = Monday).
 */
export function getStartOfWeek() {
	const settings = select( 'core/editor' )?.getEditorSettings?.();
	const wpStartOfWeek = Number( settings?.gatherpress?.startOfWeek );
	if ( ! Number.isNaN( wpStartOfWeek ) ) {
		return wpStartOfWeek;
	}
	const dateSettings = getSettings();
	return Number( dateSettings?.l10n?.startOfWeek ?? 0 );
}

/**
 * Retrieves the days of the week considered weekend days in the editor.
 * Defaults to [ 0, 6 ] (Sunday and Saturday).
 *
 * Cultural Context:
 * - Western standard: Saturday (6) and Sunday (0).
 * - Middle East & North Africa (e.g. Egypt, Saudi Arabia): Friday (5) and Saturday (6).
 * - Israel: Friday (5) and Saturday (6).
 * - Iran: Friday (5) only.
 * - Nepal: Saturday (6) only.
 *
 * @return {number[]} Array of weekend day integers (0 = Sunday, 6 = Saturday).
 */
export function getWeekendDays() {
	const settings = select( 'core/editor' )?.getEditorSettings?.();
	return Array.isArray( settings?.gatherpress?.weekendDays )
		? settings.gatherpress.weekendDays
		: [ 0, 6 ];
}

/**
 * Checks whether a day of the week is considered a weekend day.
 *
 * @param {number} dayOfWeek Day of the week integer (0-6).
 * @return {boolean} True if weekend.
 */
export function isWeekendDay( dayOfWeek ) {
	return getWeekendDays().includes( dayOfWeek );
}

/**
 * Retrieves the maximum number of posts to query for calendar display.
 *
 * @return {number} Maximum number of posts to query.
 */
export function getPostsPerPage() {
	const settings = select( 'core/editor' )?.getEditorSettings?.();
	const postsPerPage = Number( settings?.gatherpress?.postsPerPage );

	return ! Number.isNaN( postsPerPage ) && 0 < postsPerPage
		? postsPerPage
		: 500;
}

/**
 * Retrieves the hours in each labeled row of the time grid.
 *
 * The value comes from the gatherpress_calendar_time_slot_duration filter, as
 * on the front end. A value below 1 becomes 1, and a fraction is cut to a
 * whole number, as PHP's (int) cast does.
 *
 * @return {number} Hours per row, 1 or more.
 */
export function getTimeSlotDuration() {
	const settings = select( 'core/editor' )?.getEditorSettings?.();
	const slotHours = Math.floor( Number( settings?.gatherpress?.timeSlotDuration ) );

	return 1 <= slotHours ? slotHours : 1;
}

/**
 * Builds the REST API taxonomy arguments from a Query Loop taxQuery.
 *
 * Mirrors core's Post Template: the REST API takes each taxonomy by its
 * rest_base, and excluded terms with an "_exclude" suffix. The taxQuery is
 * { include: { slug: [ ids ] }, exclude: { ... } }, or { slug: [ ids ] } in
 * Query Loops saved before the include and exclude lists.
 *
 * @since 0.37.0
 *
 * @param {Object|undefined} taxQuery   Query Loop taxQuery attribute.
 * @param {Array<Object>}    taxonomies Taxonomy records with slug and rest_base.
 *
 * @return {Object} REST arguments, for example { venues: [ 15 ], categories_exclude: [ 3 ] }.
 */
export function buildTaxQueryArgs( taxQuery, taxonomies = [] ) {
	if ( ! taxQuery || 'object' !== typeof taxQuery ) {
		return {};
	}

	const hasLists = 'include' in taxQuery || 'exclude' in taxQuery;
	const build = ( terms, suffix = '' ) =>
		Object.entries( terms || {} ).reduce( ( args, [ slug, termIds ] ) => {
			const taxonomy = taxonomies.find( ( item ) => item.slug === slug );
			if ( taxonomy?.rest_base && termIds?.length ) {
				args[ taxonomy.rest_base + suffix ] = termIds;
			}
			return args;
		}, {} );

	if ( ! hasLists ) {
		return build( taxQuery );
	}

	return {
		...build( taxQuery.include ),
		...build( taxQuery.exclude, '_exclude' ),
	};
}

/**
 * Gives a repeating event one entry per occurrence the REST API listed for the calendar's range.
 *
 * An entry keeps what its occurrence sets for itself, in `gatherpress_occurrence_override`, and its status, in
 * `gatherpress_occurrence_status`.
 *
 * @since TBD
 *
 * @param {Array<Object>} posts Post records.
 * @param {Object|null}   dates Each event's occurrences in the range, by post ID, or null until they load.
 *
 * @return {Array<Object>} The posts, with each listed event repeated for its occurrences.
 */
export function expandEventOccurrences( posts, dates ) {
	if ( ! dates ) {
		return posts;
	}

	return posts.flatMap( ( post ) => {
		const listed = dates[ post?.id ];

		// An empty list is no occurrence to show, such as when the calendar is filtered by another venue.
		if ( ! listed ) {
			return [ post ];
		}

		return listed.map( ( date ) => ( {
			...post,
			gatherpress_recurrence_id: date.recurrence_id,
			...( date.override ? { gatherpress_occurrence_override: date.override } : {} ),
			...( date.status ? { gatherpress_occurrence_status: date.status } : {} ),
			meta: {
				...post.meta,
				gatherpress_datetime_start: date.start,
				gatherpress_datetime_end: date.end,
				gatherpress_is_all_day: date.is_all_day,
				gatherpress_timezone: date.timezone,
			},
		} ) );
	} );
}

/**
 * Each event's occurrences from the REST records that list them, by post ID.
 *
 * @since TBD
 *
 * @param {Array<Object>} records REST records with `id` and `gatherpress_occurrences`.
 *
 * @return {Object} The occurrences, by post ID.
 */
export function occurrencesById( records ) {
	return Object.fromEntries( records.map( ( record ) => [ record.id, record.gatherpress_occurrences ] ) );
}

/**
 * The occurrence a calendar entry gives its blocks in `gatherpress/occurrence`.
 *
 * It carries what the occurrence sets for itself in `override`, and its `status`, so the blocks show it, as in the
 * Event Query.
 *
 * @since TBD
 *
 * @param {Object|number} post     The entry's post record, or its ID.
 * @param {number}        postId   The entry's post ID.
 * @param {boolean}       isAllDay Whether the entry is all day.
 *
 * @return {Object|undefined} The occurrence, or undefined for an entry that isn't one occurrence of a series.
 */
export function entryOccurrence( post, postId, isAllDay ) {
	if ( ! post?.gatherpress_recurrence_id ) {
		return undefined;
	}

	return {
		post_id: postId,
		recurrence_id: post.gatherpress_recurrence_id,
		start: post.meta?.gatherpress_datetime_start,
		end: post.meta?.gatherpress_datetime_end,
		is_all_day: isAllDay,
		timezone: post.meta?.gatherpress_timezone,
		...( post.gatherpress_occurrence_override ? { override: post.gatherpress_occurrence_override } : {} ),
		...( post.gatherpress_occurrence_status ? { status: post.gatherpress_occurrence_status } : {} ),
	};
}

/**
 * The key of a calendar entry among a day's entries.
 *
 * One occurrence of a series is keyed by its event, recurrence ID and timezone, since two rules can give one ID in
 * different timezones.
 *
 * @since TBD
 *
 * @param {Object|number} post  The entry's post record, or its ID.
 * @param {number}        index The entry's place in the day.
 *
 * @return {string|number} The key.
 */
export function entryKey( post, index ) {
	if ( post?.gatherpress_recurrence_id ) {
		return `${ post.id }-${ post.gatherpress_recurrence_id }-${ post.meta?.gatherpress_timezone ?? '' }`;
	}

	return post?.id ?? index;
}

/**
 * Computes table grid column count based on view type, weekend visibility, and time grid gutter.
 *
 * @param {string}  viewType      View type ('month', 'week', 'day').
 * @param {boolean} showWeekends  Whether weekends are shown.
 * @param {number}  unitCount     Number of units to show.
 * @param {boolean} hasTimeGutter Whether the time gutter column is active.
 *
 * @return {number} Total grid column count.
 */
export function getColumnsCount(
	viewType = 'month',
	showWeekends = true,
	unitCount = 1,
	hasTimeGutter = false,
) {
	let columns = 7;

	if ( 'day' === viewType ) {
		columns = Math.max( 1, Number( unitCount ) || 1 );
	} else {
		const workdayCount = 7 - getWeekendDays().length;
		columns = showWeekends ? 7 : workdayCount;
	}

	// Only Day and Week views can have a time gutter
	if ( hasTimeGutter && ( 'day' === viewType || 'week' === viewType ) ) {
		columns += 1;
	}

	return columns;
}

/**
 * Get day names based on start of week setting.
 *
 * Uses WordPress dateI18n to get properly localized day names that respect
 * the site's language settings. The order of days is adjusted based on the
 * start_of_week option (e.g., Monday-first vs Sunday-first).
 *
 * How it works:
 * 1. Start with a known Sunday (2024-01-07)
 * 2. For each day of the week, calculate which day it should be based on startOfWeek
 * 3. Use dateI18n with 'D' format to get the translated abbreviated day name
 *
 * @since 0.37.0
 *
 * @param {number}  startOfWeek  - Start of week (0=Sunday, 1=Monday, 2=Tuesday, etc.).
 * @param {boolean} showWeekends - Whether to include weekend days.
 *
 * @return {Array<string>} Array of day name labels in the correct order.
 *
 * @example
 * // Sunday-first week (US style)
 * getDayNames(0) // Returns ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat']
 *
 * @example
 * // Monday-first week (European style)
 * getDayNames(1) // Returns ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun']
 */
export function getDayNames( startOfWeek = 0, showWeekends = true ) {
	const days = [];

	// Base date: 2024-01-07 is a Sunday (day 0).
	// We use a fixed date at noon UTC and format in UTC so timezone shifts
	// never change the day name.
	const baseSunday = new Date( '2024-01-07T12:00:00Z' );

	for ( let i = 0; 7 > i; i++ ) {
		// Calculate the day of week (0=Sunday, 6=Saturday).
		// The modulo ensures we wrap around (e.g., day 7 becomes day 0).
		const dayOfWeek = ( startOfWeek + i ) % 7;

		if ( ! showWeekends && isWeekendDay( dayOfWeek ) ) {
			continue;
		}

		// Create a date for this day of week by adding days to base Sunday in UTC.
		const dayDate = new Date( baseSunday );
		dayDate.setUTCDate( baseSunday.getUTCDate() + dayOfWeek );

		// Get the abbreviated day name using dateI18n for proper localization.
		// 'D' format returns the abbreviated day name (e.g., 'Mon', 'Tue', etc.).
		// This respects the site's language setting via WordPress core.
		// Format in UTC for proper localization without site timezone shift.
		days.push( dateI18n( 'D', dayDate, 'UTC' ) );
	}

	return days;
}

/**
 * Generate the twelve month options for the month picker.
 *
 * @since 0.37.0
 *
 * @return {Array<Object>} Array of month options, each containing:
 *   - {string} value - Month number in format "MM"
 *   - {string} label - Localized month name (e.g., "January")
 */
export function generateMonthOptions() {
	const options = [];

	for ( let month = 1; 12 >= month; month++ ) {
		// The 15th at noon: a timezone offset cannot move it to another month.
		const date = new Date( 2024, month - 1, 15, 12, 0, 0 );
		options.push( {
			value: String( month ).padStart( 2, '0' ),
			label: dateI18n( 'F', date ),
		} );
	}

	return options;
}
