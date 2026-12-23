/**
 * External dependencies
 */
import { describe, expect, it } from '@jest/globals';

/**
 * Internal dependencies
 */
import { TEMPLATE } from '@src/blocks/date-template/template';
import { removeTimePHPFormatChars } from '@src/helpers/datetime';

describe( 'Date Template default blocks', () => {
	it( 'drop the "@" with the time for an all-day date', () => {
		expect( removeTimePHPFormatChars( TEMPLATE[ 0 ][ 1 ].startDateFormat ) ).toBe( 'M j' );
	} );
} );
