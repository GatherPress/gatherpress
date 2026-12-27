/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { dispatch, select, subscribe } from '@wordpress/data';
import { addFilter } from '@wordpress/hooks';

/**
 * Internal dependencies
 */
import { OVERRIDE_POST_TYPE } from '../helpers/event';

// Occurrences whose content the organizer changed, and hasn't undone, since the editor opened.
const editedOccurrences = new Set();

// Occurrences a save has sent content for. Undoing past that save is a change of its own.
const sentOccurrences = new Set();

// The content the blocks in the editor started from, by post ID. The event's may be newer.
const contentBefore = new Map();

// The meta each occurrence had before the organizer changed any, and the keys sent since, by post ID.
const metaBefore = new Map();

// The fields the organizer changed, as each occurrence's running autosave sends them, by post ID.
const autosavedFields = new Map();

// The fields core fills into an autosave from the stored post when they aren't changed.
const AUTOSAVE_FIELDS = [ 'title', 'excerpt', 'content', 'meta' ];

// The REST path of an occurrence's autosaves, with its post ID.
const AUTOSAVE_PATH = new RegExp( `/${ OVERRIDE_POST_TYPE }/(\\d+)/autosaves` );

// Empty paragraphs at the end of the content, as clicking below the last block adds them.
const EMPTY_END = /(?:\s*<!-- wp:paragraph -->\s*<p><\/p>\s*<!-- \/wp:paragraph -->)+$/;

/**
 * Whether two meta values are the same.
 *
 * @since TBD
 *
 * @param {*} a A value.
 * @param {*} b Another value.
 *
 * @return {boolean} Whether they are the same.
 */
const isSame = ( a, b ) => JSON.stringify( a ) === JSON.stringify( b );

/**
 * An occurrence's save edits with only the meta the organizer changed.
 *
 * The editor sends a post's whole meta, and an occurrence's starts from its event's
 * values. A value left as loaded isn't sent, so an occurrence that follows its event
 * keeps following it even if the event changed while the occurrence was open. A save
 * can load the event's newer values while the organizer's change is pending, so a
 * value is also left out when it is what it was before that change. One already
 * sent may be stored, so setting it back is sent.
 *
 * @since TBD
 *
 * @param {Object} edits The edits to save.
 *
 * @return {Object} The edits, without the unchanged meta of an occurrence.
 */
export function onlyChangedMeta( edits ) {
	const editor = select( 'core/editor' );

	if ( OVERRIDE_POST_TYPE !== editor?.getCurrentPostType() || ! edits?.meta ) {
		return edits;
	}

	const loaded = editor.getCurrentPost()?.meta ?? {};
	const before = metaBefore.get( edits.id );
	const meta = Object.fromEntries(
		Object.entries( edits.meta ).filter(
			( [ key, value ] ) =>
				! isSame( value, loaded[ key ] ) &&
				( ! before || before.sent.has( key ) || ! isSame( value, before.meta[ key ] ) ),
		),
	);
	const { meta: _all, ...rest } = edits;

	Object.keys( meta ).forEach( ( key ) => before?.sent.add( key ) );

	return Object.keys( meta ).length ? { ...rest, meta } : rest;
}

addFilter( 'editor.preSavePost', 'gatherpress/occurrence-meta-save', onlyChangedMeta );

/**
 * Note when the organizer changes an occurrence's content or meta, or undoes it.
 *
 * The block editor stores a content change of theirs as a function that serializes
 * the blocks, and the code editor as a string without blocks. Blocks that change
 * themselves on load set only the blocks. Saving writes the content as a string
 * before the save starts, but that write is dropped unless the content already
 * changed. Content back to what is stored, as after an undo, has no pending edit,
 * so the occurrence counts as unedited again, unless a save sent its content before.
 *
 * @since TBD
 *
 * @return {void}
 */
export function watchEdits() {
	const editor = select( 'core/editor' );

	if ( OVERRIDE_POST_TYPE !== editor?.getCurrentPostType() ) {
		return;
	}

	const id = editor.getCurrentPostId();
	const edits = select( 'core' ).getEntityRecordEdits( 'postType', OVERRIDE_POST_TYPE, id );

	if (
		'function' === typeof edits?.content ||
		( 'string' === typeof edits?.content && undefined === edits.blocks )
	) {
		editedOccurrences.add( id );
	} else if ( undefined === edits?.content && ! sentOccurrences.has( id ) ) {
		editedOccurrences.delete( id );
	}

	if ( undefined === edits?.content && ! edits?.blocks ) {
		contentBefore.set( id, editor.getCurrentPost()?.content );
	}

	if ( ! edits?.meta ) {
		metaBefore.set( id, { meta: editor.getCurrentPost()?.meta ?? {}, sent: new Set() } );
	}
}

