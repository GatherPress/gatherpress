/**
 * Whether the visitor chose to show every attendee of a limited list.
 *
 * @since TBD
 *
 * @param {HTMLElement} rsvpResponseElement The RSVP Response block.
 *
 * @return {boolean} True after "Show all", until "Show fewer".
 */
export function isShowingAll( rsvpResponseElement ) {
	const link = rsvpResponseElement.querySelector(
		'.wp-block-gatherpress-rsvp-response-toggle a[role="button"]',
	);

	return !! link && link.getAttribute( 'aria-label' ) === link.dataset.showFewer;
}

/**
 * Show every attendee of a limited list, or only the first ones.
 *
 * The "Show all" link shows only when the list has more attendees than its limit. That counts the
 * attendees listed, since the RSVP counts include guests, who aren't in the list.
 *
 * @since TBD
 *
 * @param {HTMLElement} rsvpResponseElement The RSVP Response block.
 * @param {boolean}     showAll             Whether to show every attendee.
 *
 * @return {void}
 */
export function setShowAll( rsvpResponseElement, showAll ) {
	const { limit, limitEnabled } = rsvpResponseElement.dataset;

	if ( '1' !== limitEnabled ) {
		return;
	}

	const attendees = rsvpResponseElement.querySelectorAll( '.gatherpress--rsvp-responses [data-id]' );
	const visible = getLimit( limit );
	const hasMore = attendees.length > visible;
	const isExpanded = showAll && hasMore;

	attendees.forEach( ( attendee, index ) =>
		attendee.classList.toggle( 'gatherpress--is-hidden', ! isExpanded && index >= visible ),
	);

	rsvpResponseElement.querySelectorAll( '.wp-block-gatherpress-rsvp-response-toggle' ).forEach( ( toggle ) => {
		const link = toggle.querySelector( 'a[role="button"]' );
		const label = isExpanded ? link.dataset.showFewer : link.dataset.showAll;

		toggle.classList.toggle( 'gatherpress--is-hidden', ! hasMore );
		link.setAttribute( 'aria-label', label );
		link.textContent = label;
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
const getLimit = ( limit ) => parseInt( limit, 10 ) || 8;
