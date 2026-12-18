/**
 * External dependencies
 */
import { describe, expect, it } from '@jest/globals';

/**
 * Internal dependencies
 */
import { getDateOverride } from '@src/helpers/date-override';

describe( 'getDateOverride', () => {
	const override = { title: 'Huddle with Nilo', meta: { gatherpress_online_event_link: 'https://example.org/nilo' } };
	const context = { postId: 4, 'gatherpress/occurrence': { recurrence_id: '20990112T190000', post_id: 4, override } };

	it( "gives a block showing the row's event what the row's date sets for itself", () => {
		expect( getDateOverride( context ) ).toBe( override );
		expect( getDateOverride( { ...context, postId: 9 }, 4 ) ).toBe( override );
	} );

	it( 'gives nothing for another post, such as the venue in a Venue block', () => {
		expect( getDateOverride( { ...context, postId: 9 } ) ).toBeNull();
		expect( getDateOverride( context, 9 ) ).toBeNull();
	} );

	it( 'gives nothing for a date that sets nothing, or outside a list of each date', () => {
		expect( getDateOverride( { postId: 4, 'gatherpress/occurrence': { post_id: 4 } } ) ).toBeNull();
		expect( getDateOverride( { postId: 4 } ) ).toBeNull();
		expect( getDateOverride( undefined ) ).toBeNull();
	} );
} );
