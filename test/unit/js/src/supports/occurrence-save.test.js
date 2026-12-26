/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';

jest.mock( '@wordpress/api-fetch', () => ( { __esModule: true, default: { use: jest.fn() } } ) );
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
			apiFetch: require( '@wordpress/api-fetch' ).default,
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

describe( 'occurrence meta save after the event changed', () => {
	let onlyChangedMeta;
	let watchEdits;
	let select;

	/**
	 * Have the editor hold occurrence 55 with the given meta, and note its edits.
	 *
	 * @since TBD
	 *
	 * @param {Object} loaded Its meta as loaded.
	 * @param {Object} meta   Its pending meta edit.
	 *
	 * @return {void}
	 */
	const holding = ( loaded, meta ) => {
		select.mockReturnValue( {
			getCurrentPostType: () => 'gatherpress_override',
			getCurrentPostId: () => 55,
			getCurrentPost: () => ( { meta: loaded } ),
			getEntityRecordEdits: () => ( { meta } ),
		} );
		watchEdits();
	};

	beforeEach( () => {
		( { onlyChangedMeta, watchEdits, select } = loadDateMetaSave() );

		// The organizer changes the guest limit, then an autosave loads the event's new capacity.
		holding( { capacity: 25, guests: 0 } );
		holding( { capacity: 40, guests: 0 }, { capacity: 25, guests: 3 } );
	} );

	it( "leaves out the event's older values", () => {
		expect( onlyChangedMeta( { id: 55, meta: { capacity: 25, guests: 3 } } ) ).toEqual( {
			id: 55,
			meta: { guests: 3 },
		} );
	} );

	it( 'sends a value set back after a save sent it', () => {
		onlyChangedMeta( { id: 55, meta: { capacity: 25, guests: 3 } } );
		holding( { capacity: 40, guests: 3 }, { capacity: 25, guests: 0 } );

		expect( onlyChangedMeta( { id: 55, meta: { capacity: 25, guests: 0 } } ) ).toEqual( {
			id: 55,
			meta: { guests: 0 },
		} );
	} );
} );

describe( 'occurrence content save', () => {
	let onlyEditedContent;
	let watchEdits;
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
					getCurrentPost: () => undefined,
				},
		);
	};

	beforeEach( () => {
		( { onlyEditedContent, watchEdits, select, dispatch, subscribe, addFilter } = loadDateMetaSave() );

		editEntityRecord.mockClear();
		dispatch.mockReturnValue( { editEntityRecord } );
	} );

	it( 'watches the entity store and registers the filter', () => {
		expect( subscribe ).toHaveBeenCalledWith( watchEdits, 'core' );
		expect( addFilter ).toHaveBeenCalledWith(
			'editor.preSavePost',
			'gatherpress/occurrence-content-save',
			onlyEditedContent,
		);
	} );

	it( 'drops content the organizer left alone, and its pending edit', () => {
		// Blocks changed on load without being an edit, as the old map block does.
		holding( 1, { blocks: [] } );
		watchEdits();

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
		watchEdits();

		expect( onlyEditedContent( { id: 2, content: 'serialized' } ) ).toEqual( { id: 2 } );
	} );

	it( 'keeps content changed in the block editor during a save for the next save', () => {
		holding( 8, { content: () => 'edited' } );
		watchEdits();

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
		watchEdits();

		const next = { id: 9, content: 'typed' };

		expect( onlyEditedContent( next ) ).toBe( next );
	} );

	it( 'keeps content changed in the block editor, on later saves too', () => {
		holding( 3, { content: () => 'own' } );
		watchEdits();

		// Saving writes the serialized content as a pending string.
		holding( 3, { content: 'own' } );
		watchEdits();

		const edits = { id: 3, content: 'own' };

		expect( onlyEditedContent( edits ) ).toBe( edits );
		expect( editEntityRecord ).not.toHaveBeenCalled();
	} );

	it( 'drops content once its change is undone', () => {
		holding( 11, { content: () => 'edited' } );
		watchEdits();

		// An undo leaves no pending content, only blocks.
		holding( 11, { blocks: [] } );
		watchEdits();

		expect( onlyEditedContent( { id: 11, title: 'T', content: 'loaded' } ) ).toEqual( { id: 11, title: 'T' } );
	} );

	describe( 'with empty paragraphs at the end', () => {
		const text = ( value ) => `<!-- wp:paragraph -->\n<p>${ value }</p>\n<!-- /wp:paragraph -->`;
		const own = text( 'Own.' );

		/**
		 * Have the editor hold occurrence 20, with its content as loaded, and note its edits.
		 *
		 * @since TBD
		 *
		 * @param {string|undefined} loaded  The content as loaded.
		 * @param {string}           content The pending content, if any.
		 *
		 * @return {void}
		 */
		const editingContent = ( loaded, content ) => {
			const edits = content ? { content: () => content, blocks: [] } : {};

			select.mockReturnValue( {
				getCurrentPostType: () => 'gatherpress_override',
				getCurrentPostId: () => 20,
				getCurrentPost: () => ( { content: loaded } ),
				getEntityRecordEdits: () => edits,
			} );
			watchEdits();

			// As a save does before its filters run.
			if ( content ) {
				edits.content = content;
			}
		};
		const sends = ( content ) => 'content' in onlyEditedContent( { id: 20, content } );

		it( 'drops content that only adds them', () => {
			const clicked = `${ text( 'Event.' ) }\n\n${ text( '' ) }\n\n${ text( '' ) }`;

			editingContent( text( 'Event.' ) );
			editingContent( text( 'Event.' ), clicked );
			expect( sends( clicked ) ).toBe( false );

			// The event changed, and an autosave loaded its new content.
			editingContent( text( 'Newer.' ), clicked );
			expect( sends( clicked ) ).toBe( false );
		} );

		it( 'keeps any other change', () => {
			for ( const content of [
				`${ text( 'Event.' ) }\n\n${ text( 'More.' ) }`,
				`${ text( '' ) }\n\n${ text( 'Event.' ) }`,
				`${ text( 'Event.' ) }\n\n<!-- wp:paragraph {"className":"gap"} -->\n<p class="gap"></p>\n<!-- /wp:paragraph -->`,
			] ) {
				editingContent( text( 'Event.' ), content );
				expect( sends( content ) ).toBe( true );
			}
		} );

		it( 'keeps the first content once a save sent other content', () => {
			editingContent( text( 'Event.' ) );
			editingContent( text( 'Event.' ), own );
			expect( sends( own ) ).toBe( true );

			editingContent( own, text( 'Event.' ) );
			expect( sends( text( 'Event.' ) ) ).toBe( true );
		} );
	} );

	it( 'keeps content undone past a save that sent it', () => {
		holding( 12, { content: () => 'own' } );
		watchEdits();
		onlyEditedContent( { id: 12, content: 'own' } );

		// The save cleared the pending edit, then an undo set the older content.
		holding( 12, {} );
		watchEdits();
		holding( 12, { content: 'loaded', blocks: [] } );
		watchEdits();

		const edits = { id: 12, content: 'loaded' };

		expect( onlyEditedContent( edits ) ).toBe( edits );
	} );

	it( 'keeps content typed in the code editor', () => {
		holding( 4, { content: 'typed' } );
		watchEdits();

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
		watchEdits();

		const event = { id: 6, content: 'c' };

		expect( onlyEditedContent( event ) ).toBe( event );

		holding( 7, undefined );
		watchEdits();

		const title = { id: 7, title: 'T' };

		expect( onlyEditedContent( title ) ).toBe( title );
		expect( onlyEditedContent( undefined ) ).toBeUndefined();
		expect( onlyEditedContent( { id: 7, content: 'unchanged' } ) ).toEqual( { id: 7 } );
		expect( onlyEditedContent( { content: 'unchanged' } ) ).toEqual( {} );

		select.mockReturnValue( undefined );
		watchEdits();
		expect( onlyEditedContent( event ) ).toBe( event );
	} );
} );

