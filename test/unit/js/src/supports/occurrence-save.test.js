/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';

jest.mock( '@wordpress/data', () => ( { dispatch: jest.fn(), select: jest.fn(), subscribe: jest.fn() } ) );
jest.mock( '@wordpress/hooks', () => ( { addFilter: jest.fn() } ) );
jest.mock( '@src/helpers/event', () => ( { OVERRIDE_POST_TYPE: 'gatherpress_override' } ) );

/**
 * Load the module fresh, so no test sees another test's edited occurrences.
 *
 * @since TBD
 *
 * @return {Object} The module's exports and the mocked stores it uses.
 */
const loadDateMetaSave = () => {
	let loaded;

	jest.isolateModules( () => {
		loaded = {
			...require( '@src/supports/occurrence-save' ),
			...require( '@wordpress/data' ),
			...require( '@wordpress/hooks' ),
		};
	} );

	return loaded;
};

/**
 * Have the editor hold a post, loaded with the given meta.
 *
 * @since TBD
 *
 * @param {Function} select   The mocked select.
 * @param {string}   postType The post's type.
 * @param {Object}   meta     Its meta as loaded.
 *
 * @return {void}
 */
const editing = ( select, postType, meta ) => {
	select.mockReturnValue( {
		getCurrentPostType: () => postType,
		getCurrentPost: () => ( { meta } ),
	} );
};

describe( 'occurrence meta save', () => {
	let onlyChangedMeta;
	let select;
	let addFilter;

	beforeEach( () => {
		( { onlyChangedMeta, select, addFilter } = loadDateMetaSave() );

		// The occurrence loaded its event's values: capacity 25, RSVP on.
		editing( select, 'gatherpress_override', { gatherpress_capacity: 25, gatherpress_enable_rsvp: 1 } );
	} );

	it( 'registers the filter', () => {
		expect( addFilter ).toHaveBeenCalledWith( 'editor.preSavePost', 'gatherpress/occurrence-meta-save', onlyChangedMeta );
	} );

	it( "sends only the occurrence's changed meta", () => {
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

		editing( select, 'gatherpress_event', { gatherpress_capacity: 25 } );

		const event = { id: 7, meta: { gatherpress_capacity: 25 } };

		expect( onlyChangedMeta( event ) ).toBe( event );

		select.mockReturnValue( undefined );
		expect( onlyChangedMeta( event ) ).toBe( event );
	} );

	it( 'sends all meta when the loaded post has none', () => {
		select.mockReturnValue( { getCurrentPostType: () => 'gatherpress_override', getCurrentPost: () => null } );

		expect( onlyChangedMeta( { id: 55, meta: { gatherpress_capacity: 25 } } ) ).toEqual( {
			id: 55,
			meta: { gatherpress_capacity: 25 },
		} );
	} );
} );

describe( 'occurrence content save', () => {
	let onlyEditedContent;
	let watchContentEdits;
	let select;
	let dispatch;
	let subscribe;
	let addFilter;
	const editEntityRecord = jest.fn();

	/**
	 * Have the editor hold an occurrence with the given pending edits.
	 *
	 * @since TBD
	 *
	 * @param {number} id       The occurrence's post ID.
	 * @param {Object} edits    Its pending edits.
	 * @param {string} postType Its post type.
	 *
	 * @return {void}
	 */
	const holding = ( id, edits, postType = 'gatherpress_override' ) => {
		select.mockImplementation( ( store ) =>
			'core' === store
				? { getEntityRecordEdits: () => edits }
				: {
					getCurrentPostType: () => postType,
					getCurrentPostId: () => id,
				},
		);
	};

	beforeEach( () => {
		( { onlyEditedContent, watchContentEdits, select, dispatch, subscribe, addFilter } = loadDateMetaSave() );

		editEntityRecord.mockClear();
		dispatch.mockReturnValue( { editEntityRecord } );
	} );

	it( 'watches the entity store and registers the filter', () => {
		expect( subscribe ).toHaveBeenCalledWith( watchContentEdits, 'core' );
		expect( addFilter ).toHaveBeenCalledWith(
			'editor.preSavePost',
			'gatherpress/occurrence-content-save',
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
			'gatherpress_override',
			1,
			{ content: undefined },
			{ undoIgnore: true },
		);
	} );

	it( 'ignores the content the editor writes alongside a block change', () => {
		holding( 2, { blocks: [], content: 'serialized' } );
		watchContentEdits();

		expect( onlyEditedContent( { id: 2, content: 'serialized' } ) ).toEqual( { id: 2 } );
	} );

	it( 'keeps content changed in the block editor during a save for the next save', () => {
		holding( 8, { content: () => 'edited' } );
		watchContentEdits();

		const edits = { id: 8, content: 'submitted' };

		expect( onlyEditedContent( edits ) ).toBe( edits );
		expect( editEntityRecord ).not.toHaveBeenCalled();

		// The next save keeps the content the organizer changed.
		holding( 8, { content: 'edited' } );

		const next = { id: 8, content: 'edited' };

		expect( onlyEditedContent( next ) ).toBe( next );
	} );

	it( 'sends no content when it changed during the save, and keeps the change for the next save', () => {
		holding( 10, { content: 'edited' } );

		// What this save holds predates the change, so it may be a block's rewrite only.
		expect( onlyEditedContent( { id: 10, content: 'submitted' } ) ).toEqual( { id: 10 } );
		expect( editEntityRecord ).not.toHaveBeenCalled();

		// The next save keeps the content the organizer changed.
		const next = { id: 10, content: 'edited' };

		expect( onlyEditedContent( next ) ).toBe( next );
	} );

	it( 'keeps content typed in the code editor after the save filter ran', () => {
		holding( 9, {} );

		expect( onlyEditedContent( { id: 9, content: 'submitted' } ) ).toEqual( { id: 9 } );
		expect( editEntityRecord ).toHaveBeenCalledTimes( 1 );

		// Typed while the save request runs, after the filter cleared the pending edit.
		holding( 9, { content: 'typed' } );
		watchContentEdits();

		const next = { id: 9, content: 'typed' };

		expect( onlyEditedContent( next ) ).toBe( next );
	} );

	it( 'keeps content changed in the block editor, on later saves too', () => {
		holding( 3, { content: () => 'own' } );
		watchContentEdits();

		// Saving writes the serialized content as a pending string.
		holding( 3, { content: 'own' } );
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

	it( 'drops unchanged content from an autosave too', () => {
		holding( 5, {} );

		// A draft occurrence's autosave updates the occurrence itself, so a copy would be stored.
		expect( onlyEditedContent( { id: 5, content: 'autosaved' } ) ).toEqual( { id: 5 } );
		expect( editEntityRecord ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'leaves other posts, and saves without content, as they are', () => {
		holding( 6, {}, 'gatherpress_event' );
		watchContentEdits();

		const event = { id: 6, content: 'c' };

		expect( onlyEditedContent( event ) ).toBe( event );

		holding( 7, undefined );
		watchContentEdits();

		const title = { id: 7, title: 'T' };

		expect( onlyEditedContent( title ) ).toBe( title );
		expect( onlyEditedContent( undefined ) ).toBeUndefined();
		expect( onlyEditedContent( { id: 7, content: 'unchanged' } ) ).toEqual( { id: 7 } );
		expect( onlyEditedContent( { content: 'unchanged' } ) ).toEqual( {} );

		select.mockReturnValue( undefined );
		watchContentEdits();
		expect( onlyEditedContent( event ) ).toBe( event );
	} );
} );
