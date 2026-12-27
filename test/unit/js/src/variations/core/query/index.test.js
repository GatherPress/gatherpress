/**
 * External dependencies
 */
import { describe, expect, it, jest } from '@jest/globals';

/**
 * WordPress dependencies
 */
import { registerBlockVariation } from '@wordpress/blocks';

/**
 * Internal dependencies
 */
import '@src/variations/core/query';

jest.mock( '@wordpress/blocks', () => ( { registerBlockVariation: jest.fn() } ) );

// Each of these registers things of its own, and has its own tests.
jest.mock( '@src/variations/core/query/controls', () => ( {} ) );
jest.mock( '@src/variations/core/query/expose', () => ( {} ) );
jest.mock( '@src/variations/core/query/patterns', () => ( {} ) );
jest.mock( '@src/variations/core/query/post-template', () => ( {} ) );
jest.mock( '@src/variations/core/query/occurrence-overrides', () => ( {} ) );
jest.mock( '@src/variations/core/query/start-blank', () => ( {} ) );

describe( 'Event Query Loop variation', () => {
	it( 'adds a query of upcoming events, soonest first, to the inserter', () => {
		expect( registerBlockVariation ).toHaveBeenCalledTimes( 1 );

		const [ block, variation ] = registerBlockVariation.mock.calls[ 0 ];

		expect( block ).toBe( 'core/query' );
		expect( variation ).toMatchObject( {
			name: 'gatherpress-event-query',
			title: 'Event Query Loop',
			attributes: {
				namespace: 'gatherpress-event-query',
				query: {
					postType: 'gatherpress_event',
					gatherpress_event_query: 'upcoming',
					include_unfinished: 1,
					orderBy: 'datetime',
					order: 'asc',
					inherit: false,
				},
			},
		} );
		expect( variation.scope ).toContain( 'inserter' );
	} );

	it( 'sets no inner blocks, so the patterns are offered on insert', () => {
		expect( registerBlockVariation.mock.calls[ 0 ][ 1 ] ).not.toHaveProperty( 'innerBlocks' );
	} );
} );
