/**
 * WordPress dependencies
 */
import { select } from '@wordpress/data';
import { addFilter } from '@wordpress/hooks';

/**
 * Internal dependencies
 */
import { DATE_POST_TYPE } from '../helpers/event';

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
