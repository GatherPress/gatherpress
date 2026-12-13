/**
 * External dependencies
 */
import { describe, expect, it, jest } from '@jest/globals';

const mockUpdateSettings = jest.fn();

jest.mock( '@wordpress/block-editor', () => ( { store: 'core/block-editor' } ) );

// Blocks become plain data, so the serialized pattern can be read back.
jest.mock( '@wordpress/blocks', () => ( {
	// The templates import block variations, which register on import.
	registerBlockVariation: jest.fn(),
	getBlockType: () => ( {} ),
	createBlock: ( name, attributes = {}, innerBlocks = [] ) => ( { name, attributes, innerBlocks } ),
	serialize: ( blocks ) => JSON.stringify( blocks ),
} ) );

jest.mock( '@wordpress/data', () => ( {
	select: () => ( { getSettings: () => ( { __experimentalBlockPatterns: [] } ) } ),
	dispatch: () => ( { updateSettings: mockUpdateSettings } ),
} ) );

jest.mock( '@wordpress/dom-ready', () => ( callback ) => callback() );

global.wp = { data: { subscribe: jest.fn() } };

require( '@src/variations/core/query/patterns' );

describe( 'Event Query Loop patterns', () => {
	it( 'registers the Event Map pattern: the map, then the list, pagination and no results', () => {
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
			'gatherpress/venue-map',
			'core/post-template',
			'core/query-pagination',
			'core/query-no-results',
		] );
		expect( query.innerBlocks[ 0 ].attributes ).toEqual( { showQueryEvents: true } );
		expect( query.innerBlocks[ 1 ].innerBlocks.map( ( { name } ) => name ) ).toEqual( [
			'gatherpress/event-date',
			'core/post-title',
		] );
	} );
} );
