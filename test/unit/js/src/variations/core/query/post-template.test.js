/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import '@testing-library/jest-dom';
import { fireEvent, render } from '@testing-library/react';

jest.mock( '@wordpress/block-editor', () => ( {
	BlockControls: ( { children } ) => <div>{ children }</div>,
	BlockContextProvider: ( { value, children } ) => (
		<div
			data-testid="row"
			data-post={ value.postId }
			data-date={ value[ 'gatherpress/occurrence' ]?.start ?? '' }
			data-override={ value[ 'gatherpress/occurrence' ]?.override?.title ?? '' }
		>
			{ children }
		</div>
	),
	__experimentalUseBlockPreview: ( { props } ) => ( { ...props, 'data-preview': true } ),
	useBlockProps: ( props ) => props,
	useInnerBlocksProps: ( props ) => ( { ...props, 'data-editable': true } ),
	store: 'core/block-editor',
} ) );
jest.mock( '@wordpress/components', () => ( {
	Spinner: () => <span>spinner</span>,
	ToolbarGroup: ( { controls } ) =>
		controls.map( ( control ) => (
			<button key={ control.title } aria-pressed={ control.isActive } onClick={ control.onClick }>
				{ control.title }
			</button>
		) ),
} ) );
jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );
jest.mock( '@wordpress/data', () => ( { useSelect: jest.fn() } ) );
jest.mock( '@wordpress/hooks', () => ( { addFilter: jest.fn() } ) );
jest.mock( '@wordpress/i18n', () => ( { __: ( text ) => text, _x: ( text ) => text } ) );
jest.mock( '@wordpress/icons', () => ( { grid: 'grid', list: 'list' } ) );
jest.mock( '@src/helpers/rest', () => ( {
	...jest.requireActual( '@src/helpers/rest' ),
	useRestRecords: jest.fn(),
} ) );

/**
 * WordPress dependencies
 */
import { useSelect } from '@wordpress/data';
import { addFilter } from '@wordpress/hooks';

/**
 * Internal dependencies
 */
import { useRestRecords } from '@src/helpers/rest';
import '@src/variations/core/query/post-template';

const [ , , withEventOccurrences ] = addFilter.mock.calls.find( ( call ) => 'blocks.registerBlockType' === call[ 0 ] );
const CoreEdit = () => <p>core post template</p>;
const { edit: Edit } = withEventOccurrences( { edit: CoreEdit }, 'core/post-template' );
const QUERY = { postType: 'gatherpress_event', gatherpress_event_query: 'upcoming', perPage: 5 };
const occurrence = ( day ) => ( { recurrence_id: `202612${ day }T180000`, start: `2026-12-${ day } 18:00:00` } );
const ROWS = [
	{ id: 5, type: 'gatherpress_event', gatherpress_occurrence: occurrence( 16 ) },
	{ id: 5, type: 'gatherpress_event', gatherpress_occurrence: occurrence( 23 ) },
	{ id: 6, type: 'gatherpress_event' },
];

/**
 * The list's rows: the editable row nests another context provider, which isn't a row of its own.
 *
 * @param {HTMLElement} container The rendered block.
 *
 * @return {HTMLElement[]} The rows.
 */
const rowsOf = ( container ) => Array.from( container.querySelectorAll( 'ul > [data-testid="row"]' ) );

let getEntityRecords;
let refetch;
let namespace;

const renderEdit = ( { query = QUERY, layout, setAttributes = jest.fn() } = {} ) =>
	render(
		<Edit
			name="core/post-template"
			clientId="template"
			context={ { query, postId: 1 } }
			attributes={ { layout } }
			setAttributes={ setAttributes }
		/>,
	);

