/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import '@testing-library/jest-dom';
import { fireEvent, render } from '@testing-library/react';

jest.mock( '@wordpress/block-editor', () => ( {
	BlockControls: ( { children } ) => <div>{ children }</div>,
	BlockContextProvider: ( { value, children } ) => (
		<div data-testid="row" data-post={ value.postId } data-date={ value[ 'gatherpress/occurrence' ]?.start ?? '' }>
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

const [ , , withEventDates ] = addFilter.mock.calls.find( ( call ) => 'blocks.registerBlockType' === call[ 0 ] );
const CoreEdit = () => <p>core post template</p>;
const { edit: Edit } = withEventDates( { edit: CoreEdit }, 'core/post-template' );
const QUERY = { postType: 'gatherpress_event', gatherpress_event_query: 'upcoming', perPage: 5 };
const occurrence = ( day ) => ( { recurrence_id: `202612${ day }T180000`, start: `2026-12-${ day } 18:00:00` } );
const ROWS = [
	{ id: 5, type: 'gatherpress_event', gatherpress_occurrence: occurrence( 16 ) },
	{ id: 5, type: 'gatherpress_event', gatherpress_occurrence: occurrence( 23 ) },
	{ id: 6, type: 'gatherpress_event' },
];

let getEntityRecords;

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
						getPostType: () => ( { rest_base: 'gatherpress_events' } ),
						getTaxonomies: () => [],
					}
					: { getBlocks: () => [] },
			),
		);
		useRestRecords.mockReturnValue( { records: ROWS, failed: false } );
	} );

	it( 'leaves other blocks as they are', () => {
		const settings = { edit: CoreEdit };

		expect( withEventDates( settings, 'core/paragraph' ) ).toBe( settings );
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

	it( 'asks for each date of the query\'s events', () => {
		renderEdit();

		const path = useRestRecords.mock.calls[ 0 ][ 0 ];

		expect( path ).toContain( '/wp/v2/gatherpress_events?' );
		expect( path ).toContain( 'gatherpress_occurrences=true' );
		expect( path ).toContain( 'per_page=5' );
	} );

	it( 'uses the preview post type, posts by default, and the query\'s terms', () => {
		const getPostType = jest.fn( ( type ) => ( { rest_base: `${ type }s` } ) );
		useSelect.mockImplementation( ( callback ) =>
			callback( () => ( {
				getEntityRecords,
				getPostType,
				getTaxonomies: () => [ { slug: 'category', rest_base: 'categories' } ],
				getBlocks: () => [],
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

	it( 'waits for the post type and its taxonomies before asking', () => {
		useSelect.mockImplementation( ( callback ) =>
			callback( () => ( { getEntityRecords, getPostType: () => undefined, getTaxonomies: () => null, getBlocks: () => [] } ) ),
		);
		useRestRecords.mockReturnValue( { records: null, failed: false } );

		const { getByText } = renderEdit( { query: { ...QUERY, taxQuery: { include: { category: [ 4 ] } } } } );

		expect( useRestRecords ).toHaveBeenCalledWith( null );
		expect( getByText( 'spinner' ) ).toBeInTheDocument();
	} );

	it( 'says when the events could not be loaded, or there are none', () => {
		useRestRecords.mockReturnValue( { records: [], failed: true } );
		expect( renderEdit().getByText( 'The events could not be loaded.' ) ).toBeInTheDocument();

		useRestRecords.mockReturnValue( { records: [], failed: false } );
		expect( renderEdit().getByText( 'No results found.' ) ).toBeInTheDocument();
	} );

	it( 'lists a row for each date, each with its date, and loads the events at once', () => {
		const { getAllByTestId } = renderEdit();
		const rows = getAllByTestId( 'row' );

		expect( rows.map( ( row ) => [ row.dataset.post, row.dataset.date ] ) ).toEqual( [
			[ '5', '2026-12-16 18:00:00' ],
			[ '5', '2026-12-23 18:00:00' ],
			[ '6', '' ],
		] );
		expect( getEntityRecords ).toHaveBeenCalledWith( 'postType', 'gatherpress_event', { include: [ 5, 6 ], per_page: 2 } );
	} );

	it( 'edits the first row, and the row clicked after', () => {
		const { getAllByTestId } = renderEdit();
		const editable = () => getAllByTestId( 'row' ).findIndex( ( row ) => row.querySelector( '[data-editable]' ) );

		expect( editable() ).toBe( 0 );

		fireEvent.click( getAllByTestId( 'row' )[ 1 ].querySelector( '[data-preview]' ) );

		expect( editable() ).toBe( 1 );
		expect( getAllByTestId( 'row' )[ 1 ].querySelector( '[data-preview]' ) ).toHaveStyle( { display: 'none' } );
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
