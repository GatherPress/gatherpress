/**
 * External dependencies
 */
import { describe, expect, it, jest } from '@jest/globals';
import { render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import Edit from '@src/blocks/online-event/edit';

/**
 * The online-event term's ID.
 *
 * @since TBD
 * @type {number}
 */
const ONLINE_TERM_ID = 99;

/**
 * Each event's saved venue terms: event 10 meets in person, event 20 online.
 *
 * @since TBD
 * @type {Object<number, Object[]>}
 */
const EVENT_TERMS = {
	10: [ { id: 7 } ],
	20: [ { id: ONLINE_TERM_ID } ],
};

/**
 * A fake of the data stores the block reads.
 *
 * @since TBD
 *
 * @param {string} store The store's name.
 *
 * @return {Object} The store's selectors.
 */
const fakeSelect = ( store ) =>
	'core/editor' === store
		? {
			getCurrentPostId: () => 1,
			getCurrentPostType: () => 'page',
			getEditedPostAttribute: () => undefined,
			getEditorSettings: () => ( {
				gatherpress: { config: { onlineEventTermIds: { gatherpress_venue: ONLINE_TERM_ID } } },
			} ),
		}
		: { getEntityRecords: ( kind, name, query ) => EVENT_TERMS[ query.post ] ?? [] };

jest.mock( '@wordpress/data', () => ( {
	useSelect: ( callback ) => callback( fakeSelect ),
	useDispatch: () => ( { editPost: jest.fn(), unlockPostSaving: jest.fn() } ),
} ) );

jest.mock( '@wordpress/block-editor', () => ( {
	BlockContextProvider: ( { children } ) => children,
	InnerBlocks: () => null,
	InspectorControls: () => null,
	useBlockProps: ( props ) => ( { ...props, 'data-testid': 'online-event' } ),
} ) );

jest.mock( '@wordpress/components', () => ( {
	PanelBody: () => null,
	TextControl: () => null,
	ToggleControl: () => null,
	__experimentalVStack: () => null,
} ) );

jest.mock( '@src/helpers/editor', () => ( {
	hasValidBlockContext: ( { hasData } ) => hasData,
	isInFSETemplate: () => false,
	usePostTypeLabel: ( key, postType, fallback ) => fallback,
} ) );

jest.mock( '@src/helpers/event', () => ( {
	DISABLED_FIELD_OPACITY: 0.5,
	getEventPostType: () => 'page',
	isEditedEvent: () => false,
	isPostTypeSupporting: ( support, postType ) => 'gatherpress_event' === postType,
	usePostTypeSupports: () => true,
} ) );

jest.mock( '@src/helpers/venue', () => ( {
	getVenuePostType: () => 'gatherpress_venue',
	getVenueTaxonomy: () => '_gatherpress_venue',
	useVenueTaxonomyIds: () => [],
} ) );

/**
 * The block in a list row of an event's date, and whether it shows as online.
 *
 * @since TBD
 *
 * @param {number}      postId     The row's event.
 * @param {Object|null} override   The occurrence's own values.
 * @param {Object}      attributes The block's attributes.
 *
 * @return {boolean} Whether the block shows the event as online.
 */
const isShownOnline = ( postId, override, attributes = {} ) => {
	const { unmount } = render(
		<Edit
			attributes={ attributes }
			context={ {
				postId,
				postType: 'gatherpress_event',
				queryId: 1,
				'gatherpress/occurrence': { post_id: postId, override },
			} }
		/>,
	);
	const online = '1' === screen.getByTestId( 'online-event' ).style.opacity;

	unmount();

	return online;
};

describe( 'Online Event block in a list of each occurrence', () => {
	it( "follows an occurrence's own online term, not its event's", () => {
		expect( isShownOnline( 10, { terms: { _gatherpress_venue: [ 8, ONLINE_TERM_ID ] } } ) ).toBe( true );
	} );

	it( "isn't online when the occurrence only has a physical venue, though its event is online", () => {
		expect( isShownOnline( 20, { terms: { _gatherpress_venue: [ 8 ] } } ) ).toBe( false );
	} );

	it( "follows the event's terms for an occurrence without venue terms of its own", () => {
		expect( isShownOnline( 20, { title: 'Special night' } ) ).toBe( true );
		expect( isShownOnline( 10, { title: 'Special night' } ) ).toBe( false );
		expect( isShownOnline( 20, null ) ).toBe( true );
	} );

	it( "shows the event it is set to, not the row's occurrence's values", () => {
		const physicalOnly = { terms: { _gatherpress_venue: [ 8 ] } };

		expect( isShownOnline( 10, physicalOnly, { postId: 20 } ) ).toBe( true );
		expect( isShownOnline( 10, physicalOnly ) ).toBe( false );
	} );
} );
