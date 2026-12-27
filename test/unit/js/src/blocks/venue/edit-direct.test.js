/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { act, fireEvent, render, screen } from '@testing-library/react';

const mockReplaceInnerBlocks = jest.fn();
const ONLINE_TERM_ID = 99;
let mockPosts;
let mockTerms;
let mockBlocks;
let mockTemplate;
let mockOnlineTermId;

jest.mock( '@wordpress/data', () => {
	const select = ( store ) => ( {
		'core/editor': {
			getCurrentPostId: () => 10,
			getCurrentPostType: () => 'gatherpress_event',
			getEditedPostAttribute: () => mockTerms,
		},
		'core/block-editor': { getBlocks: () => mockBlocks },
		core: { getEntityRecord: ( kind, name, id ) => ( 404 === id ? undefined : { id, slug: `_venue-${ id }` } ) },
	}[ store ] );

	return {
		select,
		useSelect: ( callback ) => callback( select ),
		useDispatch: () => ( { replaceInnerBlocks: mockReplaceInnerBlocks } ),
	};
} );
jest.mock( '@wordpress/block-editor', () => ( {
	BlockContextProvider: ( { value, children } ) => <div data-testid="context" data-venue={ `${ value.postType }:${ value.postId }` }>{ children }</div>,
	BlockControls: ( { children } ) => <div>{ children }</div>,
	InnerBlocks: ( { template } ) => <p data-testid="blocks">{ JSON.stringify( template ?? null ) }</p>,
	InspectorControls: ( { children } ) => <aside>{ children }</aside>,
	useBlockProps: ( props ) => ( { ...props, 'data-testid': 'block' } ),
	store: 'core/block-editor',
} ) );
jest.mock( '@wordpress/blocks', () => ( { createBlock: ( name, attributes, innerBlocks ) => ( { name, attributes, innerBlocks } ) } ) );
jest.mock( '@wordpress/components', () => ( {
	PanelBody: ( { title, children } ) => <section aria-label={ title }>{ children }</section>,
	PanelRow: ( { children } ) => children,
	ToolbarButton: ( { text, onClick } ) => <button onClick={ onClick }>{ text }</button>,
	ToolbarGroup: ( { children } ) => children,
} ) );
jest.mock( '@src/helpers/event', () => ( {
	DISABLED_FIELD_OPACITY: 0.5,
	findEventPostById: ( select, id ) => ( 'gatherpress_event' === mockPosts[ id ] ? { id, type: mockPosts[ id ] } : null ),
	isEditedEvent: ( id, inQueryLoop, select ) => ! inQueryLoop && id === select( 'core/editor' ).getCurrentPostId(),
	usePostTypeSupports: ( support, postType ) =>
		( { 'gatherpress-venue': 'gatherpress_event', 'gatherpress-venue-information': 'gatherpress_venue' } )[ support ] === postType,
} ) );
jest.mock( '@src/helpers/editor', () => ( {
	getCurrentContextualPostId: ( id ) => id,
	hasValidBlockContext: ( { hasData } ) => hasData,
	isInFSETemplate: () => mockTemplate,
	usePostTypeLabel: ( key, postType, fallback ) => fallback,
} ) );
jest.mock( '@src/helpers/venue', () => ( {
	findVenuePostById: ( select, id ) => ( 'gatherpress_venue' === mockPosts[ id ] ? { id, type: mockPosts[ id ] } : null ),
	getOnlineEventTermId: () => mockOnlineTermId,
	getVenuePostType: () => 'gatherpress_venue',
	getVenueTaxonomy: ( postType ) => `_${ postType }`,
	GetVenuePostFromEventId: () => null,
	// Each event has the terms the test sets, and a venue's post ID is ten times its term's.
	useVenuePostFromTermId: ( id ) => ( id ? [ { id: id * 10 } ] : [] ),
	useVenueTaxonomyIds: ( taxonomy, eventId, skip ) => ( skip ? undefined : mockTerms[ eventId ] ),
} ) );
jest.mock( '@src/components/VenueNavigator', () => () => <p>Venue picker</p> );
jest.mock( '@src/components/PatternPicker', () => {
	const Patterns = ( { patterns, onPick } ) =>
		patterns.map( ( pattern ) => <button key={ pattern.name } onClick={ () => onPick( pattern ) }>{ pattern.title }</button> );

	return {
		__esModule: true,
		default: ( { instructions, ...props } ) => (
			<>
				<h2>{ instructions }</h2>
				<Patterns { ...props } />
			</>
		),
		PatternChooserModal: ( { onClose, ...props } ) => (
			<div role="dialog">
				<Patterns { ...props } />
				<button onClick={ onClose }>Close</button>
			</div>
		),
	};
} );

/**
 * WordPress dependencies
 */
import { addFilter, removeFilter } from '@wordpress/hooks';

/**
 * Internal dependencies
 */
import Edit from '@src/blocks/venue/edit';

