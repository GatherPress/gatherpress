/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import Edit from '@src/blocks/venue/edit';

/**
 * The online event term's ID.
 *
 * @since TBD
 * @type {number}
 */
const ONLINE_TERM_ID = 99;

/**
 * The venue terms each event has, by event ID.
 *
 * @since TBD
 * @type {Object<number, Array<Object>>}
 */
const EVENT_TERMS = {
	10: [ { id: 7 } ],
	20: [ { id: 6 } ],
};

/**
 * A fake of the data stores the Venue block and its helpers read.
 *
 * Each venue term `n` has the slug `_venue-n`, and its venue post the ID `n * 10`.
 *
 * @since TBD
 *
 * @param {string} store The store's name.
 *
 * @return {Object} The store's selectors.
 */
const fakeSelect = ( store ) => {
	if ( 'core/editor' === store ) {
		return {
			getCurrentPostType: () => 'page',
			getEditedPostAttribute: () => undefined,
			getEditorSettings: () => ( {
				gatherpress: {
					config: {
						venuePostTypes: { gatherpress_event: 'gatherpress_venue' },
						onlineEventTermIds: { gatherpress_venue: ONLINE_TERM_ID },
					},
				},
			} ),
		};
	}

	if ( 'core/block-editor' === store ) {
		return { getBlocks: () => [ { name: 'core/paragraph' } ] };
	}

	return {
		getPostType: () => ( { supports: {} } ),
		getEntityRecord: ( kind, name, id ) => ( { id, slug: `_venue-${ id }` } ),
		getEntityRecords: ( kind, name, query ) =>
			'taxonomy' === kind
				? EVENT_TERMS[ query.post ] ?? []
				: [ { id: Number( query.slug.replace( 'venue-', '' ) ) * 10 } ],
	};
};

jest.mock( '@wordpress/data', () => ( {
	select: ( store ) => fakeSelect( store ),
	useSelect: ( callback ) => callback( fakeSelect ),
	useDispatch: () => ( { replaceInnerBlocks: jest.fn() } ),
} ) );

jest.mock( '@wordpress/block-editor', () => ( {
	BlockContextProvider: ( { value, children } ) => (
		<div data-testid="venue-context" data-post-id={ value.postId } data-post-type={ value.postType }>
			{ children }
		</div>
	),
	BlockControls: () => null,
	InnerBlocks: () => null,
	InspectorControls: () => null,
	useBlockProps: ( props ) => props,
	store: 'core/block-editor',
} ) );

jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );

jest.mock( '@wordpress/blocks', () => ( { createBlock: jest.fn() } ) );

jest.mock( '@wordpress/components', () => ( {
	PanelBody: () => null,
	PanelRow: () => null,
	ToolbarButton: () => null,
	ToolbarGroup: () => null,
} ) );

jest.mock( '@src/helpers/event', () => ( {
	isEditedEvent: () => false,
	DISABLED_FIELD_OPACITY: 0.5,
	findEventPostById: () => null,
	usePostTypeSupports: ( support, postType ) => 'gatherpress-venue' === support && 'gatherpress_event' === postType,
} ) );

jest.mock( '@src/helpers/editor', () => ( {
	getCurrentContextualPostId: ( postId ) => postId,
	hasValidBlockContext: () => true,
	isInFSETemplate: () => false,
	usePostTypeLabel: ( key, postType, fallback ) => fallback,
} ) );

jest.mock( '@src/components/VenueNavigator', () => () => null );
jest.mock( '@src/components/PatternPicker', () => ( {
	__esModule: true,
	default: () => null,
	PatternChooserModal: () => null,
} ) );

/**
 * The Venue block in a row of a list of each occurrence.
 *
 * @since TBD
 *
 * @param {Object|undefined} occurrence The row's `gatherpress/occurrence` context.
 * @param {number}           postId     The event the block shows.
 *
 * @return {JSX.Element} The block.
 */
const row = ( occurrence, postId = 10 ) => (
	<Edit
		attributes={ { patternPicked: true } }
		setAttributes={ jest.fn() }
		clientId="venue-1"
		context={ {
			postId,
			postType: 'gatherpress_event',
			queryId: 1,
			'gatherpress/occurrence': occurrence,
		} }
	/>
);

/**
 * The venue the block gives its inner blocks.
 *
 * @since TBD
 *
 * @return {Object} The venue's post ID and post type.
 */
const venueContext = () => {
	const element = screen.getByTestId( 'venue-context' );

	return { postId: Number( element.dataset.postId ), postType: element.dataset.postType };
};

describe( 'Venue block in a list of each occurrence', () => {
	beforeEach( () => {
		jest.clearAllMocks();
	} );

	it( "shows an occurrence's own venue", () => {
		render( row( { post_id: 10, override: { terms: { _gatherpress_venue: [ 8 ] } } } ) );

		expect( venueContext() ).toEqual( { postId: 80, postType: 'gatherpress_venue' } );
	} );

	it( "shows an occurrence's own venue alongside its online term", () => {
		render( row( { post_id: 10, override: { terms: { _gatherpress_venue: [ ONLINE_TERM_ID, 8 ] } } } ) );

		expect( venueContext().postId ).toBe( 80 );
	} );

	it( 'shows no venue for an occurrence that is only online', () => {
		render( row( { post_id: 10, override: { terms: { _gatherpress_venue: [ ONLINE_TERM_ID ] } } } ) );

		expect( venueContext().postId ).toBe( 0 );
	} );

	it( "shows the event's venue for an occurrence without its own", () => {
		render( row( { post_id: 10, override: { title: 'Special night' } } ) );

		expect( venueContext().postId ).toBe( 70 );
	} );

	it( "shows its own event's venue inside another event's row", () => {
		// As inside an Online Event block showing event 20 in event 10's row.
		render( row( { post_id: 10, override: { terms: { _gatherpress_venue: [ 8 ] } } }, 20 ) );

		expect( venueContext().postId ).toBe( 60 );
	} );

	it( "shows the event's venue in a row without an occurrence", () => {
		render( row( undefined ) );

		expect( venueContext().postId ).toBe( 70 );
	} );
} );
