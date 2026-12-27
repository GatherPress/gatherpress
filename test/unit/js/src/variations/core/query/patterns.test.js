/**
 * Tests for the Event Query Loop starter patterns shown in the "Choose" modal.
 *
 * Covers #1805: besides "Event Card with RSVP" and "Event Map", the chooser
 * offers the "Compact Event List" and "Event Cover Grid" patterns, each built on the
 * variation's own query attributes with GatherPress pagination and
 * no-results blocks.
 */

/**
 * External dependencies
 */
import { beforeAll, describe, expect, it, jest } from '@jest/globals';

jest.mock( '@wordpress/dom-ready', () => ( callback ) => callback() );

jest.mock( '@wordpress/blocks', () => {
	const actual = jest.requireActual( '@wordpress/blocks' );
	return {
		...actual,
		registerBlockVariation: () => {},
	};
} );

// A minimal stand-in for the block editor store: the pattern module only
// reads and updates `__experimentalBlockPatterns` in its settings.
jest.mock( '@wordpress/block-editor', () => {
	const { createReduxStore, register } =
		jest.requireActual( '@wordpress/data' );
	const store = createReduxStore( 'test/block-editor', {
		reducer: ( state = { settings: {}, updates: 0 }, action ) =>
			'UPDATE_SETTINGS' === action.type
				? {
					settings: { ...state.settings, ...action.settings },
					updates: state.updates + 1,
				}
				: state,
		actions: {
			updateSettings: ( settings ) => ( {
				type: 'UPDATE_SETTINGS',
				settings,
			} ),
		},
		selectors: {
			getSettings: ( state ) => state.settings,
			getUpdateCount: ( state ) => state.updates,
		},
	} );
	register( store );
	return { store };
} );

const {
	parse: parseBlocks,
	registerBlockType,
	getBlockType,
	serialize,
} = jest.requireActual( '@wordpress/blocks' );
const { createElement, RawHTML } = jest.requireActual( '@wordpress/element' );
const { select } = jest.requireActual( '@wordpress/data' );
const { store: blockEditorStore } = jest.requireMock( '@wordpress/block-editor' );

/**
 * Block types the patterns use. Stub-registered so the pattern module can
 * create and serialize them without a full editor.
 *
 * @since TBD
 */
const BLOCKS = [
	'core/avatar',
	'core/column',
	'core/columns',
	'core/cover',
	'core/group',
	'core/icon',
	'core/media-text',
	'core/paragraph',
	'core/post-template',
	'core/post-terms',
	'core/post-title',
	'core/query',
	'core/query-no-results',
	'core/query-pagination',
	'core/query-pagination-next',
	'core/query-pagination-numbers',
	'core/query-pagination-previous',
	'core/separator',
	'gatherpress/event-date',
	'gatherpress/map',
	'gatherpress/online-event',
	'gatherpress/online-event-link',
	'gatherpress/rsvp',
	'gatherpress/rsvp-count',
	'gatherpress/rsvp-response',
	'gatherpress/rsvp-template',
	'gatherpress/venue',
];

/**
 * Attributes the patterns set. The stubs declare them, untyped, so that
 * `createBlock()` and `parse()` keep them instead of dropping unknown keys.
 *
 * @since TBD
 */
const STUB_ATTRIBUTES = Object.fromEntries(
	[
		'align',
		'borderColor',
		'className',
		'contentPosition',
		'dimRatio',
		'displayType',
		'fontSize',
		'icon',
		'imageFill',
		'isLink',
		'isUserOverlayColor',
		'label',
		'layout',
		'level',
		'linkText',
		'mediaPosition',
		'mediaType',
		'mediaWidth',
		'metadata',
		'minHeight',
		'minHeightUnit',
		'namespace',
		'overlayColor',
		'patternPicked',
		'placeholder',
		'query',
		'rsvpLimit',
		'rsvpLimitEnabled',
		'showTimezone',
		'size',
		'startDateFormat',
		'style',
		'term',
		'textAlign',
		'textColor',
		'useFeaturedImage',
		'width',
	].map( ( key ) => [ key, {} ] ),
);

/**
 * Parse pattern content into blocks.
 *
 * The stubs' `save()` cannot rebuild the inner markup during validation, so
 * block validation would flag every block that has inner blocks. Only the block tree and attributes matter here, so
 * the validation messages are silenced while parsing.
 *
 * @since TBD
 *
 * @param {string} content Serialized blocks.
 *
 * @return {Array} Parsed blocks.
 */
const parse = ( content ) => {
	const spies = [ 'warn', 'error', 'info' ].map( ( method ) =>
		jest.spyOn( console, method ).mockImplementation( () => {} ),
	);
	const blocks = parseBlocks( content );

	spies.forEach( ( spy ) => spy.mockRestore() );

	return blocks;
};

/**
 * Find the first block with the given name in a parsed block tree.
 *
 * @since TBD
 *
 * @param {Array}  blocks Parsed blocks.
 * @param {string} name   Block name to look for.
 *
 * @return {Object|undefined} The matching block.
 */
const findBlock = ( blocks, name ) => {
	for ( const block of blocks ) {
		if ( block.name === name ) {
			return block;
		}
		const found = findBlock( block.innerBlocks || [], name );
		if ( found ) {
			return found;
		}
	}
	return undefined;
};

/**
 * Collect the names of all blocks in a parsed block tree.
 *
 * @since TBD
 *
 * @param {Array} blocks Parsed blocks.
 *
 * @return {Array<string>} Block names, depth first.
 */
const blockNames = ( blocks ) =>
	blocks.flatMap( ( block ) => [
		block.name,
		...blockNames( block.innerBlocks || [] ),
	] );

