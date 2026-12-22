/**
 * The largest amount, in any unit. Matches `Lead_Time::MAX_AMOUNT` in PHP.
 *
 * @since TBD
 *
 * @type {number}
 */
export const MAX_AMOUNT = 999;

/**
 * Reads a stored lead time, an ISO 8601 duration such as `PT2H`, `P30D` or `P2W`.
 *
 * @since TBD
 *
 * @param {string} duration The duration.
 *
 * @return {{amount: number, unit: string}|null} The amount and its unit, or null when there is none.
 */
export function parseLeadTime( duration ) {
	const match = /^P(?:T(\d+)H|(\d+)([DW]))$/.exec( duration );

	if ( ! match ) {
		return null;
	}

	if ( match[ 1 ] ) {
		return { amount: Number( match[ 1 ] ), unit: 'hours' };
	}

	return { amount: Number( match[ 2 ] ), unit: 'W' === match[ 3 ] ? 'weeks' : 'days' };
}

/**
 * Turns an amount and its unit into the duration to store.
 *
 * @since TBD
 *
 * @param {number|string} amount How many of the unit.
 * @param {string}        unit   The unit: `hours`, `days` or `weeks`.
 *
 * @return {string} The duration, or empty when there is no amount.
 */
export function formatLeadTime( amount, unit ) {
	const whole = Math.min( MAX_AMOUNT, parseInt( amount, 10 ) || 0 );

	if ( 1 > whole ) {
		return '';
	}

	return {
		hours: `PT${ whole }H`,
		days: `P${ whole }D`,
		weeks: `P${ whole }W`,
	}[ unit ];
}
