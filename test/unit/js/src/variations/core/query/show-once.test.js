/**
 * External dependencies
 */
import { describe, expect, it } from '@jest/globals';

/**
 * Internal dependencies
 */
import { showsEachEventOnce } from '@src/variations/core/query/show-once';

describe( 'showsEachEventOnce', () => {
	it( 'shows each repeating event once when the setting is on', () => {
		expect( showsEachEventOnce( { gatherpress_event_per_occurrence: 0 } ) ).toBe( true );
		expect( showsEachEventOnce( { gatherpress_event_per_occurrence: '0' } ) ).toBe( true );
		expect( showsEachEventOnce( { gatherpress_event_per_occurrence: false } ) ).toBe( true );
	} );

	it( 'leaves each occurrence to the list when the setting is off or unset', () => {
		expect( showsEachEventOnce( { gatherpress_event_per_occurrence: 1 } ) ).toBe( false );
		expect( showsEachEventOnce( { gatherpress_event_query: 'upcoming' } ) ).toBe( false );
		expect( showsEachEventOnce( {} ) ).toBe( false );
		expect( showsEachEventOnce( undefined ) ).toBe( false );
	} );
} );
