/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';

/**
 * WordPress dependencies
 */
import { select } from '@wordpress/data';
import { addFilter } from '@wordpress/hooks';

/**
 * Internal dependencies
 */
import { onlyChangedMeta } from '@src/supports/date-meta-save';

jest.mock( '@wordpress/data', () => ( { select: jest.fn() } ) );
jest.mock( '@wordpress/hooks', () => ( { addFilter: jest.fn() } ) );
jest.mock( '@src/helpers/event', () => ( { DATE_POST_TYPE: 'gatherpress_date' } ) );

/**
 * Have the editor hold a post, loaded with the given meta.
 *
 * @since TBD
 *
 * @param {string} postType The post's type.
 * @param {Object} meta     Its meta as loaded.
 *
 * @return {void}
 */
const editing = ( postType, meta ) => {
	select.mockReturnValue( {
		getCurrentPostType: () => postType,
		getCurrentPost: () => ( { meta } ),
	} );
};

describe( 'date meta save', () => {
	beforeEach( () => {
		// The date loaded its event's values: capacity 25, RSVP on.
		editing( 'gatherpress_date', { gatherpress_capacity: 25, gatherpress_enable_rsvp: 1 } );
	} );

	it( 'registers the filter', () => {
		expect( addFilter ).toHaveBeenCalledWith( 'editor.preSavePost', 'gatherpress/date-meta-save', onlyChangedMeta );
	} );

	it( "sends only the date's changed meta", () => {
		expect(
			onlyChangedMeta( { id: 55, title: 'T', meta: { gatherpress_capacity: 30, gatherpress_enable_rsvp: 1 } } ),
		).toEqual( { id: 55, title: 'T', meta: { gatherpress_capacity: 30 } } );
	} );

	it( 'sends no meta when none changed', () => {
		expect( onlyChangedMeta( { id: 55, meta: { gatherpress_capacity: 25, gatherpress_enable_rsvp: 1 } } ) ).toEqual( {
			id: 55,
		} );
	} );

	it( 'leaves other posts, and saves without meta, as they are', () => {
		const edits = { id: 55, title: 'T' };

		expect( onlyChangedMeta( edits ) ).toBe( edits );
		expect( onlyChangedMeta( undefined ) ).toBeUndefined();

		editing( 'gatherpress_event', { gatherpress_capacity: 25 } );

		const event = { id: 7, meta: { gatherpress_capacity: 25 } };

		expect( onlyChangedMeta( event ) ).toBe( event );

		select.mockReturnValue( undefined );
		expect( onlyChangedMeta( event ) ).toBe( event );
	} );

	it( 'sends all meta when the loaded post has none', () => {
		select.mockReturnValue( { getCurrentPostType: () => 'gatherpress_date', getCurrentPost: () => null } );

		expect( onlyChangedMeta( { id: 55, meta: { gatherpress_capacity: 25 } } ) ).toEqual( {
			id: 55,
			meta: { gatherpress_capacity: 25 },
		} );
	} );
} );
