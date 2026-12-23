/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { render } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import { useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import Edit from '@src/blocks/rsvp-guest-count-display/edit';

jest.mock( '@wordpress/data', () => ( { useSelect: jest.fn() } ) );
jest.mock( '@wordpress/block-editor', () => ( { useBlockProps: () => ( {} ) } ) );
jest.mock( '@src/helpers/editor', () => ( { getEditorDocument: () => globalThis.document } ) );
jest.mock( '@src/helpers/event', () => ( {
	DISABLED_FIELD_OPACITY: 0.3,
	usePostTypeSupports: () => true,
} ) );

/**
 * Whether the block with the given client ID is dimmed.
 *
 * @since TBD
 *
 * @param {string} clientId The block's client ID.
 *
 * @return {boolean} True when dimmed.
 */
const isDimmed = ( clientId ) =>
	'' !== ( document.getElementById( `gatherpress-guest-count-visibility-${ clientId }` )?.textContent ?? '' );

/**
 * A row of a list of each occurrence, for event 10, with the occurrence's own meta.
 *
 * @since TBD
 *
 * @param {Object|undefined} meta The occurrence's own meta.
 *
 * @return {Object} The block's context.
 */
const row = ( meta ) => ( {
	postId: 10,
	postType: 'gatherpress_event',
	'gatherpress/occurrence': { post_id: 10, recurrence_id: '20990112T190000', override: meta && { meta } },
} );

describe( 'Guest Count Display edit in a row of a list of each occurrence', () => {
	beforeEach( () => {
		// The event saves a guest limit of 3.
		const select = {
			getBlockParents: () => [],
			getBlock: () => null,
			getCurrentPostType: () => 'gatherpress_event',
			getEntityRecord: () => ( { meta: { gatherpress_guest_limit: 3 } } ),
		};

		useSelect.mockImplementation( ( callback ) => callback( () => select ) );
	} );

	it( "is dimmed by an occurrence's own guest limit of 0, over the event's", () => {
		render( <Edit context={ row( { gatherpress_guest_limit: 0 } ) } clientId="own-zero" /> );

		expect( isDimmed( 'own-zero' ) ).toBe( true );
	} );

	it( "uses the event's guest limit when the occurrence sets none", () => {
		render( <Edit context={ row( {} ) } clientId="no-limit" /> );
		render( <Edit context={ row( undefined ) } clientId="no-override" /> );

		expect( isDimmed( 'no-limit' ) ).toBe( false );
		expect( isDimmed( 'no-override' ) ).toBe( false );
	} );
} );