describe( 'Event Query Post Template', () => {
	beforeEach( () => {
		getEntityRecords = jest.fn();
		useSelect.mockImplementation( ( callback ) =>
			callback( ( store ) =>
				'core' === store
					? {
						getEntityRecords,
						getPostType: () => ( { rest_base: 'gatherpress_events', supports: { 'gatherpress-event-date': true } } ),
						getTaxonomies: () => [],
					}
					: {
						getBlocks: () => [],
						getBlockParentsByBlockName: () => ( namespace ? [ 'query' ] : [] ),
						getBlockAttributes: () => ( { namespace } ),
					},
			),
		);
		refetch = jest.fn();
		namespace = undefined;
		useRestRecords.mockClear();
		useRestRecords.mockReturnValue( { records: ROWS, failed: false, refetch } );
	} );

	it( 'leaves other blocks as they are', () => {
		const settings = { edit: CoreEdit };

		expect( withEventOccurrences( settings, 'core/paragraph' ) ).toBe( settings );
	} );

	it( 'keeps core\'s Post Template outside an Event Query, and for an inherited one', () => {
		const { getAllByText } = render(
			<>
				<Edit context={ { query: { postType: 'post' } } } attributes={ {} } />
				<Edit context={ { query: { ...QUERY, inherit: true } } } attributes={ {} } />
			</>,
		);

		expect( getAllByText( 'core post template' ) ).toHaveLength( 2 );
		expect( useRestRecords ).not.toHaveBeenCalled();
	} );

	it( 'lists the occurrences of an Event Query saved before its event setting, known by its namespace', () => {
		namespace = 'gatherpress-event-query';

		const { container } = renderEdit( { query: { postType: 'gatherpress_event', perPage: 5 } } );

		expect( rowsOf( container ) ).toHaveLength( 3 );
		expect( useRestRecords.mock.calls[ 0 ][ 0 ] ).toContain( 'gatherpress_event_per_occurrence=1' );
	} );

	it( 'leaves a venue loop under the Event Query namespace to core', () => {
		namespace = 'gatherpress-event-query';
		useSelect.mockImplementation( ( callback ) =>
			callback( () => ( {
				getPostType: () => ( { rest_base: 'gatherpress_venues', supports: {} } ),
				getBlockParentsByBlockName: () => [ 'query' ],
				getBlockAttributes: () => ( { namespace } ),
			} ) ),
		);

		const { getByText } = renderEdit( { query: { postType: 'gatherpress_venue' } } );

		expect( getByText( 'core post template' ) ).toBeInTheDocument();
		expect( useRestRecords ).not.toHaveBeenCalled();
	} );

	it( 'fetches the rows again when one of their events is saved, and only then', () => {
		const rerenderEdit = ( view ) =>
			view.rerender(
				<Edit
					name="core/post-template"
					clientId="template"
					context={ { query: { ...QUERY }, postId: 1 } }
					attributes={ {} }
					setAttributes={ jest.fn() }
				/>,
			);

		getEntityRecords.mockReturnValue( [ { id: 5, modified: '1' }, { id: 6, modified: '1' } ] );
		const view = renderEdit();

		// The store hands back a new list of the same records when it receives others.
		getEntityRecords.mockReturnValue( [ { id: 5, modified: '1' }, { id: 6, modified: '1' } ] );
		rerenderEdit( view );
		expect( refetch ).not.toHaveBeenCalled();

		getEntityRecords.mockReturnValue( [ { id: 5, modified: '2' }, { id: 6, modified: '1' } ] );
		rerenderEdit( view );
		expect( refetch ).toHaveBeenCalledTimes( 1 );

		// The refetched rows, the same events with a new occurrence, show without another refetch.
		useRestRecords.mockReturnValue( {
			records: [
				{ id: 5, type: 'gatherpress_event', gatherpress_occurrence: occurrence( 30 ) },
				{ id: 6, type: 'gatherpress_event' },
			],
			failed: false,
			refetch,
		} );
		rerenderEdit( view );

		expect( rowsOf( view.container ).map( ( row ) => row.dataset.date ) ).toEqual( [ '2026-12-30 18:00:00', '' ] );
		expect( refetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'asks for each occurrence of the query\'s events', () => {
		renderEdit();

		const path = useRestRecords.mock.calls[ 0 ][ 0 ];

		expect( path ).toContain( '/wp/v2/gatherpress_events?' );
		expect( path ).toContain( 'gatherpress_event_per_occurrence=1' );
		expect( path ).toContain( 'per_page=5' );
	} );

	it( 'asks for each event once when the block shows repeating events once', () => {
		renderEdit( { query: { ...QUERY, gatherpress_event_per_occurrence: 0 } } );

		expect( useRestRecords.mock.calls[ 0 ][ 0 ] ).toContain( 'gatherpress_event_per_occurrence=0' );
	} );

	it( 'uses the preview post type, posts by default, and the query\'s terms', () => {
		const getPostType = jest.fn( ( type ) => ( { rest_base: `${ type }s` } ) );
		useSelect.mockImplementation( ( callback ) =>
			callback( () => ( {
				getEntityRecords,
				getPostType,
				getTaxonomies: () => [ { slug: 'category', rest_base: 'categories' } ],
				getBlocks: () => [],
				getBlockParentsByBlockName: () => [],
			} ) ),
		);

		render(
			<>
				<Edit context={ { query: { gatherpress_event_query: 'all' } } } attributes={ {} } />
				<Edit
					context={ { query: { ...QUERY, taxQuery: { include: { category: [ 4 ] } } }, previewPostType: 'production' } }
					attributes={ {} }
				/>
			</>,
		);

		expect( useRestRecords.mock.calls.map( ( call ) => call[ 0 ].split( '?' )[ 0 ] ) ).toEqual(
			expect.arrayContaining( [ '/wp/v2/posts', '/wp/v2/productions' ] ),
		);
		expect( useRestRecords.mock.calls.some( ( call ) => call[ 0 ].includes( 'categories' ) ) ).toBe( true );
	} );

	it( 'asks nothing until the post type loads, and asks without terms while the taxonomies load', () => {
		useSelect.mockImplementation( ( callback ) =>
			callback( () => ( { getEntityRecords, getPostType: () => undefined, getTaxonomies: () => null, getBlocks: () => [], getBlockParentsByBlockName: () => [] } ) ),
		);
		useRestRecords.mockReturnValue( { records: null, failed: false, refetch } );

		const { getByText } = renderEdit( { query: { ...QUERY, taxQuery: { include: { category: [ 4 ] } } } } );

		expect( useRestRecords ).toHaveBeenCalledWith( null );
		expect( getByText( 'spinner' ) ).toBeInTheDocument();
	} );

	it( 'says when the events could not be loaded, or there are none', () => {
		useRestRecords.mockReturnValue( { records: [], failed: true, refetch } );
		expect( renderEdit().getByText( 'The events could not be loaded.' ) ).toBeInTheDocument();

		useRestRecords.mockReturnValue( { records: [], failed: false, refetch } );
		expect( renderEdit().getByText( 'No results found.' ) ).toBeInTheDocument();
	} );

	it( 'lists a row for each occurrence, each with its occurrence, and asks for the rows\' events in one request', () => {
		const rows = rowsOf( renderEdit().container );

		expect( rows.map( ( row ) => [ row.dataset.post, row.dataset.date ] ) ).toEqual( [
			[ '5', '2026-12-16 18:00:00' ],
			[ '5', '2026-12-23 18:00:00' ],
			[ '6', '' ],
		] );
		expect( getEntityRecords ).toHaveBeenCalledWith( 'postType', 'gatherpress_event', { include: [ 5, 6 ], per_page: 2 } );
	} );

	it( 'edits the first row, and the row clicked after', () => {
		const { container } = renderEdit();
		const editable = () => rowsOf( container ).findIndex( ( row ) => row.querySelector( '[data-editable]' ) );

		expect( editable() ).toBe( 0 );

		fireEvent.click( rowsOf( container )[ 1 ].querySelector( '[data-preview]' ) );

		expect( editable() ).toBe( 1 );
		expect( rowsOf( container )[ 1 ].querySelector( '[data-preview]' ) ).toHaveStyle( { display: 'none' } );
	} );

	it( "edits the first row whose occurrence sets nothing of its own, and shows an occurrence's own values in the row edited", () => {
		useRestRecords.mockReturnValue( {
			records: [
				{ id: 5, type: 'gatherpress_event', gatherpress_occurrence: { ...occurrence( 16 ), override: { title: 'Huddle with Nilo' } } },
				{ id: 5, type: 'gatherpress_event', gatherpress_occurrence: occurrence( 23 ) },
			],
			failed: false,
			refetch,
		} );

		const { container } = renderEdit();
		const editable = () => rowsOf( container ).findIndex( ( row ) => row.querySelector( '[data-editable]' ) );

		expect( rowsOf( container ).map( ( row ) => row.dataset.override ) ).toEqual( [ 'Huddle with Nilo', '' ] );
		expect( editable() ).toBe( 1 );

		fireEvent.click( rowsOf( container )[ 0 ].querySelector( '[data-preview]' ) );

		expect( editable() ).toBe( 0 );
		// The row edited has no context of its own, so its blocks get the occurrence's own values.
		expect( rowsOf( container )[ 0 ].dataset.override ).toBe( 'Huddle with Nilo' );
		expect( container.querySelectorAll( '[data-testid="row"] [data-testid="row"]' ) ).toHaveLength( 0 );
	} );

	it( 'switches between list and grid', () => {
		const setAttributes = jest.fn();
		const { getByText, container } = renderEdit( {
			layout: { type: 'grid', columnCount: 2, minimumColumnWidth: '12rem' },
			setAttributes,
		} );

		expect( container.querySelector( 'ul' ) ).toHaveClass( 'columns-2', 'has-native-responsive-grid' );
		expect( getByText( 'Grid view' ) ).toHaveAttribute( 'aria-pressed', 'true' );

		fireEvent.click( getByText( 'List view' ) );
		expect( setAttributes ).toHaveBeenCalledWith( { layout: { type: 'default', columnCount: 2, minimumColumnWidth: '12rem' } } );

		fireEvent.click( getByText( 'Grid view' ) );
		expect( setAttributes ).toHaveBeenLastCalledWith( { layout: { type: 'grid', columnCount: 2, minimumColumnWidth: '12rem' } } );
	} );
} );
