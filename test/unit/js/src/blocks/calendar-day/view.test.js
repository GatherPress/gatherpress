/**
 * External dependencies
 */
import { afterEach, beforeEach, describe, expect, it, jest } from '@jest/globals';

jest.mock(
	'@wordpress/interactivity',
	() => {
		const stores = {};

		return {
			store: ( name, config ) => ( stores[ name ] ??= config ),
			getContext: jest.fn(),
		};
	},
	{ virtual: true },
);

/**
 * WordPress dependencies
 */
import { getContext, store } from '@wordpress/interactivity';

/**
 * Internal dependencies
 */
import '@src/blocks/calendar-day/view';

const { state } = store( 'gatherpress/calendar-day' );

/**
 * What the calendar says of a day.
 *
 * @param {Object|undefined} context The cell's context.
 *
 * @return {Object} The day's state.
 */
const stateOf = ( context ) => {
	getContext.mockReturnValue( context );

	const { isToday, isPast, isFuture, ariaCurrent } = state;

	return { isToday, isPast, isFuture, ariaCurrent };
};

describe( 'the state of a calendar day, on a page cached earlier', () => {
	beforeEach( () => {
		// Late in the evening on the viewer's clock, on a date with one digit in the month and day.
		jest.useFakeTimers().setSystemTime( new Date( 2027, 0, 5, 23, 30 ) );
	} );

	afterEach( () => {
		jest.useRealTimers();
	} );

	it( 'follows the viewer\'s own date', () => {
		expect( stateOf( { date: '2027-01-05' } ) ).toEqual( {
			isToday: true,
			isPast: false,
			isFuture: false,
			ariaCurrent: 'date',
		} );
		expect( stateOf( { date: '2027-01-04' } ) ).toEqual( {
			isToday: false,
			isPast: true,
			isFuture: false,
			ariaCurrent: false,
		} );
		expect( stateOf( { date: '2027-01-06' } ) ).toEqual( {
			isToday: false,
			isPast: false,
			isFuture: true,
			ariaCurrent: false,
		} );
	} );

	it.each( [ [ {} ], [ undefined ] ] )( 'is none of them for a cell without a date', ( context ) => {
		const { ariaCurrent, ...rest } = stateOf( context );

		expect( rest ).toEqual( { isToday: false, isPast: false, isFuture: false } );
		expect( ariaCurrent ).toBe( false );
	} );
} );
