/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	convertPHPToMomentFormat,
	createMomentWithTimezone,
	getTimezone,
	getUtcOffset,
	isManualOffset,
	removeNonTimePHPFormatChars,
	removeTimePHPFormatChars,
} from '../../helpers/datetime';
import { getFromConfig, getFromSettings } from '../../helpers/editor-settings';

/**
 * The separator shown when the block sets none.
 *
 * Comes from `Event::get_datetime_separator()`, so it carries the
 * `gatherpress_datetime_separator` filter the front end applies. An empty
 * filtered separator stays empty.
 *
 * @since 0.36.0
 *
 * @return {string} The default separator.
 */
export const getDefaultSeparator = () =>
	getFromConfig( 'datetimeSeparator' ) ?? __( 'to', 'gatherpress' );

/**
 * Formats an event's date, as `Event::get_display_datetime()` does on the page.
 *
 * @since TBD
 *
 * @param {string}  dateTimeStart
 * @param {string}  dateTimeEnd
 * @param {string}  timezone
 * @param {string}  startFormat
 * @param {string}  endFormat
 * @param {string}  separator
 * @param {string}  showTimezone
 * @param {boolean} isAllDay
 * @param {string}  timezonePreference
 *
 * @return {string} Displayed date.
 */
export const displayDateTime = (
	dateTimeStart,
	dateTimeEnd,
	timezone,
	startFormat,
	endFormat,
	separator,
	showTimezone,
	isAllDay = false,
	timezonePreference = '',
) => {
	const dateFormat = getFromSettings( 'dateFormat' );
	const timeFormat = getFromSettings( 'timeFormat' );
	const globalShowTimezone = getFromSettings( 'showTimezone' );
	// The site keeps its date and time formats separately, so an all-day
	// event simply uses the date one. Mirrors `Event::get_display_formats()`.
	const fullFormat = isAllDay ? dateFormat : `${ dateFormat } ${ timeFormat }`;

	// Wanting a time on the face of it means the event is not all day, so a
	// format saved on the block loses its time rather than printing the
	// day's boundary as though someone chose it.
	if ( isAllDay ) {
		startFormat = removeTimePHPFormatChars( startFormat );
		endFormat = removeTimePHPFormatChars( endFormat );
	}

	timezone = getTimezone( timezone );
	let sameStartEndDay = false;

	// Compare the days themselves, as `Event::is_same_date()` does. A site's
	// date format may leave out the day, such as `F Y`.
	if ( dateTimeStart && dateTimeEnd ) {
		const sameDayFormat = 'YYYY-MM-DD';
		sameStartEndDay =
			createMomentWithTimezone( dateTimeStart, timezone ).format( sameDayFormat ) ===
			createMomentWithTimezone( dateTimeEnd, timezone ).format( sameDayFormat );
	}

	const parts = [];

	// Add start date/time.
	if ( dateTimeStart ) {
		startFormat = convertPHPToMomentFormat(
			startFormat || fullFormat,
		);
		parts.push( createMomentWithTimezone( dateTimeStart, timezone ).format( startFormat ) );
	}

	// Determine end date/time.
	if ( dateTimeEnd ) {
		// Fall formatting back to default.
		endFormat = endFormat || fullFormat;

		// Remove non-time characters from PHP date format if start and end
		// are on the same day. An all-day event has no time left to show, so
		// its end drops out entirely.
		if ( sameStartEndDay ) {
			endFormat = isAllDay ? '' : removeNonTimePHPFormatChars( endFormat );
		}

		// There may be no valid PHP date/time chars left after the removal.
		if ( ! endFormat ) {
			dateTimeEnd = false;
		}
	}

	// Add separator if start + end date/time(s).
	if ( dateTimeStart && dateTimeEnd ) {
		parts.push( separator || getDefaultSeparator() );
	}

	// Add end date/time.
	if ( dateTimeEnd && endFormat ) {
		endFormat = convertPHPToMomentFormat( endFormat );
		parts.push( createMomentWithTimezone( dateTimeEnd, timezone ).format( endFormat ) );
	}

	// Add timezone, event first. Mirrors `Event::get_display_datetime()`: an
	// event that says either way is answered before the block is asked, and
	// saying nothing leaves the block to it.
	const namesTimezone =
		'never' === timezonePreference
			? false
			: 'always' === timezonePreference ||
				( showTimezone ? 'yes' === showTimezone : globalShowTimezone );

	if ( namesTimezone ) {
		if ( isManualOffset( timezone ) ) {
			// For manual offsets, display them as GMT+/-offset.
			// Convert +05:30 to GMT+0530, -04:30 to GMT-0430, +00:00 to GMT+0000.
			const sign = timezone.charAt( 0 );
			const offset = timezone.substring( 1 ).replace( ':', '' );
			parts.push( `GMT${ sign }${ offset }` );
		} else {
			// For IANA timezones, use the timezone abbreviation.
			parts.push(
				createMomentWithTimezone( dateTimeEnd || dateTimeStart, timezone )
					.format( 'z' ),
			);
		}
	}

	// Add UTC offset if GMT (invalid site timezone).
	parts.push( getUtcOffset( timezone ) );

	// The filter removes empty values.
	return parts.filter( Boolean ).join( ' ' );
};