describe( 'Venue block outside a list', () => {
	const setAttributes = jest.fn();
	const event = { postId: 10, postType: 'gatherpress_event' };
	const renderVenue = ( attributes = {}, context = event ) =>
		render(
			<Edit attributes={ { patternPicked: true, ...attributes } } setAttributes={ setAttributes } clientId="venue" context={ context } />,
		);
	const shown = () => screen.getByTestId( 'context' ).dataset.venue;
	const template = () => JSON.parse( screen.getByTestId( 'blocks' ).textContent );

	beforeEach( () => {
		jest.clearAllMocks();
		mockBlocks = [];
		mockOnlineTermId = ONLINE_TERM_ID;
		mockPosts = { 20: 'gatherpress_event', 30: 'gatherpress_venue' };
		mockTemplate = false;
		mockTerms = { 10: [ ONLINE_TERM_ID, 7 ], 20: [ 8 ] };
	} );

	it( "shows the event's venue, with its picker in the sidebar", () => {
		renderVenue();

		expect( shown() ).toBe( 'gatherpress_venue:70' );
		expect( screen.getByTestId( 'block' ).style.opacity ).toBe( '1' );
		expect( screen.getByLabelText( 'Venue settings' ).textContent ).toBe( 'Venue picker' );
	} );

	it( 'is dimmed while the event has no venue, or its term is loading', () => {
		[ [], [ ONLINE_TERM_ID ], [ 404 ], undefined ].forEach( ( terms ) => {
			mockTerms = { 10: terms };
			const { unmount } = renderVenue();

			expect( shown() ).toBe( 'gatherpress_venue:0' );
			expect( screen.getByTestId( 'block' ).style.opacity ).toBe( '0.5' );
			unmount();
		} );
	} );

	it( 'shows the venue of a site without an online term', () => {
		mockOnlineTermId = null;
		mockTerms = { 10: [ 7 ] };
		renderVenue();

		expect( shown() ).toBe( 'gatherpress_venue:70' );
	} );

	it( 'never takes the event itself for its venue', () => {
		mockTerms = { 10: [ 1 ] };
		renderVenue();

		expect( shown() ).toBe( 'gatherpress_venue:0' );
	} );

	it( 'shows the venue being edited, and has no picker there', () => {
		renderVenue( {}, { postId: 30, postType: 'gatherpress_venue' } );

		expect( shown() ).toBe( 'gatherpress_venue:30' );
		expect( screen.queryByText( 'Venue picker' ) ).toBeNull();
	} );

	it( "has no picker for another post's event, such as an Occurrence Selector's on a page", () => {
		renderVenue( {}, { postId: 20, postType: 'gatherpress_event' } );

		expect( shown() ).toBe( 'gatherpress_venue:80' );
		expect( screen.queryByText( 'Venue picker' ) ).toBeNull();
	} );

	it( 'shows the venue, or the venue of the event, it is set to', () => {
		const page = { postId: 1, postType: 'page' };

		[ [ 30, 'gatherpress_venue:30' ], [ 20, 'gatherpress_venue:80' ], [ 5, 'gatherpress_venue:0' ] ].forEach( ( [ postId, venue ] ) => {
			const { unmount } = renderVenue( { postId }, page );

			expect( shown() ).toBe( venue );
			unmount();
		} );
	} );

	it( 'looks for the type of source it is set to', () => {
		renderVenue( { sourcePostType: 'production' }, null );

		expect( shown() ).toBe( 'production:0' );
	} );

	it( 'has no picker in a template', () => {
		mockTemplate = true;
		renderVenue();

		expect( screen.queryByText( 'Venue picker' ) ).toBeNull();
	} );

	it( "starts with the event's layout in an event, and the venue's own in a venue", () => {
		const { unmount } = renderVenue();
		const names = ( blocks ) => blocks.flatMap( ( [ name, , inner ] ) => [ name, ...names( inner ?? [] ) ] );

		expect( names( template() ) ).toContain( 'core/post-title' );
		unmount();

		renderVenue( {}, { postId: 30, postType: 'gatherpress_venue' } );
		expect( names( template() ) ).toContain( 'gatherpress/venue-detail' );
		expect( names( template() ) ).not.toContain( 'core/post-title' );
	} );

	it( 'keeps the blocks it has', () => {
		mockBlocks = [ {} ];
		renderVenue();

		expect( template() ).toBeNull();
	} );

	it( 'asks for a pattern first, and fills itself with the picked one', () => {
		renderVenue( { patternPicked: false }, { postId: 1, postType: 'page' } );

		expect( screen.getByText( 'Choose a pattern for the Venue.' ) ).toBeTruthy();
		expect( screen.queryByText( 'Choose pattern' ) ).toBeNull();
		expect( screen.getByTestId( 'block' ).style.opacity ).toBe( '1' );

		fireEvent.click( screen.getByText( 'Venue Details with Title' ) );

		const [ clientId, blocks ] = mockReplaceInnerBlocks.mock.lastCall;

		expect( clientId ).toBe( 'venue' );
		expect( JSON.stringify( blocks ) ).toContain( '"name":"core/post-title"' );
		expect( setAttributes ).toHaveBeenCalledWith( { patternPicked: true } );
	} );

	it( 'takes another pattern from the toolbar, also one a plugin adds for the post type', () => {
		addFilter( 'gatherpress.venuePatterns', 'test/pattern', ( patterns, postType ) => [
			...patterns,
			{ name: 'test/map', title: `Map for ${ postType }`, template: [ [ 'gatherpress/map' ] ] },
		] );
		mockBlocks = [ {} ];
		renderVenue();
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();

		fireEvent.click( screen.getByText( 'Choose pattern' ) );
		fireEvent.click( screen.getByText( 'Map for gatherpress_event' ) );
		expect( mockReplaceInnerBlocks ).toHaveBeenCalledWith( 'venue', [ { name: 'gatherpress/map', attributes: undefined, innerBlocks: [] } ] );

		act( () => screen.getByText( 'Close' ).click() );
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
		removeFilter( 'gatherpress.venuePatterns', 'test/pattern' );
	} );
} );
