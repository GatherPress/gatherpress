/**
 * External dependencies
 */
import { describe, expect, it } from '@jest/globals';
import { renderHook } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { useDateOffsetHelp } from '@src/blocks/calendar/hooks/use-date-offset-help';

describe( 'useDateOffsetHelp', () => {
	it.each( [
		[ undefined, undefined, 'Showing current month' ],
		[ 0, 'week', 'Showing current week' ],
		[ 0, 'day', 'Showing today' ],
		[ 2, 'month', 'Showing 2 month(s) ahead' ],
		[ -2, 'month', 'Showing 2 month(s) ago' ],
		[ 3, 'week', 'Showing 3 week(s) ahead' ],
		[ -3, 'week', 'Showing 3 week(s) ago' ],
		[ 4, 'day', 'Showing 4 day(s) ahead' ],
		[ -4, 'day', 'Showing 4 day(s) ago' ],
	] )( 'says what an offset of %s in a %s shows', ( modifier, viewType, expected ) => {
		expect( renderHook( () => useDateOffsetHelp( modifier, viewType ) ).result.current ).toBe( expected );
	} );
} );
