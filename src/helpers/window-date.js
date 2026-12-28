/**
 * WordPress dependencies
 */
import { dateI18n } from '@wordpress/date';

/**
 * Internal dependencies
 */
import {
	createMomentWithTimezone,
	getTimezone,
	removeNonTimePHPFormatChars,
	removeTimePHPFormatChars,
} from './datetime';
import { getFromSettings } from './editor-settings';

/**
 * Counts back from an event's start.
 *
 * Mirrors `Window_Offset` in PHP: hours, and an amount of 0, count to the
 * minute, and units made of whole days to one end of the day.
 *
 * @since TBD
 *
 * @param {string}  value        The stored offset, such as `2*168` for 2 weeks.
 * @param {string}  start        The event's start, in its timezone.
 * @param {string}  timezone     The event's timezone.
 * @param {boolean} showTimezone Whether the event names its timezone.
 * @param {string}  edge         The end of the day a day counts to, `startOf` or `endOf`.
 *
 * @return {{date: string, timezone: string, isExact: boolean, showTimezone: boolean}|null} The moment, or null when nothing says.
 */
function countBack( value, start, timezone, showTimezone, edge ) {
	const match = /^(\d+)\*(\d+)$/.exec( value ?? '' );

	if ( ! match || ! start ) {
		return null;
	}

	const zone = getTimezone( timezone );
	const hours = Number( match[ 1 ] ) * Number( match[ 2 ] );
	const isExact = 0 === hours || 0 !== Number( match[ 2 ] ) % 24;
	const moment = createMomentWithTimezone( start, zone );

	if ( isExact ) {
		moment.subtract( hours, 'hours' );
	} else {
		moment.subtract( hours / 24, 'days' )[ edge ]( 'day' );
	}

	return { date: moment.toISOString(), timezone: zone, isExact, showTimezone };
}

/**
 * When an event opens for RSVPs. Days count to the beginning of the day.
 *
 * @since TBD
 *
 * @param {string}  value        The stored offset, such as `2*168` for 2 weeks.
 * @param {string}  start        The event's start, in its timezone.
 * @param {string}  timezone     The event's timezone.
 * @param {boolean} showTimezone Whether the event names its timezone.
 *
 * @return {Object|null} What `countBack()` gives.
 */
export const getOpening = ( value, start, timezone, showTimezone ) =>
	countBack( value, start, timezone, showTimezone, 'startOf' );

/**
 * When an event closes for RSVPs. Days count to the end of the day.
 *
 * @since TBD
 *
 * @param {string}  value        The stored offset, such as `2*24` for 2 days.
 * @param {string}  start        The event's start, in its timezone.
 * @param {string}  timezone     The event's timezone.
 * @param {boolean} showTimezone Whether the event names its timezone.
 *
 * @return {Object|null} What `countBack()` gives.
 */
export const getClosing = ( value, start, timezone, showTimezone ) =>
	countBack( value, start, timezone, showTimezone, 'endOf' );

/**
 * The format in brackets that new content starts with: the site's own for a date and a time.
 *
 * @since TBD
 *
 * @return {string} The format, in brackets.
 */
export function getDefaultPlaceholder() {
	const format = `${ getFromSettings( 'dateFormat' ) } ${ getFromSettings( 'timeFormat' ) }`;

	// A site's format such as "Ymd" would read as a word in brackets, and one with brackets would end early.
	const isUsable = isDateFormat( format ) && ! /[[\]<>]/.test( format );

	return `[${ isUsable ? format : 'F j, Y g:i a' }]`;
}

/**
 * Whether text in brackets is a date format, rather than words.
 *
 * Keep the same as `Window_Date::is_format()` in PHP, which explains the rule.
 *
 * @since TBD
 *
 * @param {string} text The text inside the brackets.
 *
 * @return {boolean} True for a date format.
 */
export function isDateFormat( text ) {
	const codes = text.replace( /\\./gsu, ' ' );

	return (
		/[dDjlFmMnYygGhH]/.test( codes ) &&
		! /[A-Za-z]{3}|[bCEfJkKqQRVxX]/.test( codes )
	);
}

/**
 * Formats when an event opens or closes. Mirrors `Window_Offset::display_format()` in PHP.
 *
 * @since TBD
 *
 * @param {string} format A PHP date format.
 * @param {Object} moment What `getOpening()` or `getClosing()` gives.
 *
 * @return {string} The date.
 */
function formatWindowDate( format, moment ) {
	const { date, timezone, isExact, showTimezone } = moment;
	const hasTime = '' !== removeNonTimePHPFormatChars( format );
	let shown = format;

	if ( hasTime && ! isExact ) {
		shown = removeTimePHPFormatChars( format ) || format;
	} else if ( hasTime && showTimezone && ! /[eTPpOcr]/.test( format.replace( /\\./gs, '' ) ) ) {
		shown = `${ format } T`;
	}

	return dateI18n( shown, date, timezone );
}

/**
 * Replaces each date format in brackets with when RSVPs open or closed, for the editor's preview.
 *
 * @since TBD
 *
 * @param {string}      html   The block's text, with its markup.
 * @param {Object|null} moment What `getOpening()` or `getClosing()` gives.
 *
 * @return {string} The text to show, unchanged when nothing says when.
 */
export function fillWindowDate( html, moment ) {
	if ( ! moment ) {
		return html;
	}

	// Tags match first and stay as they are, so brackets in a link's address do too.
	return html.replace( /<(?:"[^"]*"|'[^']*'|[^'">])*>|\[([^[\]<>]+)\]/g, ( match, text ) => {
		const format = text?.replaceAll( '&nbsp;', '\u00a0' );

		return format && isDateFormat( format ) ? formatWindowDate( format, moment ) : match;
	} );
}
