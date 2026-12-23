/**
 * External dependencies
 */
import { describe, expect, it } from '@jest/globals';

/**
 * Internal dependencies
 */
import { getOccurrenceOverride } from '@src/helpers/occurrence-override';

describe( 'getOccurrenceOverride', () => {
	const override = { title: 'Huddle with Nilo', meta: { gatherpress_online_event_link: 'https://example.org/nilo' } };
	const context = { postId: 4, 'gatherpress/occurrence': { recurrence_id: '20990112T190000', post_id: 4, override } };

	it( "gives a block showing the row's event what the row's occurrence sets for itself", () => {
		expect( getOccurrenceOverride( context ) ).toBe( override );
		expect( getOccurrenceOverride( { ...context, postId: 9 }, 4 ) ).toBe( override );
	} );

	it( 'gives nothing for another post, such as the venue in a Venue block', () => {
		expect( getOccurrenceOverride( { ...context, postId: 9 } ) ).toBeNull();
		expect( getOccurrenceOverride( context, 9 ) ).toBeNull();
	} );

	it( 'gives nothing for an occurrence that sets nothing, or outside a list of each occurrence', () => {
		expect( getOccurrenceOverride( { postId: 4, 'gatherpress/occurrence': { post_id: 4 } } ) ).toBeNull();
		expect( getOccurrenceOverride( { postId: 4 } ) ).toBeNull();
		expect( getOccurrenceOverride( undefined ) ).toBeNull();
	} );
} );
