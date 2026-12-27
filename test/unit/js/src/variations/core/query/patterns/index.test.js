/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';

let mockSettings;
let mockRegistered;
let mockReady;

const mockUpdateSettings = jest.fn( ( settings ) => {
	mockSettings = { ...mockSettings, ...settings };
} );

jest.mock( '@wordpress/block-editor', () => ( { store: 'core/block-editor' } ) );

// Blocks become plain data, so the serialized pattern can be read back.
jest.mock( '@wordpress/blocks', () => ( {
	// The templates import block variations, which register on import.
	registerBlockVariation: jest.fn(),
	getBlockType: ( name ) => ( mockRegistered( name ) ? {} : undefined ),
	createBlock: ( name, attributes = {}, innerBlocks = [] ) => ( { name, attributes, innerBlocks } ),
	serialize: ( blocks ) => JSON.stringify( blocks ),
} ) );

jest.mock( '@wordpress/data', () => ( {
	select: () => ( { getSettings: () => mockSettings } ),
	dispatch: () => ( { updateSettings: mockUpdateSettings } ),
} ) );

jest.mock( '@wordpress/dom-ready', () => ( callback ) => {
	mockReady = callback;
} );

global.wp = { data: { subscribe: jest.fn() } };

require( '@src/variations/core/query/patterns' );

describe( 'Event Query Loop patterns', () => {
	const names = () => mockSettings.__experimentalBlockPatterns.map( ( { name } ) => name );
	const ours = [
		'gatherpress/event-card-with-rsvp',
		'gatherpress/event-map',
		'gatherpress/event-list-compact',
		'gatherpress/event-cover-grid',
	];

	beforeEach( () => {
		jest.clearAllMocks();
		mockRegistered = () => true;
		mockSettings = { __experimentalBlockPatterns: [] };
	} );

	it( 'registers the Event Map pattern: the map, then the list, pagination and no results', () => {
		mockReady();

		const patterns = mockUpdateSettings.mock.calls[ 0 ][ 0 ].__experimentalBlockPatterns;
		const pattern = patterns.find( ( { name } ) => 'gatherpress/event-map' === name );

		expect( pattern ).toMatchObject( {
			title: 'Event Map',
			blockTypes: [ 'core/query/gatherpress-event-query' ],
			categories: [ 'gatherpress-event-query' ],
		} );

		const [ query ] = JSON.parse( pattern.content );

		expect( query.name ).toBe( 'core/query' );
		expect( query.innerBlocks.map( ( { name } ) => name ) ).toEqual( [
			'gatherpress/map',
			'core/post-template',
			'core/query-pagination',
			'core/query-no-results',
		] );
		expect( query.innerBlocks[ 0 ].attributes ).toEqual( { showQueryLoop: true } );
		expect( query.innerBlocks[ 1 ].innerBlocks.map( ( { name } ) => name ) ).toEqual( [
			'gatherpress/event-date',
			'core/post-title',
		] );
	} );

	it( "keeps the site's own patterns", () => {
		mockSettings = { __experimentalBlockPatterns: [ { name: 'theme/posts' } ] };
		mockReady();

		expect( names() ).toEqual( [ 'theme/posts', ...ours ] );
	} );

	it( 'adds its patterns before the editor has any', () => {
		mockSettings = undefined;
		mockReady();

		expect( names() ).toEqual( ours );
	} );

	it( 'puts its patterns back when the editor replaces them, and only then', () => {
		mockReady();
		expect( mockUpdateSettings ).toHaveBeenCalledTimes( 1 );

		const [ onChange ] = global.wp.data.subscribe.mock.calls[ 0 ];

		onChange();
		expect( mockUpdateSettings ).toHaveBeenCalledTimes( 1 );

		mockSettings = { __experimentalBlockPatterns: [ { name: 'theme/posts' } ] };
		onChange();
		expect( names() ).toEqual( [ 'theme/posts', ...ours ] );
	} );

	it( 'adds nothing where a block the patterns need is missing', () => {
		mockRegistered = ( name ) => 'gatherpress/map' !== name;
		mockReady();

		expect( mockUpdateSettings ).not.toHaveBeenCalled();
		expect( global.wp.data.subscribe ).not.toHaveBeenCalled();
	} );
} );
