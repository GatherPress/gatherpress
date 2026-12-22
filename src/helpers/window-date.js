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

/**
 * When an event opens for RSVPs, counted back from its start.
 *
 * Mirrors `Window_Offset::before()` in PHP: hours count back to the minute,
 * and units made of whole days give the beginning of the day.
 *
 * @since TBD
 *
 * @param {string}  value        The stored offset, such as `2*168` for 2 weeks.
 * @param {string}  start        The event's start, in its timezone.
 * @param {string}  timezone     The event's timezone.
 * @param {boolean} showTimezone Whether the event names its timezone.
 *
 * @return {{date: string, timezone: string, isExact: boolean, showTimezone: boolean}|null} When it opens, or null when nothing says.
 */
export function getOpening( value, start, timezone, showTimezone ) {
	const match = /^(\d+)\*(\d+)$/.exec( value ?? '' );

	if ( ! match || ! start ) {
		return null;
	}

	const zone = getTimezone( timezone );
	const hours = Number( match[ 1 ] ) * Number( match[ 2 ] );
	const isExact = 0 !== Number( match[ 2 ] ) % 24;
	const opens = createMomentWithTimezone( start, zone );

	if ( isExact ) {
		opens.subtract( hours, 'hours' );
	} else {
		opens.subtract( hours / 24, 'days' ).startOf( 'day' );
	}

	return { date: opens.toISOString(), timezone: zone, isExact, showTimezone };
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
 * Formats when an event opens. Mirrors `Window_Offset::display_format()` in PHP.
 *
 * @since TBD
 *
 * @param {string} format  A PHP date format.
 * @param {Object} opening What `getOpening()` gives.
 *
 * @return {string} The date.
 */
function formatWindowDate( format, opening ) {
	const { date, timezone, isExact, showTimezone } = opening;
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
 * Replaces each date format in brackets with when RSVPs open, for the editor's preview.
 *
 * @since TBD
 *
 * @param {string}      html    The block's text, with its markup.
 * @param {Object|null} opening What `getOpening()` gives.
 *
 * @return {string} The text to show, unchanged when nothing says when RSVPs open.
 */
export function fillWindowDate( html, opening ) {
	if ( ! opening ) {
		return html;
	}

	// Tags match first and stay as they are, so brackets in a link's address do too.
	return html.replace( /<(?:"[^"]*"|'[^']*'|[^'">])*>|\[([^[\]<>]+)\]/g, ( match, text ) => {
		const format = text?.replaceAll( '&nbsp;', '\u00a0' );

		return format && isDateFormat( format ) ? formatWindowDate( format, opening ) : match;
	} );
}
