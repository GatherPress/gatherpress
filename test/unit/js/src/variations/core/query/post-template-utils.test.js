/**
 * External dependencies
 */
import { describe, expect, it } from '@jest/globals';

/**
 * Internal dependencies
 */
import {
	buildEventDatesArgs,
	buildRows,
	listsEventDates,
	rowKey,
} from '@src/variations/core/query/post-template-utils';

describe( 'listsEventDates', () => {
	it( 'lists the dates of an Event Query that has its own query', () => {
		expect( listsEventDates( { gatherpress_event_query: 'upcoming', inherit: false } ) ).toBe( true );
		expect( listsEventDates( { gatherpress_event_query: 'upcoming', inherit: true } ) ).toBe( false );
		expect( listsEventDates( { postType: 'post' } ) ).toBe( false );
		expect( listsEventDates( undefined ) ).toBe( false );
	} );
} );

describe( 'buildEventDatesArgs', () => {
	it( 'sends what core\'s Post Template sends, and asks for each date', () => {
		expect(
			buildEventDatesArgs(
				{
					perPage: 5,
					offset: 2,
					postType: 'gatherpress_event',
					order: 'asc',
					orderBy: 'datetime',
					author: 3,
					search: 'meetup',
					exclude: [ 9 ],
					excludeCurrent: true,
					taxQuery: { include: { category: [ 4 ] } },
					inherit: false,
					pages: 0,
					gatherpress_event_query: 'upcoming',
					include_unfinished: 1,
				},
				12,
				[ { slug: 'category', rest_base: 'categories' } ],
			),
		).toEqual( {
			offset: 2,
			order: 'asc',
			orderby: 'datetime',
			categories: [ 4 ],
			per_page: 5,
			author: 3,
			search: 'meetup',
			exclude: [ 9, 12 ],
			gatherpress_event_query: 'upcoming',
			include_unfinished: 1,
			gatherpress_occurrences: true,
			_fields: 'id,type,class_list,gatherpress_occurrence',
		} );
	} );

	it( 'sends core\'s parent, format and sticky filters', () => {
		const args = ( extra ) => buildEventDatesArgs( { gatherpress_event_query: 'all', ...extra }, null );

		expect( args( { parents: [ 42 ], format: [ 'aside' ], sticky: 'only' } ) ).toMatchObject( {
			parent: [ 42 ],
			format: [ 'aside' ],
			sticky: true,
		} );
		expect( args( { sticky: 'exclude' } ) ).toMatchObject( { sticky: false } );
		expect( args( { sticky: 'ignore' } ) ).toMatchObject( { ignore_sticky: true } );
		expect( args( { sticky: '' } ) ).toMatchObject( { ignore_sticky: false } );
		expect( args( { parents: [], format: [] } ) ).not.toHaveProperty( 'parent' );
		expect( args( { parents: [], format: [] } ) ).not.toHaveProperty( 'format' );
	} );

	it( 'leaves out what the query does not set', () => {
		expect( buildEventDatesArgs( { gatherpress_event_query: 'past', excludeCurrent: true }, null ) ).toEqual( {
			offset: 0,
			order: undefined,
			orderby: undefined,
			gatherpress_event_query: 'past',
			gatherpress_occurrences: true,
			_fields: 'id,type,class_list,gatherpress_occurrence',
		} );
	} );
} );

describe( 'rowKey', () => {
	it( 'keys a row by its event and date', () => {
		expect( rowKey( { id: 5, gatherpress_occurrence: { recurrence_id: '20261216T180000' } } ) ).toBe( '5:20261216T180000' );
		expect( rowKey( { id: 5 } ) ).toBe( '5:' );
	} );
} );

describe( 'buildRows', () => {
	it( 'gives each row its event and date', () => {
		const occurrence = { recurrence_id: '20261216T180000', start: '2026-12-16 18:00:00' };

		expect(
			buildRows( [
				{ id: 5, type: 'gatherpress_event', class_list: [ 'post-5' ], gatherpress_occurrence: occurrence },
				{ id: 6, type: 'gatherpress_event' },
			] ),
		).toEqual( [
			{
				key: '5:20261216T180000',
				context: {
					postType: 'gatherpress_event',
					postId: 5,
					classList: [ 'post-5' ],
					'gatherpress/occurrence': { ...occurrence, post_id: 5 },
				},
			},
			{
				key: '6:',
				context: {
					postType: 'gatherpress_event',
					postId: 6,
					classList: '',
					'gatherpress/occurrence': undefined,
				},
			},
		] );
	} );
} );