/**
 * Whether content differs from what the editor loaded only by empty paragraphs at its end.
 *
 * Clicking below the last block adds one, ready to type in, which is easy to do
 * without meaning to change anything. Empty paragraphs elsewhere, or with
 * settings of their own, can be spacing the organizer wants, so they count.
 *
 * @since TBD
 *
 * @param {number} id      The occurrence's post ID.
 * @param {string} content The content to save.
 *
 * @return {boolean} Whether the content is otherwise as loaded.
 */
function isAsLoaded( id, content ) {
	const trim = ( value ) => value?.trimEnd().replace( EMPTY_END, '' );
	const loaded = [ select( 'core/editor' ).getCurrentPost()?.content ];

	// Once a save sent other content, going back to what was loaded first is a change.
	if ( ! sentOccurrences.has( id ) ) {
		loaded.push( contentBefore.get( id ) );
	}

	return loaded.some( ( value ) => undefined !== value && trim( value ) === trim( content ) );
}

/**
 * An occurrence's save edits without content the organizer didn't change.
 *
 * The editor sends the whole content on every save, and a block can change
 * itself on load, so it may no longer match the event's. Leaving it out keeps
 * the occurrence following its event. Empty paragraphs added at the end don't
 * count as a change, see `isAsLoaded()`. An autosave leaves it out too, and
 * `onlyChangedFields()` keeps core from filling it in again. Content that changes
 * after the save started stays pending for the next save.
 *
 * @since TBD
 *
 * @param {Object} edits The edits to save.
 *
 * @return {Object} The edits, without the unchanged content of an occurrence.
 */
export function onlyEditedContent( edits ) {
	const editor = select( 'core/editor' );

	if ( OVERRIDE_POST_TYPE !== editor?.getCurrentPostType() || undefined === edits?.content ) {
		return edits;
	}

	const id = edits.id ?? editor.getCurrentPostId();

	if ( editedOccurrences.has( id ) && ! isAsLoaded( id, edits.content ) ) {
		sentOccurrences.add( id );

		return edits;
	}

	editedOccurrences.delete( id );

	const pending = select( 'core' ).getEntityRecordEdits( 'postType', OVERRIDE_POST_TYPE, id )?.content;
	const { content: _content, ...rest } = edits;

	if ( undefined !== pending && pending !== edits.content ) {
		// Content changed since the save started, so this save's copy predates it.
		// Send none, and leave the change pending for the next save.
		editedOccurrences.add( id );

		return rest;
	}

	// Saving set the content as a pending edit, which would leave the occurrence unsaved.
	dispatch( 'core' ).editEntityRecord(
		'postType',
		OVERRIDE_POST_TYPE,
		id,
		{ content: undefined },
		{ undoIgnore: true },
	);

	return rest;
}

subscribe( watchEdits, 'core' );
addFilter( 'editor.preSavePost', 'gatherpress/occurrence-content-save', onlyEditedContent );

/**
 * Note which fields an occurrence's autosave has changes for, for `onlyChangedFields()`.
 *
 * @since TBD
 *
 * @param {Object} edits The edits to save.
 *
 * @return {Object} The edits, unchanged.
 */
export function noteAutosavedFields( edits ) {
	const editor = select( 'core/editor' );

	if ( OVERRIDE_POST_TYPE === editor?.getCurrentPostType() && editor.isAutosavingPost() ) {
		autosavedFields.set( edits.id, Object.keys( edits ) );
	}

	return edits;
}

// After the filters above, which run at 10, so it sees only the fields they leave in.
addFilter( 'editor.preSavePost', 'gatherpress/occurrence-autosave-fields', noteAutosavedFields, 11 );

/**
 * Send only the fields the organizer changed in an occurrence's autosave.
 *
 * Core fills the others in from the post as loaded, which are the event's values
 * where the occurrence sets none. If the event changed since, they no longer match
 * it, and a draft occurrence's autosave would store them as its own. They are left
 * out of the request rather than the edits, since core also hands the edits to
 * real-time collaboration, where a missing title reads as an empty one.
 *
 * @since TBD
 *
 * @param {Object}   options The request.
 * @param {Function} next    Passes the request on.
 *
 * @return {Promise<*>} The response.
 */
export function onlyChangedFields( options, next ) {
	const [ , id ] = AUTOSAVE_PATH.exec( options.path ?? '' ) ?? [];
	const changed = autosavedFields.get( Number( id ) );

	if ( ! changed || ! options.data ) {
		return next( options );
	}

	autosavedFields.delete( Number( id ) );

	const data = Object.fromEntries(
		Object.entries( options.data ).filter(
			( [ field ] ) => ! AUTOSAVE_FIELDS.includes( field ) || changed.includes( field ),
		),
	);

	return next( { ...options, data } );
}

apiFetch.use( onlyChangedFields );
