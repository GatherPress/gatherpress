/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { renderHook } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { useVenueData } from '@src/blocks/venue-detail/hooks/use-venue-data';

const mockEditPost = jest.fn();
const mockEditEntityRecord = jest.fn();
let mockEditor;
let mockRecord;

jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );
jest.mock( '@wordpress/data', () => ( {
	useDispatch: () => ( { editPost: mockEditPost, editEntityRecord: mockEditEntityRecord } ),
	useSelect: ( callback ) =>
		callback( ( store ) => ( 'core' === store ? { getEditedEntityRecord: () => mockRecord } : mockEditor ) ),
} ) );
jest.mock( '@src/helpers/event', () => ( {
	isPostTypeSupporting: ( support, postType ) =>
		'gatherpress-venue-information' === support && 'gatherpress_venue' === postType,
} ) );

describe( 'useVenueData', () => {
	const editing = ( id, type, meta ) => ( {
		getCurrentPostId: () => id,
		getCurrentPostType: () => type,
		getEditedPostAttribute: () => meta,
	} );
	const data = ( context, fieldType = 'phone' ) => renderHook( () => useVenueData( context, fieldType ) ).result.current;

	beforeEach( () => {
		jest.clearAllMocks();
		mockEditor = editing( 1, 'gatherpress_event', {} );
		mockRecord = { meta: { gatherpress_phone: '555' } };
	} );

	it( "edits the venue of an event in the venue's own record", () => {
		const venue = data( { postId: 7, postType: 'gatherpress_venue' } );

		expect( venue ).toMatchObject( { venuePostId: 7, isEditingCurrentPost: false, fieldValue: '555' } );

		venue.updateFieldValue( '<b>556</b>' );
		expect( mockEditEntityRecord ).toHaveBeenCalledWith( 'postType', 'gatherpress_venue', 7, { meta: { gatherpress_phone: '556' } } );
		expect( mockEditPost ).not.toHaveBeenCalled();
	} );

	it( 'edits the venue being edited as the post itself', () => {
		mockEditor = editing( 7, 'gatherpress_venue', { gatherpress_website: 'https://example.test' } );
		const venue = data( undefined, 'url' );

		expect( venue ).toMatchObject( { venuePostId: 7, isEditingCurrentPost: true, fieldValue: 'https://example.test' } );

		venue.updateWebsiteUrl( 'https://example.org' );
		expect( mockEditPost ).toHaveBeenCalledWith( { meta: { gatherpress_website: 'https://example.org' } } );
		expect( mockEditEntityRecord ).not.toHaveBeenCalled();
	} );

	it( 'is empty while the venue loads', () => {
		const context = { postId: 7, postType: 'gatherpress_venue' };

		mockRecord = undefined;
		expect( data( context ) ).toMatchObject( { venueMeta: {}, fieldValue: '' } );

		mockEditor = editing( 7, 'gatherpress_venue', undefined );
		expect( data( context ) ).toMatchObject( { venueMeta: {}, fieldValue: '' } );
	} );

	it( 'has nothing to edit without a venue', () => {
		const venue = data( { postId: 1, postType: 'gatherpress_event' } );

		expect( venue ).toMatchObject( { venuePostId: 0, venueMeta: {}, fieldValue: '' } );

		venue.updateFieldValue( '556' );
		expect( mockEditPost ).not.toHaveBeenCalled();
		expect( mockEditEntityRecord ).not.toHaveBeenCalled();
	} );

	it( 'saves nothing for plain text, which is no venue detail', () => {
		const venue = data( { postId: 7, postType: 'gatherpress_venue' }, 'text' );

		expect( venue.fieldValue ).toBe( '' );
		venue.updateFieldValue( 'Hello' );
		expect( mockEditEntityRecord ).not.toHaveBeenCalled();
	} );
} );
