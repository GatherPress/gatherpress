/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';

/**
 * WordPress dependencies
 */
import { dispatch, select, subscribe } from '@wordpress/data';
import { addFilter } from '@wordpress/hooks';

/**
 * Internal dependencies
 */
import { onlyChangedMeta, onlyEditedContent, watchContentEdits } from '@src/supports/date-meta-save';

jest.mock( '@wordpress/data', () => ( { dispatch: jest.fn(), select: jest.fn(), subscribe: jest.fn() } ) );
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

describe( 'date content save', () => {
	const editEntityRecord = jest.fn();

	/**
	 * Have the editor hold a date with the given pending edits.
	 *
	 * @since TBD
	 *
	 * @param {number}  id       The date's post ID.
	 * @param {Object}  edits    Its pending edits.
	 * @param {boolean} isSaving Whether it is being saved.
	 * @param {string}  postType Its post type.
	 *
	 * @return {void}
	 */
	const holding = ( id, edits, isSaving = false, postType = 'gatherpress_date' ) => {
		select.mockImplementation( ( store ) =>
			'core' === store
				? { getEntityRecordEdits: () => edits }
				: {
					getCurrentPostType: () => postType,
					getCurrentPostId: () => id,
					isSavingPost: () => isSaving,
				},
		);
	};

	beforeEach( () => {
		editEntityRecord.mockClear();
		dispatch.mockReturnValue( { editEntityRecord } );
	} );

	it( 'watches the entity store and registers the filter', () => {
		expect( subscribe ).toHaveBeenCalledWith( watchContentEdits, 'core' );
		expect( addFilter ).toHaveBeenCalledWith(
			'editor.preSavePost',
			'gatherpress/date-content-save',
			onlyEditedContent,
		);
	} );

	it( 'drops content the organizer left alone, and its pending edit', () => {
		// Blocks changed on load without being an edit, as the old map block does.
		holding( 1, { blocks: [] } );
		watchContentEdits();

		expect( onlyEditedContent( { id: 1, title: 'T', content: 'migrated' } ) ).toEqual( { id: 1, title: 'T' } );
		expect( editEntityRecord ).toHaveBeenCalledWith(
			'postType',
			'gatherpress_date',
			1,
			{ content: undefined },
			{ undoIgnore: true },
		);
	} );

	it( 'ignores the content the editor writes as it saves', () => {
		holding( 2, { blocks: [], content: 'serialized' } );
		watchContentEdits();
		holding( 2, { content: () => 'serialized' }, true );
		watchContentEdits();

		expect( onlyEditedContent( { id: 2, content: 'serialized' } ) ).toEqual( { id: 2 } );
	} );

	it( 'keeps content changed in the block editor, on later saves too', () => {
		holding( 3, { content: () => 'own' } );
		watchContentEdits();
		holding( 3, {} );
		watchContentEdits();

		const edits = { id: 3, content: 'own' };

		expect( onlyEditedContent( edits ) ).toBe( edits );
		expect( editEntityRecord ).not.toHaveBeenCalled();
	} );

	it( 'keeps content typed in the code editor', () => {
		holding( 4, { content: 'typed' } );
		watchContentEdits();

		const edits = { id: 4, content: 'typed' };

		expect( onlyEditedContent( edits ) ).toBe( edits );
	} );

	it( 'keeps content in an autosave', () => {
		holding( 5, {} );

		const edits = { id: 5, content: 'preview' };

		expect( onlyEditedContent( edits, { isAutosave: true } ) ).toBe( edits );
		expect( editEntityRecord ).not.toHaveBeenCalled();
	} );

	it( 'leaves other posts, and saves without content, as they are', () => {
		holding( 6, {}, false, 'gatherpress_event' );
		watchContentEdits();

		const event = { id: 6, content: 'c' };

		expect( onlyEditedContent( event ) ).toBe( event );

		holding( 7, undefined );
		watchContentEdits();

		const title = { id: 7, title: 'T' };

		expect( onlyEditedContent( title ) ).toBe( title );
		expect( onlyEditedContent( undefined ) ).toBeUndefined();

		select.mockReturnValue( undefined );
		watchContentEdits();
		expect( onlyEditedContent( event ) ).toBe( event );
	} );
} );
