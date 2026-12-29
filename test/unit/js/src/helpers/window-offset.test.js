/**
 * External dependencies
 */
import { describe, expect, it } from '@jest/globals';

/**
 * Internal dependencies
 */
import { formatWindowOffset, parseWindowOffset } from '@src/helpers/window-offset';
import { printConfig } from '../../print-config';

describe( 'window offset helpers', () => {
	const units = [ 1, 24, 168 ];

	it.each( [
		[ '2*1', 2, 1 ],
		[ '30*24', 30, 24 ],
		[ '2*168', 2, 168 ],
	] )( 'reads and writes %s', ( value, amount, unit ) => {
		expect( parseWindowOffset( value, units ) ).toEqual( { amount, unit } );
		expect( formatWindowOffset( amount, unit ) ).toBe( value );
	} );

	it( 'reads anything else as none', () => {
		expect( parseWindowOffset( '', units ) ).toBeNull();
		expect( parseWindowOffset( '2 weeks', units ) ).toBeNull();
	} );

	it.each( [
		[ '1*336', 2, 168 ],
		[ '1*240', 10, 24 ],
		[ '3*12', 36, 1 ],
		[ '2*12', 24, 1 ],
	] )( 'reads %s in the longest unit that fits', ( value, amount, unit ) => {
		expect( parseWindowOffset( value, units ) ).toEqual( { amount, unit } );
	} );

	it( 'keeps the amount in range', () => {
		expect( formatWindowOffset( '', 24 ) ).toBe( '' );
		expect( formatWindowOffset( '-3', 24 ) ).toBe( '' );
		expect( formatWindowOffset( '5000', 24 ) ).toBe( '999*24' );
	} );

	it( 'keeps to the largest amount the server sends', () => {
		printConfig( { rsvpWindowMaxAmount: 50 } );

		expect( formatWindowOffset( '5000', 24 ) ).toBe( '50*24' );
	} );
} );
