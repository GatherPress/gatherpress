/**
 * External dependencies.
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { act, renderHook } from '@testing-library/react';

jest.mock( '@wordpress/data', () => ( {
	select: jest.fn( () => ( { getEditorSettings: () => ( {} ) } ) ),
	useSelect: jest.fn(),
} ) );
jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );
let mockStartOfWeek = 1;

jest.mock( '@wordpress/date', () => ( { getSettings: () => ( { l10n: { startOfWeek: mockStartOfWeek } } ) } ) );
jest.mock( '@wordpress/api-fetch', () => jest.fn() );

/**
 * WordPress dependencies.
 */
import apiFetch from '@wordpress/api-fetch';
import { useSelect } from '@wordpress/data';

/**
 * Internal dependencies.
 */
import { useCalendarData } from '@src/blocks/calendar/hooks/use-calendar-data';

const EVENT = {
	id: 5,
	type: 'gatherpress_event',
	meta: { gatherpress_datetime_start: '2026-12-02 18:00:00', gatherpress_is_all_day: false },
};
const RECORDS = [ EVENT ];
const EVENT_TYPE = { rest_base: 'gatherpress_events', supports: { 'gatherpress-event-date': true } };
const DECEMBER = { startDate: '2026-12-01', endDate: '2026-12-31' };

/**
 * Give the hook a store with the event and a post type.
 *
 * @param {Object} postType The post type record.
 *
 * @return {Function} The getEntityRecords mock.
 */
const giveStore = ( postType = EVENT_TYPE ) => {
	const getEntityRecords = jest.fn( () => RECORDS );

	useSelect.mockImplementation( ( callback ) =>
		callback( () => ( {
			getEntityRecords,
			getTaxonomies: () => [],
			getPostType: () => postType,
		} ) ),
	);

	return getEntityRecords;
};

