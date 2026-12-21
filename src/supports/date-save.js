/**
 * WordPress dependencies
 */
import { dispatch, select, subscribe } from '@wordpress/data';
import { addFilter } from '@wordpress/hooks';

/**
 * Internal dependencies
 */
import { DATE_POST_TYPE } from '../helpers/event';

// Dates whose content the organizer changed since the editor opened.
const editedDates = new Set();

/**
 * A date's save edits with only the meta the organizer changed.
 *
 * The editor sends a post's whole meta, and a date's starts from its event's
 * values. A value left as loaded isn't sent, so a date that follows its event
 * keeps following it even if the event changed while the date was open.
 *
 * @since TBD
 *
 * @param {Object} edits The edits to save.
 *
 * @return {Object} The edits, without the unchanged meta of a date.
 */
export function onlyChangedMeta( edits ) {
	const editor = select( 'core/editor' );

	if ( DATE_POST_TYPE !== editor?.getCurrentPostType() || ! edits?.meta ) {
		return edits;
	}

	const loaded = editor.getCurrentPost()?.meta ?? {};
	const meta = Object.fromEntries(
		Object.entries( edits.meta ).filter(
			( [ key, value ] ) => JSON.stringify( value ) !== JSON.stringify( loaded[ key ] ),
		),
	);
	const { meta: _all, ...rest } = edits;

	return Object.keys( meta ).length ? { ...rest, meta } : rest;
}

addFilter( 'editor.preSavePost', 'gatherpress/date-meta-save', onlyChangedMeta );

/**
 * Note when the organizer changes a date's content.
 *
 * The block editor stores a change of theirs as a function that serializes the
 * blocks, and the code editor as a string without blocks. Blocks that change
 * themselves on load set only the blocks. Saving writes the content as a string
 * before the save starts, but that write is dropped unless the content already
 * changed.
 *
 * @since TBD
 *
 * @return {void}
 */
export function watchContentEdits() {
	const editor = select( 'core/editor' );

	if ( DATE_POST_TYPE !== editor?.getCurrentPostType() ) {
		return;
	}

	const id = editor.getCurrentPostId();
	const edits = select( 'core' ).getEntityRecordEdits( 'postType', DATE_POST_TYPE, id );

	if (
		'function' === typeof edits?.content ||
		( 'string' === typeof edits?.content && undefined === edits.blocks )
	) {
		editedDates.add( id );
	}
}

/**
 * A date's save edits without content the organizer didn't change.
 *
 * The editor sends the whole content on every save, and a block can change
 * itself on load, so it may no longer match the event's. Leaving it out keeps
 * the date following its event. An autosave leaves it out too: a draft date's
 * autosave updates the date itself, and core sends the stored content in its
 * place, which the server saves empty while it matches the event's. Content
 * that changes after the save started stays pending for the next save.
 *
 * @since TBD
 *
 * @param {Object} edits The edits to save.
 *
 * @return {Object} The edits, without the unchanged content of a date.
 */
export function onlyEditedContent( edits ) {
	const editor = select( 'core/editor' );

	if ( DATE_POST_TYPE !== editor?.getCurrentPostType() || undefined === edits?.content ) {
		return edits;
	}

	const id = edits.id ?? editor.getCurrentPostId();

	if ( editedDates.has( id ) ) {
		return edits;
	}

	const pending = select( 'core' ).getEntityRecordEdits( 'postType', DATE_POST_TYPE, id )?.content;
	const { content: _content, ...rest } = edits;

	if ( undefined !== pending && pending !== edits.content ) {
		// Content changed since the save started, so this save's copy predates it.
		// Send none, and leave the change pending for the next save.
		editedDates.add( id );

		return rest;
	}

	// Saving set the content as a pending edit, which would leave the date unsaved.
	dispatch( 'core' ).editEntityRecord(
		'postType',
		DATE_POST_TYPE,
		id,
		{ content: undefined },
		{ undoIgnore: true },
	);

	return rest;
}

subscribe( watchContentEdits, 'core' );
addFilter( 'editor.preSavePost', 'gatherpress/date-content-save', onlyEditedContent );
