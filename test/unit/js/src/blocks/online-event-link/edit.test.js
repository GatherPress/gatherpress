/**
 * External dependencies
 */
import { describe, expect, it, jest } from '@jest/globals';
import { render } from '@testing-library/react';

/**
 * Internal dependencies
 */
import Edit from '@src/blocks/online-event-link/edit';

/**
 * A fake of the data stores the block reads: the editor shows a page, and event 10 has its own link.
 *
 * @since TBD
 *
 * @param {string} store The store's name.
 *
 * @return {Object} The store's selectors.
 */
const fakeSelect = ( store ) =>
	'core/editor' === store
		? { getCurrentPostId: () => 1, getCurrentPostType: () => 'page' }
		: {
			getEntityRecord: () => ( { type: 'gatherpress_event' } ),
			getEditedEntityRecord: () => ( { meta: { gatherpress_online_event_link: 'https://example.org/event' } } ),
		};

jest.mock( '@wordpress/data', () => ( { useSelect: ( callback ) => callback( fakeSelect ) } ) );
jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );
jest.mock( '@wordpress/editor', () => ( { store: 'core/editor' } ) );

jest.mock( '@wordpress/block-editor', () => ( {
	RichText: ( { tagName: TagName, href, value } ) => <TagName href={ href }>{ value }</TagName>,
	useBlockProps: ( props ) => props,
} ) );

jest.mock( '@src/helpers/event', () => ( {
	isPostTypeSupporting: ( support, postType ) => 'gatherpress_event' === postType,
} ) );

/**
 * The link the block shows in a list row of event 10's occurrence.
 *
 * @since TBD
 *
 * @param {Object|null} override The occurrence's own values.
 *
 * @return {string|null} The link's address, or null when the block shows no link.
 */
const linkIn = ( override ) => {
	const { container } = render(
		<Edit
			attributes={ { linkText: 'Join' } }
			setAttributes={ jest.fn() }
			context={ { postId: 10, 'gatherpress/occurrence': { post_id: 10, override } } }
		/>,
	);

	return container.querySelector( 'a' )?.getAttribute( 'href' ) ?? null;
};

describe( 'Online Event Link block in a list of each occurrence', () => {
	it( "shows an occurrence's own link", () => {
		expect( linkIn( { meta: { gatherpress_online_event_link: 'https://example.org/date' } } ) ).toBe(
			'https://example.org/date',
		);
	} );

	it( 'shows no link for an occurrence whose own link is empty, as for a viewer who may not see it', () => {
		expect( linkIn( { meta: { gatherpress_online_event_link: '' } } ) ).toBeNull();
	} );

	it( "shows the event's link for an occurrence without one of its own", () => {
		expect( linkIn( { title: 'Special night' } ) ).toBe( 'https://example.org/event' );
		expect( linkIn( null ) ).toBe( 'https://example.org/event' );
	} );
} );
