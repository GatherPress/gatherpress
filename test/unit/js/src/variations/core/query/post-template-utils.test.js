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
	editableRowKey,
	listsEachDate,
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

	it( 'knows an Event Query saved before its event setting by its namespace', () => {
		expect( listsEventDates( { postType: 'gatherpress_event' }, 'gatherpress-event-query', true ) ).toBe( true );
		expect( listsEventDates( { postType: 'gatherpress_event', inherit: true }, 'gatherpress-event-query', true ) ).toBe( false );
		expect( listsEventDates( { postType: 'post' }, 'other', true ) ).toBe( false );
	} );

	it( 'leaves a venue loop under that namespace alone', () => {
		expect( listsEventDates( { postType: 'gatherpress_venue' }, 'gatherpress-event-query', false ) ).toBe( false );
		expect( listsEventDates( { postType: 'gatherpress_venue' }, 'gatherpress-event-query' ) ).toBe( false );
	} );
} );

describe( 'listsEachDate', () => {
	it( 'lists each date where the site does', () => {
		expect( listsEachDate( { gatherpress_event_query: 'upcoming' } ) ).toBe( true );
		expect( listsEachDate( { gatherpress_event_query: 'past' } ) ).toBe( true );
		expect( listsEachDate( {} ) ).toBe( true );
		expect( listsEachDate( { gatherpress_event_query: 'all', gatherpress_date_range: 'this_month' } ) ).toBe( true );
		expect( listsEachDate( { gatherpress_event_query: 'all', gatherpress_date_range: 'custom', gatherpress_date_after: '2026-12-01' } ) ).toBe( true );
		expect( listsEachDate( { gatherpress_event_query: 'all', gatherpress_date_range: 'custom', gatherpress_date_before: '2026-12-31' } ) ).toBe( true );
	} );

	it( 'lists each event once for all events with no range', () => {
		expect( listsEachDate( { gatherpress_event_query: 'all' } ) ).toBe( false );
		expect( listsEachDate( { gatherpress_event_query: 'all', gatherpress_date_range: '' } ) ).toBe( false );
		expect( listsEachDate( { gatherpress_event_query: 'all', gatherpress_date_range: 'custom' } ) ).toBe( false );
	} );

	it( 'lists each event once where the site reads no filter', () => {
		expect( listsEachDate( { gatherpress_event_query: '' } ) ).toBe( false );
		expect( listsEachDate( { gatherpress_event_query: 'all', gatherpress_date_range: 'next_decade' } ) ).toBe( false );
		expect( listsEachDate( { gatherpress_event_query: 'all', gatherpress_date_range: 'custom', gatherpress_date_after: '2026-02-31' } ) ).toBe( false );
		expect( listsEachDate( { gatherpress_event_query: 'all', gatherpress_date_range: 'custom', gatherpress_date_after: 'soon' } ) ).toBe( false );
		expect( listsEachDate( { gatherpress_event_query: 'all', gatherpress_date_range: 'custom', gatherpress_date_before: 20261231 } ) ).toBe( false );
	} );

	it( 'lists each event once when the block shows repeating events once', () => {
		expect( listsEachDate( { gatherpress_event_query: 'upcoming', gatherpress_occurrences: 0 } ) ).toBe( false );
		expect( listsEachDate( { gatherpress_event_query: 'all', gatherpress_date_range: 'this_month', gatherpress_occurrences: false } ) ).toBe( false );
	} );

	it( 'lists each date whatever the filter when the block saves it as on, as the server does', () => {
		expect( listsEachDate( { gatherpress_event_query: 'all', gatherpress_occurrences: 1 } ) ).toBe( true );
		expect( listsEachDate( { gatherpress_event_query: 'all', gatherpress_occurrences: '1' } ) ).toBe( true );
		expect( listsEachDate( { gatherpress_event_query: 'all', gatherpress_occurrences: true } ) ).toBe( true );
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
			gatherpress_occurrences: 1,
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

	it( 'asks for each event once where the site lists them once', () => {
		expect( buildEventDatesArgs( { gatherpress_event_query: 'all' }, null ) ).toHaveProperty( 'gatherpress_occurrences', 0 );
		expect( buildEventDatesArgs( { gatherpress_event_query: 'upcoming', gatherpress_occurrences: 0 }, null ) )
			.toHaveProperty( 'gatherpress_occurrences', 0 );
	} );

	it( 'leaves out what the query does not set', () => {
		expect( buildEventDatesArgs( { gatherpress_event_query: 'past', excludeCurrent: true }, null ) ).toEqual( {
			offset: 0,
			order: undefined,
			orderby: undefined,
			gatherpress_event_query: 'past',
			gatherpress_occurrences: 1,
			_fields: 'id,type,class_list,gatherpress_occurrence',
		} );
	} );
} );

describe( 'rowKey', () => {
	it( 'keys a row by its event and date', () => {
		expect( rowKey( { id: 5, gatherpress_occurrence: { recurrence_id: '20261216T180000' } } ) ).toBe( '5:20261216T180000:' );
		expect( rowKey( { id: 5 } ) ).toBe( '5::' );
	} );

	it( 'tells apart two dates with one key in different timezones', () => {
		const date = ( timezone ) => ( { id: 5, gatherpress_occurrence: { recurrence_id: '20261216T180000', timezone } } );

		expect( rowKey( date( 'UTC' ) ) ).not.toBe( rowKey( date( 'America/New_York' ) ) );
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
				key: '5:20261216T180000:',
				context: {
					postType: 'gatherpress_event',
					postId: 5,
					classList: [ 'post-5' ],
					'gatherpress/occurrence': { ...occurrence, post_id: 5 },
				},
			},
			{
				key: '6::',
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

describe( 'editableRowKey', () => {
	const row = ( key, override ) => ( {
		key,
		context: { postId: 4, 'gatherpress/occurrence': { recurrence_id: key, post_id: 4, ...( override ? { override } : {} ) } },
	} );

	it( 'edits the first row whose date sets nothing of its own', () => {
		const rows = [ row( 'a', { title: 'Huddle with Nilo' } ), row( 'b' ), row( 'c' ) ];

		expect( editableRowKey( rows ) ).toBe( 'b' );
		expect( editableRowKey( [ { key: 'single', context: { postId: 6 } }, row( 'b' ) ] ) ).toBe( 'single' );
	} );

	it( 'edits the first row when every date sets something of its own', () => {
		expect( editableRowKey( [ row( 'a', { title: 'One' } ), row( 'b', { content: 'Two' } ) ] ) ).toBe( 'a' );
	} );

	it( 'edits the row picked, even one whose date sets its own values, while the list has it', () => {
		const rows = [ row( 'a', { title: 'Huddle with Nilo' } ), row( 'b' ), row( 'c' ) ];

		expect( editableRowKey( rows, 'a' ) ).toBe( 'a' );
		expect( editableRowKey( rows, 'c' ) ).toBe( 'c' );
		expect( editableRowKey( rows, 'gone' ) ).toBe( 'b' );
	} );

	it( 'edits nothing without rows', () => {
		expect( editableRowKey( [] ) ).toBeUndefined();
	} );
} );
