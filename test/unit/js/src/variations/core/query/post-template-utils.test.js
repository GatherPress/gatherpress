/**
 * External dependencies
 */
import { describe, expect, it } from '@jest/globals';

/**
 * Internal dependencies
 */
import {
	buildEventDatesArgs,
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