describe( 'occurrence autosave request', () => {
	const path = '/wp/v2/gatherpress_override/5/autosaves';
	const next = jest.fn( ( options ) => options );
	let noteAutosavedFields;
	let onlyChangedFields;
	let select;
	let addFilter;
	let apiFetch;

	/**
	 * Have the editor save a post.
	 *
	 * @since TBD
	 *
	 * @param {boolean} isAutosave Whether it autosaves.
	 * @param {string}  postType   The post's type.
	 *
	 * @return {void}
	 */
	const saving = ( isAutosave, postType = 'gatherpress_override' ) => {
		select.mockReturnValue( { getCurrentPostType: () => postType, isAutosavingPost: () => isAutosave } );
	};

	beforeEach( () => {
		( { noteAutosavedFields, onlyChangedFields, select, addFilter, apiFetch } = loadDateMetaSave() );
	} );

	it( 'registers the filter after the others, and the middleware', () => {
		expect( addFilter ).toHaveBeenCalledWith(
			'editor.preSavePost',
			'gatherpress/occurrence-autosave-fields',
			noteAutosavedFields,
			11,
		);
		expect( apiFetch.use ).toHaveBeenCalledWith( onlyChangedFields );
	} );

	it( 'sends only the changed fields, and whatever else core adds', () => {
		const edits = { id: 5, title: 'T' };

		saving( true );
		expect( noteAutosavedFields( edits ) ).toBe( edits );

		const data = { title: 'T', excerpt: 'e', content: 'c', meta: {}, crdt_snapshot: 's' };

		expect( onlyChangedFields( { path, method: 'POST', data }, next ) ).toEqual( {
			path,
			method: 'POST',
			data: { title: 'T', crdt_snapshot: 's' },
		} );

		// Noted for one request only.
		const later = { path, data };

		expect( onlyChangedFields( later, next ) ).toBe( later );
	} );

	it( 'leaves other requests as they are', () => {
		const autosave = { path, data: { content: 'c' } };

		saving( false );
		noteAutosavedFields( { id: 5 } );
		expect( onlyChangedFields( autosave, next ) ).toBe( autosave );

		saving( true, 'gatherpress_event' );
		noteAutosavedFields( { id: 5 } );
		expect( onlyChangedFields( autosave, next ) ).toBe( autosave );

		select.mockReturnValue( undefined );
		noteAutosavedFields( { id: 5 } );
		expect( onlyChangedFields( autosave, next ) ).toBe( autosave );

		saving( true );
		noteAutosavedFields( { id: 5 } );

		for ( const options of [
			{ url: 'https://example.org' },
			{ path: '/wp/v2/gatherpress_override/5', data: { content: 'c' } },
			{ path: '/wp/v2/gatherpress_events/5/autosaves', data: { content: 'c' } },
			{ path },
		] ) {
			expect( onlyChangedFields( options, next ) ).toBe( options );
		}
	} );
} );
