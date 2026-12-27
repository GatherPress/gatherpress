/**
 * Show the "Show all" link only when the list has more attendees than its limit.
 *
 * It counts the attendees listed, since the RSVP counts include guests, who aren't in the list. The
 * list starts with only its first attendees showing, so the link starts as "Show all" too.
 *
 * @since TBD
 *
 * @param {HTMLElement} rsvpResponseElement The RSVP Response block.
 *
 * @return {void}
 */
export function resetShowAll( rsvpResponseElement ) {
	const { limit, limitEnabled } = rsvpResponseElement.dataset;

	if ( '1' !== limitEnabled ) {
		return;
	}

	const attendees = rsvpResponseElement.querySelectorAll( '.gatherpress--rsvp-responses [data-id]' );

	rsvpResponseElement.querySelectorAll( '.wp-block-gatherpress-rsvp-response-toggle' ).forEach( ( toggle ) => {
		const link = toggle.querySelector( 'a[role="button"]' );

		toggle.classList.toggle( 'gatherpress--is-hidden', attendees.length <= getLimit( limit ) );
		link.setAttribute( 'aria-label', link.dataset.showAll );
		link.textContent = link.dataset.showAll;
	} );
}

/**
 * How many attendees a limited list starts with.
 *
 * @since TBD
 *
 * @param {string|undefined} limit The block's limit.
 *
 * @return {number} The limit, or the block's default without a valid one.
 */
export const getLimit = ( limit ) => parseInt( limit, 10 ) || 8;
