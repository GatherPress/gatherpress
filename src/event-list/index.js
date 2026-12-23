/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import domReady from '@wordpress/dom-ready';
import { createRoot } from '@wordpress/element';
import { addQueryArgs } from '@wordpress/url';

/**
 * Internal dependencies
 */
import RowOccurrence from './row-occurrence';

/**
 * The occurrence each repeating event's row shows, by post ID, to keep it when Quick Edit renders the row again.
 *
 * @since TBD
 * @type {Map<number, {value: string, label: string}>}
 */
const shownOccurrences = new Map();

/**
 * The React root of each row's field, by post ID.
 *
 * @since TBD
 * @type {Map<number, Object>}
 */
const roots = new Map();

/**
 * The class naming a cell's column, such as `column-rsvps`.
 *
 * @since TBD
 *
 * @param {HTMLElement} cell The cell.
 *
 * @return {string|undefined} The class, or undefined for a cell without one.
 */
const columnOf = ( cell ) =>
	Array.from( cell.classList ).find(
		( name ) => name.startsWith( 'column-' ) && 'column-primary' !== name,
	);

/**
 * Replace a row's cells with those of the same row rendered for another occurrence.
 *
 * The checkbox stays, so a bulk selection does, and so does the occurrence's cell,
 * which holds the field being used. A column hidden or shown in Screen
 * Options since the page loaded stays that way.
 *
 * @since TBD
 *
 * @param {HTMLElement} row  The row.
 * @param {string}      html The rendered row.
 *
 * @return {void}
 */
export function replaceCells( row, html ) {
	const template = document.createElement( 'template' );

	template.innerHTML = html;

	const fresh = Array.from( template.content.firstElementChild?.children ?? [] );

	Array.from( row.children ).forEach( ( cell ) => {
		const column = columnOf( cell );
		const replacement = fresh.find( ( candidate ) => column && column === columnOf( candidate ) );

		if ( ! replacement || 'column-datetime' === column ) {
			return;
		}

		replacement.classList.toggle( 'hidden', cell.classList.contains( 'hidden' ) );
		cell.replaceWith( replacement );
	} );
}

/**
 * Show one of an event's occurrences in its row.
 *
 * @since TBD
 *
 * @param {number}   postId     The event's post ID.
 * @param {Object}   occurrence The occurrence, as `{ value, label }`.
 * @param {Function} isCurrent  Whether the occurrence is still the one last picked.
 *
 * @return {Promise<void>} Resolves once shown, and rejects if the row can't be read.
 */
async function showOccurrence( postId, occurrence, isCurrent ) {
	const findRow = () => document.getElementById( `post-${ postId }` );

	findRow()?.setAttribute( 'aria-busy', 'true' );

	try {
		const response = await apiFetch( {
			path: addQueryArgs( '/gatherpress/v1/event/row', {
				post_id: postId,
				recurrence_id: occurrence.value,
			} ),
		} );
		// Found again, since Quick Edit may have replaced it meanwhile.
		const row = findRow();

		if ( row && isCurrent() ) {
			replaceCells( row, response.row );
			shownOccurrences.set( postId, occurrence );
		}
	} finally {
		if ( isCurrent() ) {
			findRow()?.removeAttribute( 'aria-busy' );
		}
	}
}

/**
 * Turn each repeating event's date that isn't a field yet into one.
 *
 * @since TBD
 *
 * @return {void}
 */
function mountOccurrences() {
	document
		.querySelectorAll( '.gatherpress-row-occurrence:not([data-mounted])' )
		.forEach( ( node ) => {
			const postId = parseInt( node.dataset.postId, 10 );
			const initial = {
				value: node.dataset.recurrenceId,
				label: node.textContent,
			};
			const picked = shownOccurrences.get( postId );
			const root = createRoot( node );

			node.dataset.mounted = 'true';
			roots.get( postId )?.unmount();
			roots.set( postId, root );
			root.render(
				<RowOccurrence
					postId={ postId }
					title={ node.dataset.title }
					initial={ initial }
					restore={ picked && picked.value !== initial.value ? picked : null }
					onShow={ ( occurrence, isCurrent ) => showOccurrence( postId, occurrence, isCurrent ) }
				/>,
			);

			if ( ! picked ) {
				shownOccurrences.set( postId, initial );
			}
		} );
}

domReady( () => {
	const list = document.getElementById( 'the-list' );

	if ( ! list ) {
		return;
	}

	mountOccurrences();

	// Quick Edit replaces a saved event's row.
	new window.MutationObserver( mountOccurrences ).observe( list, { childList: true } );
} );
