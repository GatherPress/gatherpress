/**
 * External dependencies
 */
import { describe, expect, it } from '@jest/globals';

/**
 * Internal dependencies
 */
import { listsEachDate } from '@src/variations/core/query/each-date';

describe( 'listsEachDate', () => {
	it( 'lists each date when List Each Date is on', () => {
		expect( listsEachDate( { gatherpress_occurrences: 1 } ) ).toBe( true );
	} );

	it( 'reads true and "1" as on, as the server does', () => {
		expect( listsEachDate( { gatherpress_occurrences: true } ) ).toBe( true );
		expect( listsEachDate( { gatherpress_occurrences: '1' } ) ).toBe( true );
		expect( listsEachDate( { gatherpress_occurrences: '0' } ) ).toBe( false );
		expect( listsEachDate( undefined ) ).toBe( false );
	} );

	it( 'lists each event once when it is off or unset, as the site does', () => {
		expect( listsEachDate( { gatherpress_occurrences: 0 } ) ).toBe( false );
		expect( listsEachDate( { gatherpress_event_query: 'upcoming' } ) ).toBe( false );
		expect( listsEachDate( {} ) ).toBe( false );
	} );
} );
