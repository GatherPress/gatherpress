/**
 * External dependencies
 */
import { describe, expect, it, jest } from '@jest/globals';
import { renderHook } from '@testing-library/react';

const mockGetEntityRecord = jest.fn();

jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );
jest.mock( '@wordpress/data', () => {
	const stores = {
		core: {
			getPostTypes: () => [
				{ slug: 'post', supports: {} },
				{ slug: 'session', supports: { 'gatherpress-event-date': true } },
			],
			getPostType: () => undefined,
			getEntityRecord: ( ...args ) => mockGetEntityRecord( ...args ),
		},
		'core/editor': { getCurrentPostId: () => 9, getCurrentPostType: () => 'page' },
	};

	return { select: jest.fn(), useSelect: ( callback ) => callback( ( name ) => stores[ name ] ) };
} );

/**
 * Internal dependencies
 */
import { useSourcePostDates } from '@src/blocks/calendar/hooks/use-source-post-dates';

describe( 'useSourcePostDates', () => {
	it( 'has no event by default', () => {
		expect( renderHook( () => useSourcePostDates( {} ) ).result.current ).toMatchObject( { hasPost: false, effectivePostId: 0 } );
		expect( mockGetEntityRecord ).not.toHaveBeenCalled();
	} );

	it( 'gives a chosen event\'s dates, from the first post type with event dates', () => {
		mockGetEntityRecord.mockReturnValue( {
			title: { rendered: 'Camp' },
			meta: { gatherpress_datetime_start: '2027-03-01 10:00:00', gatherpress_datetime_end: '2027-03-04 12:00:00' },
		} );

		expect( renderHook( () => useSourcePostDates( { dateRangeSource: 'selected', postId: 5 } ) ).result.current ).toEqual( {
			startDate: '2027-03-01',
			endDate: '2027-03-04',
			postTitle: 'Camp',
			hasPost: true,
			effectivePostId: 5,
		} );
		expect( mockGetEntityRecord ).toHaveBeenCalledWith( 'postType', 'session', 5 );
	} );
} );
