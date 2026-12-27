/**
 * External dependencies
 */
import { describe, expect, it } from '@jest/globals';

/**
 * Internal dependencies
 */
import { withEnd, withStart } from '@src/components/OccurrenceDates/helpers';

const EVENING = { start: '2099-01-12 19:00:00', end: '2099-01-12 20:30:00' };
const TWO_DAYS = { start: '2099-01-12 00:00:00', end: '2099-01-13 23:59:59' };

describe( 'withStart', () => {
	it( 'keeps the length', () => {
		expect( withStart( EVENING, '2099-01-13T18:00:00', false ) ).toEqual( {
			start: '2099-01-13 18:00:00',
			end: '2099-01-13 19:30:00',
		} );
	} );

	it( 'keeps the length by the clock when the clocks change between', () => {
		expect( withStart( EVENING, '2099-03-07T23:30:00', false ).end ).toBe( '2099-03-08 01:00:00' );
	} );

	it( 'lasts as long as scheduled when the clocks go back during it', () => {
		const repeated = { start: '2026-11-01 01:30:00', end: '2026-11-01 01:30:00' };

		expect( withStart( repeated, '2026-11-02T01:30:00', false, 3600 ) ).toEqual( {
			start: '2026-11-02 01:30:00',
			end: '2026-11-02 02:30:00',
		} );
	} );

	it( 'moves whole days when it is all day', () => {
		expect( withStart( TWO_DAYS, '2099-01-20T15:00:00', true ) ).toEqual( {
			start: '2099-01-20 00:00:00',
			end: '2099-01-21 23:59:59',
		} );
	} );
} );

describe( 'withEnd', () => {
	it( 'changes only the end when it is after the start', () => {
		expect( withEnd( EVENING, '2099-01-12T22:00:00', false ) ).toEqual( {
			start: '2099-01-12 19:00:00',
			end: '2099-01-12 22:00:00',
		} );
		expect( withEnd( TWO_DAYS, '2099-01-12T10:00:00', true ) ).toEqual( {
			start: '2099-01-12 00:00:00',
			end: '2099-01-12 23:59:59',
		} );
	} );

	it.each( [ '2099-01-12T19:00:00', '2099-01-11T19:00:00' ] )( 'moves the start to before an end at %s', ( picked ) => {
		const { start, end } = withEnd( EVENING, picked, false );

		expect( end ).toBe( picked.replace( 'T', ' ' ) );
		expect( start ).toBe( `${ picked.slice( 0, 10 ) } 17:30:00` );
	} );

	it( 'moves whole days when it is all day', () => {
		expect( withEnd( TWO_DAYS, '2099-01-08T10:00:00', true ) ).toEqual( {
			start: '2099-01-07 00:00:00',
			end: '2099-01-08 23:59:59',
		} );
	} );
} );
