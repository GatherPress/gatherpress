/**
 * WordPress dependencies
 */
import {
	store,
	getElement,
	getContext,
	withSyncEvent,
} from '@wordpress/interactivity';

/**
 * Internal dependencies
 */
import {
	getNonce,
	initPostContext,
	sendRsvpApiRequest,
	postKey,
	takeStartingData,
} from '../../helpers/interactivity';

/**
 * How long the guest count waits after its last change before it is saved, in milliseconds.
 *
 * @since 0.37.0
 */
const GUEST_COUNT_SAVE_DELAY = 500;

/**
 * Guest count saves that wait for the delay to end, by post ID.
 *
 * Each value holds the delay's `timer` and a `save( restoreFocus )` function.
 *
 * @since 0.37.0
 */
const pendingGuestCounts = {};

/**
 * State keys, from `postKey()`, whose guest count save is on its way to the server.
 *
 * @since 0.37.0
 */
const guestCountsInFlight = new Set();

/**
 * Stops a guest count save that waits for the delay, without saving.
 *
 * @since 0.37.0
 *
 * @param {number|string} key The event's state key, from `postKey()`.
 *
 * @return {Object|undefined} The stopped save, if there was one.
 */
function cancelGuestCount( key ) {
	const pending = pendingGuestCounts[ key ];

	if ( pending ) {
		clearTimeout( pending.timer );
		delete pendingGuestCounts[ key ];
	}

	return pending;
}

/**
 * Saves a guest count that waits for the delay, if there is one.
 *
 * Runs when the delay ends and when the field loses focus, so a change
 * made just before is not lost. Only the save at the end of the delay puts
 * focus back on the field; after a blur, focus has moved on.
 *
 * One save goes to the server at a time. While one is on its way, the
 * newer count waits for it and goes next, so a slow earlier request cannot
 * reach the server last and overwrite the newer count.
 *
 * @since 0.37.0
 *
 * @param {number|string} key                  The event's state key, from `postKey()`.
 * @param {boolean}       [restoreFocus=false] Whether to focus the field again after the save.
 *
 * @return {void}
 */
function flushGuestCount( key, restoreFocus = false ) {
	const pending = pendingGuestCounts[ key ];

	if ( ! pending ) {
		return;
	}

	if ( guestCountsInFlight.has( String( key ) ) ) {
		clearTimeout( pending.timer );
		pending.next = { restoreFocus };
		return;
	}

	cancelGuestCount( key );
	guestCountsInFlight.add( String( key ) );

	pending.save( restoreFocus ).finally( () => {
		guestCountsInFlight.delete( String( key ) );

		const next = pendingGuestCounts[ key ]?.next;

		if ( next ) {
			flushGuestCount( key, next.restoreFocus );
		}
	} );
}

// The page is going away, so a waiting count goes at once, even while an
// earlier save is on its way. It outlives the page, because the RSVP
// request is sent with `keepalive`.
window.addEventListener( 'pagehide', () => {
	Object.keys( pendingGuestCounts ).forEach( ( key ) =>
		cancelGuestCount( key ).save( false ),
	);
} );

/**
 * Runs a callback once an RSVP status container is shown.
 *
 * The `renderRsvpBlock` watch shows the container of the new status some
 * time after the RSVP request resolves, not at a fixed delay. Focus moved
 * before then lands on a hidden element, and the browser drops it to the
 * page body (#2428). Checks once per animation frame, and stops waiting
 * after 60 frames (about a second at 60 Hz), so the modal still closes when
 * the container never shows. Animation frames pause in a background tab,
 * so there the callback waits until the tab is visible again.
 *
 * @since 0.36.1
 *
 * @param {HTMLElement|null} container    The status container to wait for.
 * @param {Function}         callback     Receives true when the container is
 *                                        shown, false when waiting stopped.
 * @param {number}           [framesLeft] Animation frames left to wait.
 *
 * @return {void}
 */
function whenStatusShown( container, callback, framesLeft = 60 ) {
	if ( container && ! container.closest( '.gatherpress--is-hidden' ) ) {
		callback( true );
		return;
	}

	if ( ! container || 0 >= framesLeft ) {
		callback( false );
		return;
	}

	window.requestAnimationFrame( () =>
		whenStatusShown( container, callback, framesLeft - 1 ),
	);
}

/**
 * Gets the block's message saying when RSVPs open or closed, when they aren't open.
 *
 * The server adds it for someone who already has a place. Without the place
 * they can't RSVP, so it takes over from the statuses that offer to.
 *
 * @since TBD
 *
 * @param {HTMLElement|null|undefined} block  The RSVP block.
 * @param {string}                     status The person's status.
 *
 * @return {HTMLElement|null} The message's container, or null when the block shows the status itself.
 */