describe( 'useCalendarData', () => {
	beforeEach( () => {
		apiFetch.mockReset();
	} );

	it( 'gives no posts without a query', () => {
		giveStore();

		const { result } = renderHook( () => useCalendarData( null, DECEMBER ) );

		expect( result.current ).toEqual( { posts: [], startOfWeek: 0 } );
		expect( apiFetch ).not.toHaveBeenCalled();
	} );

	it( 'gives an event an entry for each occurrence in the range once they load', async () => {
		const getEntityRecords = giveStore();
		let resolve;
		apiFetch.mockReturnValue( new Promise( ( yes ) => ( resolve = yes ) ) );

		const { result } = renderHook( () => useCalendarData( { postType: 'gatherpress_event' }, DECEMBER ) );

		// The stored records keep the event's own occurrence; the range's occurrences come apart from them.
		expect( getEntityRecords.mock.calls[ 0 ][ 2 ] ).not.toHaveProperty( '_fields' );
		expect( result.current.posts ).toBe( RECORDS );

		const path = apiFetch.mock.calls[ 0 ][ 0 ].path;
		expect( path ).toContain( '/wp/v2/gatherpress_events?' );
		expect( path ).toContain( '_fields=id%2Cgatherpress_occurrences' );
		expect( path ).toContain( 'start_date=2026-12-01' );
		expect( path ).not.toContain( '_embed' );

		await act( async () =>
			resolve( [
				{
					id: 5,
					gatherpress_occurrences: [
						{ recurrence_id: '20261216T180000', start: '2026-12-16 18:00:00', end: '2026-12-16 19:00:00' },
						{ recurrence_id: '20261223T180000', start: '2026-12-23 18:00:00', end: '2026-12-23 19:00:00' },
					],
				},
			] ),
		);

		expect( result.current.startOfWeek ).toBe( 1 );
		expect( result.current.posts.map( ( post ) => post.meta.gatherpress_datetime_start ) ).toEqual( [
			'2026-12-16 18:00:00',
			'2026-12-23 18:00:00',
		] );
		expect( result.current.posts[ 1 ].gatherpress_recurrence_id ).toBe( '20261223T180000' );
	} );

	it( 'keeps each event as it is when the occurrences fail to load', async () => {
		giveStore();
		apiFetch.mockRejectedValue( new Error( 'rest_forbidden' ) );

		const { result } = renderHook( () => useCalendarData( { postType: 'gatherpress_event' }, DECEMBER ) );

		await act( async () => {} );

		expect( result.current.posts ).toEqual( RECORDS );
	} );

	it( 'fetches the occurrences again when an event is saved, and only then', async () => {
		const getEntityRecords = giveStore();
		apiFetch.mockResolvedValue( [] );

		const { rerender } = renderHook( () => useCalendarData( { postType: 'gatherpress_event' }, DECEMBER ) );

		await act( async () => {} );
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );

		// Receiving other records gives a new list of the same records, which isn't a save.
		getEntityRecords.mockReturnValue( [ { ...EVENT } ] );
		rerender();
		await act( async () => {} );
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );

		// Saving the event changes its modified time.
		getEntityRecords.mockReturnValue( [ { ...EVENT, modified: '2026-12-08T10:00:00' } ] );
		rerender();
		await act( async () => {} );

		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'asks for no occurrences for a post type that is not an event, or without a range', () => {
		giveStore( { rest_base: 'posts', supports: {} } );
		renderHook( () => useCalendarData( { postType: 'post' }, DECEMBER ) );

		giveStore();
		renderHook( () => useCalendarData( { postType: 'gatherpress_event' }, null ) );

		expect( apiFetch ).not.toHaveBeenCalled();
	} );

	it( 'asks for what the Query Loop filters by', async () => {
		const getEntityRecords = giveStore();
		apiFetch.mockResolvedValue( [] );
		useSelect.mockImplementation( ( callback ) =>
			callback( () => ( {
				getEntityRecords,
				getTaxonomies: () => [ { slug: 'gatherpress_topic', rest_base: 'topics' } ],
				getPostType: () => EVENT_TYPE,
			} ) ),
		);

		renderHook( () =>
			useCalendarData(
				{
					postType: 'gatherpress_event',
					taxQuery: { include: { gatherpress_topic: [ 3 ] } },
					shadow_filter: true,
					gatherpress_shadow_source_post_id: 9,
					gatherpress_shadow_source_post_type: 'gatherpress_venue',
					author: '2',
					search: 'jazz',
					orderBy: 'datetime',
					order: 'asc',
				},
				DECEMBER,
				true,
			),
		);
		await act( async () => {} );

		expect( getEntityRecords.mock.calls[ 0 ] ).toEqual( [
			'postType',
			'gatherpress_event',
			expect.objectContaining( {
				status: [ 'publish', 'future' ],
				topics: [ 3 ],
				shadow_filter: true,
				gatherpress_shadow_source_post_id: 9,
				gatherpress_shadow_source_post_type: 'gatherpress_venue',
				author: '2',
				search: 'jazz',
				orderBy: 'datetime',
				order: 'asc',
			} ),
		] );
	} );

	it( 'shows posts without a post type, and none while they load', () => {
		const getEntityRecords = jest.fn( () => null );
		const getTaxonomies = jest.fn( () => null );
		mockStartOfWeek = undefined;
		useSelect.mockImplementation( ( callback ) =>
			callback( () => ( { getEntityRecords, getTaxonomies, getPostType: () => undefined } ) ),
		);

		const { result } = renderHook( () => useCalendarData( { taxQuery: { category: [ 1 ] } }, DECEMBER ) );
		mockStartOfWeek = 1;

		expect( getEntityRecords.mock.calls[ 0 ].slice( 0, 2 ) ).toEqual( [ 'postType', 'post' ] );
		expect( getTaxonomies ).toHaveBeenCalledWith( expect.objectContaining( { type: 'post' } ) );
		expect( result.current ).toEqual( { posts: [], startOfWeek: 0 } );
	} );
} );
