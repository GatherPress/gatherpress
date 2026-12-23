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
import RowDate from './row-date';

/**
 * The date each repeating event's row shows, by post ID, to keep it when Quick Edit renders the row again.
 *
 * @since TBD
 * @type {Map<number, {value: string, label: string}>}
 */
const shownDates = new Map();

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
 * Replace a row's cells with those of the same row rendered for another date.
 *
 * The checkbox stays, so a bulk selection does, and so does the date's cell,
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
 * Show one of an event's dates in its row.
 *
 * @since TBD
 *
 * @param {number}   postId    The event's post ID.
 * @param {Object}   date      The date, as `{ value, label }`.
 * @param {Function} isCurrent Whether the date is still the one last picked.
 *
 * @return {Promise<void>} Resolves once shown, and rejects if the row can't be read.
 */
async function showDate( postId, date, isCurrent ) {
	const findRow = () => document.getElementById( `post-${ postId }` );

	findRow()?.setAttribute( 'aria-busy', 'true' );

	try {
		const response = await apiFetch( {
			path: addQueryArgs( '/gatherpress/v1/event/row', {
				post_id: postId,
				recurrence_id: date.value,
			} ),
		} );
		// Found again, since Quick Edit may have replaced it meanwhile.
		const row = findRow();

		if ( row && isCurrent() ) {
			replaceCells( row, response.row );
			shownDates.set( postId, date );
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
function mountDates() {
	document
		.querySelectorAll( '.gatherpress-row-date:not([data-mounted])' )
		.forEach( ( node ) => {
			const postId = parseInt( node.dataset.postId, 10 );
			const initial = {
				value: node.dataset.recurrenceId,
				label: node.textContent,
			};
			const picked = shownDates.get( postId );
			const root = createRoot( node );

			node.dataset.mounted = 'true';
			roots.get( postId )?.unmount();
			roots.set( postId, root );
			root.render(
				<RowDate
					postId={ postId }
					title={ node.dataset.title }
					initial={ initial }
					restore={ picked && picked.value !== initial.value ? picked : null }
					onShow={ ( date, isCurrent ) => showDate( postId, date, isCurrent ) }
				/>,
			);

			if ( ! picked ) {
				shownDates.set( postId, initial );
			}
		} );
}

domReady( () => {
	const list = document.getElementById( 'the-list' );

	if ( ! list ) {
		return;
	}

	mountDates();

	// Quick Edit replaces a saved event's row.
	new window.MutationObserver( mountDates ).observe( list, { childList: true } );
} );
