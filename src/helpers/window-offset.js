/**
 * Internal dependencies
 */
import { getConfig } from './config';

/**
 * The largest amount, in any unit, as the server sends it from `Window_Offset::MAX_AMOUNT`.
 *
 * @since TBD
 *
 * @return {number} The amount.
 */
export const maxAmount = () => getConfig( 'rsvpWindowMaxAmount', 999 );

/**
 * Reads a stored offset, such as `2*168` for 2 weeks.
 *
 * A unit that isn't offered is read as the longest one that fits the same
 * length exactly.
 *
 * @since TBD
 *
 * @param {string}   value The stored value.
 * @param {number[]} units The units offered, as their length in hours.
 *
 * @return {{amount: number, unit: number}|null} The amount and its unit, or null when there is none.
 */
export function parseWindowOffset( value, units ) {
	const match = /^(\d+)\*(\d+)$/.exec( value );

	if ( ! match ) {
		return null;
	}

	const amount = Number( match[ 1 ] );
	const unit = Number( match[ 2 ] );

	if ( units.includes( unit ) ) {
		return { amount, unit };
	}

	const hours = amount * unit;
	// A time of day stays one: 2 units of 12 hours are 24 hours, not a day.
	const longest = Math.max(
		...units.filter(
			( length ) => 0 === hours % length && ( 0 === unit % 24 || 0 !== length % 24 ),
		),
	);

	return { amount: hours / longest, unit: longest };
}

/**
 * Turns an amount and its unit into the value to store.
 *
 * @since TBD
 *
 * @param {number|string} amount How many of the unit.
 * @param {number|string} unit   The unit's length in hours.
 * @param {number}        min    The smallest amount.
 *
 * @return {string} The value, or empty when there is no amount.
 */
export function formatWindowOffset( amount, unit, min = 1 ) {
	const whole = Math.min( maxAmount(), parseInt( amount, 10 ) );

	return whole >= min ? `${ whole }*${ unit }` : '';
}
