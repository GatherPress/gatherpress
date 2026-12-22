/**
 * External dependencies
 */
import { describe, expect, it } from '@jest/globals';

/**
 * Internal dependencies
 */
import { formatLeadTime, parseLeadTime } from '@src/helpers/lead-time';

describe( 'lead time helpers', () => {
	it.each( [
		[ 'PT2H', 2, 'hours' ],
		[ 'P30D', 30, 'days' ],
		[ 'P2W', 2, 'weeks' ],
	] )( 'reads and writes %s', ( duration, amount, unit ) => {
		expect( parseLeadTime( duration ) ).toEqual( { amount, unit } );
		expect( formatLeadTime( amount, unit ) ).toBe( duration );
	} );

	it( 'reads anything else as none', () => {
		expect( parseLeadTime( '' ) ).toBeNull();
		expect( parseLeadTime( 'P1M' ) ).toBeNull();
	} );

	it( 'keeps the amount in range', () => {
		expect( formatLeadTime( '', 'days' ) ).toBe( '' );
		expect( formatLeadTime( '-3', 'days' ) ).toBe( '' );
		expect( formatLeadTime( '5000', 'days' ) ).toBe( 'P999D' );
	} );
} );