describe( 'Event Query Loop starter patterns', () => {
	let patterns;

	beforeAll( () => {
		BLOCKS.forEach( ( name ) => {
			if ( ! getBlockType( name ) ) {
				registerBlockType( name, {
					apiVersion: 3,
					title: name,
					category: 'widgets',
					attributes: STUB_ATTRIBUTES,
					// Write the inner blocks out, as InnerBlocks.Content does.
					save: ( { innerBlocks } ) =>
						innerBlocks?.length
							? createElement( RawHTML, null, serialize( innerBlocks ) )
							: null,
					edit: () => null,
				} );
			}
		} );

		global.wp = { data: { subscribe: () => {} } };

		require( '../../../../../../../src/variations/core/query/patterns' );

		patterns =
			select( blockEditorStore ).getSettings()
				.__experimentalBlockPatterns || [];
	} );

	it( 'injects every pattern into the editor settings', () => {
		expect( select( blockEditorStore ).getUpdateCount() ).toBe( 1 );
		expect( patterns.map( ( p ) => p.name ) ).toEqual( [
			'gatherpress/event-card-with-rsvp',
			'gatherpress/event-map',
			'gatherpress/event-list-compact',
			'gatherpress/event-cover-grid',
		] );
	} );

	it( 'scopes every pattern to the Event Query Loop chooser', () => {
		patterns.forEach( ( pattern ) => {
			expect( pattern.blockTypes ).toEqual( [
				'core/query/gatherpress-event-query',
			] );
			expect( pattern.categories ).toEqual( [
				'gatherpress-event-query',
			] );
			expect( pattern.title ).toBeTruthy();
			expect( pattern.description ).toBeTruthy();
		} );
	} );

	it( 'wraps every pattern in the event query with GatherPress pagination and no-results blocks', () => {
		patterns.forEach( ( pattern ) => {
			const blocks = parse( pattern.content );

			expect( blocks ).toHaveLength( 1 );
			expect( blocks[ 0 ].name ).toBe( 'core/query' );
			expect( blocks[ 0 ].attributes.namespace ).toBe(
				'gatherpress-event-query',
			);
			expect( blocks[ 0 ].attributes.query.postType ).toBe(
				'gatherpress_event',
			);
			expect(
				findBlock( blocks, 'core/query-pagination' ).attributes
					.className,
			).toBe( 'gatherpress-query-pagination' );
			expect(
				findBlock( blocks, 'core/query-no-results' ).attributes
					.className,
			).toBe( 'gatherpress-query-no-results' );
			expect( findBlock( blocks, 'gatherpress/event-date' ) ).toBeTruthy();
		} );
	} );

	it( 'builds the compact list as a grid row of date, time and title', () => {
		const pattern = patterns.find(
			( p ) => 'gatherpress/event-list-compact' === p.name,
		);
		const blocks = parse( pattern.content );
		const row = findBlock( blocks, 'core/group' );

		expect( row.attributes.layout ).toMatchObject( {
			type: 'grid',
			columnCount: 7,
		} );
		expect( row.innerBlocks.map( ( b ) => b.name ) ).toEqual( [
			'gatherpress/event-date',
			'gatherpress/event-date',
			'core/post-title',
		] );
		expect(
			row.innerBlocks.map( ( b ) => b.attributes.style.layout.columnSpan ),
		).toEqual( [ 2, 2, 3 ] );
		expect( row.innerBlocks[ 0 ].attributes.showTimezone ).toBe( 'no' );
		expect( row.innerBlocks[ 1 ].attributes.showTimezone ).toBeUndefined();
		expect( findBlock( blocks, 'core/separator' ) ).toBeTruthy();
		expect( blocks[ 0 ].attributes.align ).toBeUndefined();
	} );

	it( 'builds the cover grid as wide cover cards with topics and venue', () => {
		const pattern = patterns.find(
			( p ) => 'gatherpress/event-cover-grid' === p.name,
		);
		const blocks = parse( pattern.content );
		const names = blockNames( blocks );

		expect( blocks[ 0 ].attributes.align ).toBe( 'wide' );
		expect(
			findBlock( blocks, 'core/post-template' ).attributes.layout,
		).toMatchObject( { type: 'grid', columnCount: 3 } );
		expect(
			findBlock( blocks, 'core/cover' ).attributes.useFeaturedImage,
		).toBe( true );
		expect(
			findBlock( blocks, 'core/post-terms' ).attributes.term,
		).toBe( 'gatherpress_topic' );
		expect( findBlock( blocks, 'gatherpress/venue' ).attributes ).toEqual(
			{ patternPicked: true },
		);
		expect( names ).toContain( 'core/post-title' );
		expect(
			findBlock( blocks, 'gatherpress/event-date' ).attributes.showTimezone,
		).toBe( 'no' );

		// The texts sit at the top and bottom only if the group inside the
		// cover is as tall as the cover itself.
		const cover = findBlock( blocks, 'core/cover' );
		const card = cover.innerBlocks[ 0 ];

		expect( card.attributes.layout ).toMatchObject( {
			orientation: 'vertical',
			verticalAlignment: 'space-between',
		} );
		expect( card.attributes.style.dimensions.minHeight ).toBe(
			cover.attributes.style.dimensions.minHeight,
		);
		expect( cover.attributes.style.spacing.padding ).toMatchObject( {
			top: '0',
			bottom: '0',
		} );
		expect(
			findBlock( blocks, 'core/query-pagination' ).attributes.layout,
		).toMatchObject( { type: 'flex', justifyContent: 'center' } );
	} );
} );