function getHeldBackContainer( block, status ) {
	return [ 'not_attending', 'no_status' ].includes( status )
		? block?.querySelector( '[data-cancel-warning]' ) ?? null
		: null;
}

/**
 * Starts the state from the RSVP the page came with, unless it already has.
 *
 * The block does this a moment after its buttons start working, so whatever changes an RSVP does it first.
 * Otherwise someone quick would send the defaults, and lose their guests and anonymous choice.
 *
 * @since TBD
 *
 * @param {HTMLElement}   element  The RSVP block, or an element in it.
 * @param {number|string} stateKey The event's state key, from `postKey()`.
 *
 * @return {void}
 */
function startFromPage( element, stateKey ) {
	const block = element.closest( '.wp-block-gatherpress-rsvp' );

	initPostContext( state, stateKey );

	const userDetails = block && takeStartingData( state, stateKey, block, 'userDetails' );

	if ( userDetails ) {
		state.posts[ stateKey ].currentUser = {
			status: userDetails.status || 'no_status',
			guests: userDetails.guests || 0,
			anonymous: userDetails.anonymous || 0,
		};
	}
}

const { state, actions } = store( 'gatherpress', {
	actions: {
		updateGuestCount() {
			const element = getElement();
			const context = getContext();
			const postId = context.postId || 0;
			const stateKey = postKey( context );

			startFromPage( element.ref, stateKey );

			const guests = parseInt( element.ref.value, 10 );

			state.posts[ stateKey ].currentUser.guests = guests;

			// Find the closest trigger element for loading state.
			const triggerElement = element.ref.closest( '.gatherpress-rsvp--trigger-update' );

			// Each arrow key step is a change. Only the last value is saved and
			// announced, once the changes stop for the delay.
			cancelGuestCount( stateKey );
			pendingGuestCounts[ stateKey ] = {
				// Kept here because a response to an older save replaces the count in state.
				guests,
				timer: setTimeout(
					() => flushGuestCount( stateKey, true ),
					GUEST_COUNT_SAVE_DELAY,
				),
				save: ( restoreFocus ) =>
					sendRsvpApiRequest(
						postId,
						{ ...state.posts[ stateKey ].currentUser, guests, recurrenceId: context.recurrenceId },
						state,
						restoreFocus
							? () => {
								// Use a short timeout to restore focus after data-wp-watch updates the DOM.
								// Only when focus was dropped: the person may have moved on while the save was on its way.
								setTimeout( () => {
									const { activeElement, body } = element.ref.ownerDocument;

									if ( body === activeElement ) {
										element.ref.focus();
									}
								}, 10 );
							}
							: null,
						triggerElement,
					),
			};
		},
		prepareGuestCount() {
			// Fetch the nonce when the field gets focus, so a save when the
			// page is left soon after a change need not wait for it.
			getNonce();
		},
		saveGuestCount() {
			const context = getContext();

			flushGuestCount( postKey( context ) );
		},
		updateAnonymous() {
			const element = getElement();
			const context = getContext();
			const postId = context.postId || 0;
			const stateKey = postKey( context );

			startFromPage( element.ref, stateKey );

			const currentUser = state.posts[ stateKey ].currentUser;

			currentUser.anonymous = element.ref.checked ? 1 : 0;

			// Find the closest trigger element for loading state.
			const triggerElement = element.ref.closest( '.gatherpress-rsvp--trigger-update' );

			sendRsvpApiRequest( postId, { ...currentUser, recurrenceId: context.recurrenceId }, state, () => {
				// Use a short timeout to restore focus after data-wp-watch updates the DOM.
				setTimeout( () => {
					element.ref.focus();
				}, 10 );
			}, triggerElement );
		},
		// Synchronous, so preventDefault() stops the no-JavaScript form from submitting (#2039).
		updateRsvp: withSyncEvent( ( event = null ) => {
			if ( event ) {
				event.preventDefault();
			}

			const element = getElement();
			const context = getContext();
			const postId = context?.postId || 0;
			const stateKey = postKey( context );

			startFromPage( element.ref, stateKey );

			const setStatus = element.ref.dataset.setStatus ?? '';
			const currentUserStatus = state.posts[ stateKey ].currentUser.status;

			let status = 'not_attending';

			if ( event ) {
				if (
					[ 'attending', 'waiting_list', 'not_attending' ].includes(
						setStatus,
					)
				) {
					status = setStatus;
				} else if (
					[ 'not_attending', 'no_status' ].includes( currentUserStatus )
				) {
					status = 'attending';
				}
			} else {
				status = currentUserStatus;
			}

			// Someone who gives up their place while RSVPs aren't open can't take it back.
			const heldBack = getHeldBackContainer(
				element.ref.closest( '.wp-block-gatherpress-rsvp' ),
				status,
			);

			// eslint-disable-next-line no-alert
			if ( heldBack && ! window.confirm( heldBack.dataset.cancelWarning ) ) {
				return;
			}

			// This request sends the latest guest count too, so a waiting save is
			// not needed. A response to an older save may have put an older count
			// in state, so the count the person entered last goes back first.
			const pendingGuestCount = cancelGuestCount( stateKey );

			if ( pendingGuestCount ) {
				state.posts[ stateKey ].currentUser.guests = pendingGuestCount.guests;
			}

			const guests = state.posts[ stateKey ].currentUser.guests;
			const anonymous = state.posts[ stateKey ].currentUser.anonymous;

			// Find the closest trigger element for loading state.
			const triggerElement = element.ref.closest( '.gatherpress-rsvp--trigger-update' );

			sendRsvpApiRequest(
				postId,
				{
					status,
					guests,
					anonymous,
					recurrenceId: context.recurrenceId,
				},
				state,
				( response ) => {
					const parentWithRsvpStatus =
						element.ref.closest( '[data-rsvp-status]' );
					const rsvpContainer = parentWithRsvpStatus?.closest(
						'.wp-block-gatherpress-rsvp',
					);

					// Bail if the expected wrappers aren't in the DOM
					// (malformed/partial block markup) so we don't throw on a
					// null reference and abort the post-RSVP UI update (#1719).
					if ( ! parentWithRsvpStatus || ! rsvpContainer ) {
						return;
					}

					const rsvpStatus =
						parentWithRsvpStatus.dataset.rsvpStatus;

					// Follow the status the server returned, not the one
					// requested: Attend on a full event returns
					// `waiting_list` (#2428).
					const newStatus =
						response?.status ??
						state.posts[ stateKey ].currentUser.status;
					const heldBackContainer = getHeldBackContainer(
						rsvpContainer,
						newStatus,
					);
					const newStatusContainer =
						heldBackContainer ??
						rsvpContainer.querySelector(
							`[data-rsvp-status="${ newStatus }"]`,
						);

					// Move focus only once the new state is on screen. Focus
					// aimed at a hidden state is dropped to the page body.
					// When the block has no container for the new status,
					// renderRsvpBlock shows the no_status one instead (#1719),
					// so wait for that.
					const shownContainer =
						newStatusContainer ??
						rsvpContainer.querySelector(
							'[data-rsvp-status="no_status"]',
						);

					whenStatusShown( shownContainer, ( shown ) => {
						// Only a real container of the new status has a modal
						// to switch to; the no_status fallback never does.
						const nextModalButton =
							shown &&
							newStatusContainer &&
							[ 'not_attending', 'no_status' ].includes( rsvpStatus ) &&
							[ 'attending', 'waiting_list' ].includes( newStatus )
								? newStatusContainer.querySelector(
									'.gatherpress-rsvp--trigger-update',
								)
								: null;

						// Both modal actions come with the Modal Manager block, so a
						// page without one doesn't have them.
						if ( nextModalButton ) {
							actions.openModal?.( null, nextModalButton );
						}

						/**
						 * When switching to the new state's modal, close with
						 * findActiveSibling=false so focus stays on the newly
						 * opened modal manager. Otherwise fully close with
						 * findActiveSibling=true, so focus moves to the trigger
						 * of the visible state. That also covers a new state
						 * whose markup is missing (malformed or partial block
						 * content), where there is no modal to switch to (#1719).
						 */
						setTimeout( () => {
							actions.closeModal?.(
								null,
								element.ref,
								! nextModalButton,
							);

							// The message has no control to focus, so it takes focus itself.
							if ( heldBackContainer ) {
								heldBackContainer.tabIndex = -1;
								heldBackContainer.focus();
							}
						}, 10 );
					} );
				},
				triggerElement,
			);
		} ),
	},
	callbacks: {
		/**
		 * Moves focus to the confirmation shown after a magic link.
		 *
		 * The server renders the confirmation only in blocks showing the RSVP
		 * the page URL names, and only when that RSVP is attending or on the
		 * waiting list. Focus makes screen readers read it,
		 * as the RSVP Form does with its success message (#2392). When the
		 * event has several RSVP blocks on the page, only the first one that
		 * is visible gets focus, so the page does not scroll past it. The
		 * query argument then comes off the URL, so a reload or a shared
		 * link does not confirm again.
		 *
		 * @since TBD
		 *
		 * @return {void}
		 */
		focusRsvpConfirmation() {
			const { ref } = getElement();

			// While the page hydrates, renderRsvpBlock moves the status
			// container to the top of the block, and moving an element drops
			// its focus. Focus once that is done.
			window.requestAnimationFrame( () => {
				if ( ! ref.ownerDocument.activeElement?.matches( '.gatherpress-rsvp__confirmation' ) ) {
					ref.focus();
				}
			} );

			const url = new URL( window.location.href );

			url.searchParams.delete( 'gatherpress_rsvp_confirmed' );
			window.history.replaceState( window.history.state, '', url.toString() );
		},
		monitorAnonymousStatus() {
			const element = getElement();
			const context = getContext();
			const stateKey = postKey( context );

			initPostContext( state, stateKey );

			element.ref.checked = state.posts[ stateKey ].currentUser.anonymous;
			// Saved as it changes, so Enter must not submit the no-JavaScript form (#2039).
			element.ref.removeAttribute( 'form' );
		},
		setGuestCount() {
			const element = getElement();
			const context = getContext();
			const stateKey = postKey( context );

			initPostContext( state, stateKey );

			const guests = state.posts[ stateKey ].currentUser.guests;

			// While a newer count waits to be saved or is on its way, the
			// response to an older save must not put the older count back
			// in the field.
			if (
				! pendingGuestCounts[ stateKey ] &&
				! guestCountsInFlight.has( String( stateKey ) )
			) {
				element.ref.value = guests;

				// Once RSVPs close, guests given up can't be added back.
				if ( element.ref.dataset.closedGuestLimit ) {
					element.ref.max = Math.min( element.ref.dataset.closedGuestLimit, guests );
				}
			}
			// Saved as it changes, so Enter must not submit the no-JavaScript form (#2039).
			element.ref.removeAttribute( 'form' );
		},
		renderRsvpBlock() {
			const element = getElement();
			const context = getContext();
			const stateKey = postKey( context );

			startFromPage( element.ref, stateKey );

			const innerBlocks =
				element.ref.querySelectorAll( '[data-rsvp-status]' );
			const userStatus = state.posts[ stateKey ].currentUser.status;
			const currentStatus =
				getHeldBackContainer( element.ref, userStatus )?.dataset.rsvpStatus ?? userStatus;

			let matched = false;

			innerBlocks.forEach( ( innerBlock ) => {
				const parent = innerBlock.parentNode;
				if ( innerBlock.dataset.rsvpStatus === currentStatus ) {
					innerBlock.classList.remove( 'gatherpress--is-hidden' );
					// Guard against a spurious DOM remove+reinsert: when the block
					// is already firstChild, insertBefore(node, node) per the DOM
					// spec becomes insertBefore(node, node.nextSibling), which is
					// still a real mutation and restarts CSS animations on descendants.
					if ( parent.firstChild !== innerBlock ) {
						parent.insertBefore( innerBlock, parent.firstChild );
					}
					matched = true;
				} else {
					innerBlock.classList.add( 'gatherpress--is-hidden' );
					// A magic link's confirmation is about the status it was
					// shown with, so it must not come back if the person
					// changes the RSVP back to that status later.
					innerBlock
						.querySelector( '.gatherpress-rsvp__confirmation' )
						?.remove();
				}
			} );

			// Fallback: if the saved block is missing the inner block for the
			// current status (malformed or partial markup), the loop above
			// hides every state and leaves nothing on screen. Re-show the
			// no_status block so the RSVP button never fully disappears (#1719).
			if ( ! matched ) {
				const fallback = element.ref.querySelector(
					'[data-rsvp-status="no_status"]',
				);

				if ( fallback ) {
					fallback.classList.remove( 'gatherpress--is-hidden' );
					// Same firstChild guard as above: re-inserting an already
					// first node is still a DOM mutation and restarts CSS
					// animations on descendants (#1741).
					if ( fallback.parentNode.firstChild !== fallback ) {
						fallback.parentNode.insertBefore(
							fallback,
							fallback.parentNode.firstChild,
						);
					}
				}
			}
		},
		updateGuestCountDisplay() {
			const context = getContext();
			const stateKey = postKey( context );

			// Ensure the state is initialized.
			initPostContext( state, stateKey );

			// Retrieve the current guest count from the state.
			const guestCount = parseInt(
				state.posts[ stateKey ]?.currentUser?.guests || 0,
				10,
			);

			// Get the current element.
			const element = getElement();

			// Get the singular and plural labels from the data attributes.
			const singularLabel = element.ref.dataset.guestSingular;
			const pluralLabel = element.ref.dataset.guestPlural;

			// Determine the text to display based on the guest count.
			let text = '';

			if ( 0 < guestCount ) {
				text =
					1 === guestCount
						? singularLabel.replace( '%d', guestCount )
						: pluralLabel.replace( '%d', guestCount );
			}

			// Update the element's text content.
			element.ref.textContent = text;

			if ( 0 < guestCount ) {
				element.ref.classList.remove( 'gatherpress--is-hidden' );
			} else {
				element.ref.classList.add( 'gatherpress--is-hidden' );
			}
		},
	},
} );
