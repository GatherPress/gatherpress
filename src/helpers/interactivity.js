/**
 * WordPress dependencies
 */
import { store } from '@wordpress/interactivity';
import { speak } from '@wordpress/a11y';

const { state: gatherPressState } = store( 'gatherpress' );

/**
 * Surface an RSVP request failure to the user.
 *
 * Logs the underlying error for debugging and shows a brief alert so a failed
 * request doesn't leave the UI in a silent half-updated state. Mirrors the
 * server-error handling in the rsvp-form block (#1719).
 *
 * The message is not wrapped in `__()`: this helper runs in the Interactivity
 * API script-module graph (`wp-scripts build --experimental-modules`), which
 * does not support `@wordpress/i18n` as a module dependency yet. The translated
 * string is provided server-side via `wp_interactivity_state()` (see
 * `Assets::add_interactivity_state()`), with an English fallback for contexts
 * where the state is unavailable.
 *
 * @since 0.34.0
 *
 * @param {*}           error          The error to log for debugging, or null when the server answered.
 * @param {string|null} [message=null] Why the server refused the RSVP, already translated.
 *
 * @return {void}
 */
function notifyRsvpFailure( error, message = null ) {
	// eslint-disable-next-line no-console
	console.warn( 'RSVP API request failed:', error );
	// eslint-disable-next-line no-alert
	alert(
		message ??
		gatherPressState.i18n?.rsvpFailed ??
			'Sorry, there was an issue processing your RSVP. Please try again.',
	);
}

/**
 * Announce the result of a successful RSVP update to screen readers.
 *
 * The RSVP status swap, attendee count, and online-event-link reveal are all
 * silent DOM updates driven by watchers — without an announcement, assistive
 * technology gets no feedback that the RSVP was recorded (WCAG 4.1.3 Status
 * Messages). `speak()` uses the core-managed live region, which is immune to
 * the DOM re-insertion `renderRsvpBlock` performs on the block's own subtree.
 *
 * The message is assembled from the API response rather than the requested
 * status, so a server-side bump to the waiting list announces correctly.
 * Translated strings arrive via `wp_interactivity_state()` (the module graph
 * cannot import `@wordpress/i18n` — see `notifyRsvpFailure()` above); if the
 * state is unavailable, no announcement is made rather than announcing in the
 * wrong language. The attendee count picks a singular or plural template
 * client-side, mirroring the rsvp-count and guest-count-display blocks, and
 * the placeholder replace tolerates positional forms (`%1$d`) that
 * translations may use.
 *
 * For a repeating event the response names the occurrence saved, and the status
 * message names it too, since two occurrences of one event can share a page.
 *
 * The online-link sentence is only spoken when the link actually becomes
 * available with this update: the online-event-link block initializes
 * `onlineEventLink` in state to an empty string when it renders without a
 * visible link, so a previous value of `''` plus a link in the response is
 * the reveal transition. An undefined previous value means the block never
 * initialized (not present on this page), and a non-empty previous value
 * means the link was already visible (e.g. a guest-count update) — neither
 * should re-announce it.
 *
 * @since 0.35.0
 * @since TBD    Names the occurrence of a repeating event.
 *
 * @param {Object}           res                The successful RSVP API response.
 * @param {string|undefined} previousOnlineLink The `onlineEventLink` state value
 *                                              captured before this response was
 *                                              merged into state.
 *
 * @return {void}
 */
function announceRsvpSuccess( res, previousOnlineLink ) {
	const i18n = gatherPressState.i18n ?? {};
	const statusMessages = {
		attending: i18n.rsvpAttending,
		waiting_list: i18n.rsvpWaitingList,
		not_attending: i18n.rsvpNotAttending,
	};
	const datedMessages = {
		attending: i18n.rsvpAttendingOn,
		waiting_list: i18n.rsvpWaitingListOn,
		not_attending: i18n.rsvpNotAttendingOn,
	};
	const dated = res.occurrence_label && datedMessages[ res.status ];
	const parts = [
		dated
			? dated.replace( /%(?:\d+\$)?s/, () => res.occurrence_label )
			: statusMessages[ res.status ],
	];

	const count = res.responses?.attending?.count ?? 0;
	const countTemplate =
		1 === count ? i18n.attendeeCountSingular : i18n.attendeeCountPlural;

	if ( countTemplate ) {
		parts.push( countTemplate.replace( /%(?:\d+\$)?d/, String( count ) ) );
	}

	if (
		'' === previousOnlineLink &&
		res.online_link &&
		i18n.onlineLinkReady
	) {
		parts.push( i18n.onlineLinkReady );
	}

	const message = parts.filter( Boolean ).join( ' ' );

	if ( message ) {
		speak( message, 'polite' );
	}
}

/**
 * Initializes the post context within the application state.
 *
 * This function ensures that the given `postId` has an entry in the `state.posts` object.
 * If no entry exists, it creates one with default values for event responses,
 * the current user's RSVP status, and other RSVP-related details.
 *
 * @since 0.33.0
 *
 * @param {Object}        state  - The application state object to be updated.
 *                               Should contain a `posts` property.
 * @param {number|string} postId - The key of the post to initialize in the state, from `postKey()`.
 *
 * @return {void}
 *
 * @example
 * const appState = { posts: {} };
 * const postId = 123;
 *
 * initPostContext(appState, postId);
 *
 * console.log(appState.posts[postId]);
 * // Output:
 * // {
 * //   eventResponses: {
 * //     attending: 10,
 * //     waitingList: 2,
 * //     notAttending: 5,
 * //   },
 * //   currentUser: {
 * //     status: 'attending',
 * //     guests: 1,
 * //     anonymous: false,
 * //   },
 * //   rsvpSelection: 'attending',
 * // }
 */
export function initPostContext( state, postId ) {
	state.posts = state.posts ?? [];

	if ( postId && ! state.posts[ postId ] ) {
		state.posts[ postId ] = {
			eventResponses: {
				attending: 0,
				waitingList: 0,
				notAttending: 0,
			},
			currentUser: {
				status: 'no_status',
				guests: 0,
				anonymous: 0,
			},
			rsvpSelection: 'attending',
		};
	}
}

/**
 * Takes the RSVP data a block came with off its element, to start the state from.
 *
 * Blocks read it a moment after the page's buttons start working. When an RSVP is saved before then,
 * the data is older than the state, and using it would show the person as not having RSVPed.
 *
 * @since TBD
 *
 * @param {Object}        state    The application state object.
 * @param {number|string} stateKey The event's state key, from `postKey()`.
 * @param {HTMLElement}   element  The element with the data.
 * @param {string}        name     The data's name in the element's dataset.
 *
 * @return {Object|null} The data, or null without any or once an RSVP was saved.
 */
export function takeStartingData( state, stateKey, element, name ) {
	const data = element.dataset[ name ];

	delete element.dataset[ name ];

	return data && ! state.posts[ stateKey ].isSaved ? JSON.parse( data ) : null;
}

/**
 * The key an event's RSVP state is kept under: its post ID, with the occurrence for a repeating event.
 *
 * Several occurrences of one series can be on a page, such as in a Query Loop,
 * and each has its own RSVPs, counts and selection.
 *
 * @since TBD
 *
 * @param {Object|null}   [context]              The block's context.
 * @param {number|string} context.postId         The event's post ID.
 * @param {string}        [context.recurrenceId] The occurrence of a repeating event.
 *
 * @return {number|string} The key, or 0 without a post.
 */
export function postKey( context ) {
	const { postId = 0, recurrenceId } = context ?? {};

	return postId && recurrenceId ? `${ postId }:${ recurrenceId }` : postId || 0;
}

/**
 * Retrieves a WordPress REST API nonce, with caching to avoid duplicate requests.
 *
 * This function fetches a fresh nonce from the WordPress REST API endpoint and caches
 * it for subsequent requests. It prevents multiple simultaneous requests and handles
 * request failures gracefully. The nonce is required for authenticated AJAX requests
 * to WordPress REST API endpoints.
 *
 * @since 0.33.0
 *
 * @return {Promise<string|null>} A promise that resolves to the nonce string on success,
 *                                or null if the request fails.
 *
 * @example
 * const nonce = await getNonce();
 * if (nonce) {
 *     // Use the nonce in API requests
 *     fetch('/wp-json/api/endpoint', {
 *         headers: { 'X-WP-Nonce': nonce }
 *     });
 * }
 *
 * // Clear cached nonce if it expires
 * getNonce.clearCache();
 * const freshNonce = await getNonce();
 */
export const getNonce = ( () => {
	let cachedNonce = null;
	let noncePromise = null;

	const fetchNonce = async function() {
		if ( cachedNonce ) {
			return cachedNonce;
		}

		if ( noncePromise ) {
			return noncePromise;
		}

		noncePromise = fetch( gatherPressState.eventApiUrl + '/nonce', {
			method: 'POST',
			credentials: 'same-origin',
		} )
			.then( ( response ) => response.json() )
			.then( ( data ) => {
				cachedNonce = data.nonce;
				noncePromise = null;
				return data.nonce;
			} )
			.catch( () => {
				noncePromise = null;
				return null;
			} );

		return noncePromise;
	};

	// Expose clear function.
	fetchNonce.clearCache = () => {
		cachedNonce = null;
		noncePromise = null;
	};

	return fetchNonce;
} )();

/**
 * The page every RSVP save from this page carries.
 *
 * With the save order, it lets the server ignore an older save that reaches it
 * after a newer one, which can happen when the page is left (#2641). Saves from
 * another page or device carry another value, so the server does not compare them.
 *
 * @since TBD
 */
const RSVP_SAVE_PAGE = `${ Date.now() }-${ window.crypto
	.getRandomValues( new Uint32Array( 2 ) )
	.join( '-' ) }`;

/**
 * The order of the last RSVP save sent from this page.
 *
 * @since TBD
 */
let rsvpSaveOrder = 0;

/**
 * Sends an RSVP API request to update the RSVP status for a given post.
 *
 * This function sends a POST request to the RSVP API endpoint with the provided
 * RSVP details. If the API call is successful, it updates the provided state
 * object and executes an optional success callback. Without an RSVP (`no_status`)
 * there is nothing to save. If the nonce expires during the request, it
 * automatically retries once with a fresh nonce.
 *
 * @since 0.33.0
 * @since TBD    Sends the occurrence of a repeating event.
 * @since TBD    Saves the changes of someone on the waiting list.
 *
 * @param {number}      postId                 - The ID of the post for which the RSVP is being updated.
 * @param {Object}      args                   - An object containing the RSVP details.
 * @param {string}      args.status            - The RSVP status (`attending`, `not_attending`, etc.).
 * @param {number}      [args.guests=0]        - The number of additional guests.
 * @param {boolean}     [args.anonymous=false] - Whether the RSVP is anonymous.
 * @param {string}      [args.recurrenceId]    - The occurrence of a repeating event the RSVP is for.
 * @param {Object}      [state=null]           - A state object to update with the API response data.
 * @param {Function}    [onSuccess=null]       - A callback function to execute on a successful API response.
 *                                             Receives the API response as its argument.
 * @param {HTMLElement} [loadingElement=null]  - Optional element to show loading state on during the request.
 *
 * @return {Promise<void>} A promise that resolves when the request completes.
 *
 * @example
 * await sendRsvpApiRequest(
 *     123,
 *     { status: 'attending', guests: 2, anonymous: false },
 *     appState,
 *     (response) => {
 *         console.log('RSVP updated successfully:', response);
 *     },
 *     buttonElement
 * );
 */
export async function sendRsvpApiRequest(
	postId,
	args,
	state = null,
	onSuccess = null,
	loadingElement = null,
) {
	if ( 'no_status' === args.status ) {
		return;
	}

	// Asking to attend is how someone waits for a spot: the server puts them on
	// the waiting list while the event is full. It keeps the place and guests of
	// someone already on it, where a `waiting_list` save would drop the guests.
	const status = 'waiting_list' === args.status ? 'attending' : args.status;

	// Numbered when sent, so a guest count, status or anonymity change sent
	// later always wins on the server, whichever arrives first.
	rsvpSaveOrder += 1;

	const saveOrder = rsvpSaveOrder;

	// Add loading class to element if provided.
	if ( loadingElement ) {
		loadingElement.classList.add( 'gatherpress--is-loading' );
	}

	const makeRequest = async ( isRetry = false ) => {
		const nonce = await getNonce();
		if ( ! nonce ) {
			return;
		}

		const response = await fetch(
			gatherPressState.eventApiUrl + '/rsvp',
			{
				method: 'POST',
				// Lets a save started as the page is left finish (see the RSVP block's guest count).
				keepalive: true,
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce': nonce,
				},
				body: JSON.stringify( {
					post_id: postId,
					status,
					guests: args.guests,
					anonymous: args.anonymous,
					save_page: RSVP_SAVE_PAGE,
					save_order: saveOrder,
					// Left out of the body when the event isn't kept per occurrence.
					recurrence_id: args.recurrenceId,
				} ),
			},
		);

		// Check if nonce failed (403 Forbidden).
		if ( 403 === response.status && ! isRetry ) {
			// Clear cached nonce and retry once.
			getNonce.clearCache();
			return makeRequest( true );
		}

		return response.json();
	};

	try {
		const res = await makeRequest();

		// `makeRequest` resolves to undefined when the nonce can't be fetched,
		// and to a `{ success: false }` / error payload when the server (or a
		// proxy/WAF returning non-JSON) rejects the request. Guard against both
		// so a failed request surfaces an error instead of throwing on
		// `res.success` and leaving the button hidden (#1719).
		if ( res?.success ) {
			// Captured before the state merge below overwrites it: the
			// announcement only mentions the online link when it transitions
			// from initialized-but-empty to present (see announceRsvpSuccess).
			const stateKey = postKey( { postId, recurrenceId: args.recurrenceId } );
			const previousOnlineLink =
				state?.posts?.[ stateKey ]?.onlineEventLink;

			if ( state ) {
				state.posts[ stateKey ] = {
					...state.posts[ stateKey ],
					eventResponses: {
						attending: res.responses?.attending?.count ?? 0,
						waitingList: res.responses?.waiting_list?.count ?? 0,
						notAttending: res.responses?.not_attending?.count ?? 0,
					},
					currentUser: {
						status: res.status,
						guests: res.guests,
						anonymous: res.anonymous,
					},
					onlineEventLink: res.online_link || '',
					isSaved: true,
				};
			}

			announceRsvpSuccess( res, previousOnlineLink );

			if ( 'function' === typeof onSuccess ) {
				try {
					onSuccess( res );
				} catch ( error ) {
					// The RSVP request itself succeeded — a failure while
					// updating the UI afterward must not be reported to the
					// user as a failed request (#1719).
					// eslint-disable-next-line no-console
					console.warn(
						'RSVP post-success UI update failed:',
						error,
					);
				}
			}
		} else {
			const currentUser =
				state?.posts?.[ postKey( { postId, recurrenceId: args.recurrenceId } ) ]?.currentUser;

			// Someone with a saved RSVP is listed by name, so the checkbox goes back to that. Before a
			// first RSVP it stays checked, so publishing the name takes a choice of their own.
			if (
				'anonymous_not_allowed' === res?.code &&
				currentUser?.status &&
				'no_status' !== currentUser.status
			) {
				currentUser.anonymous = 0;
			}

			notifyRsvpFailure( null, res?.message );
		}
	} catch ( error ) {
		notifyRsvpFailure( error );
	} finally {
		// Always remove loading class when request completes.
		if ( loadingElement ) {
			loadingElement.classList.remove( 'gatherpress--is-loading' );
		}
	}
}

/**
 * Give a `role="button"` element the Space half of the button keyboard contract.
 *
 * The dropdown and RSVP-response-toggle triggers are anchors that announce
 * themselves as buttons (`role="button"` is set at render time). Anchors only
 * activate on Enter; the ARIA button pattern requires Space as well, and
 * without it Space performs the anchor default — scrolling the page. This
 * helper mirrors native button semantics by turning Space into a click on the
 * same element, so each trigger's existing click action runs unchanged.
 * Space always suppresses the scroll default — including key-repeat events
 * while the key is held — but only the initial (non-repeat) press clicks, so
 * holding Space neither scrolls nor rapid-toggles.
 *
 * Registered as `actions.activateOnSpace` by the view modules whose triggers
 * carry `data-wp-on--keydown="actions.activateOnSpace"` (attached server-side
 * in `Blocks\Dropdown::apply_dropdown_attributes()` and the
 * rsvp-response-toggle render template).
 *
 * @since 0.35.0
 *
 * @param {KeyboardEvent} event The keydown event.
 * @param {HTMLElement}   ref   The element carrying the directive.
 *
 * @return {void}
 */
export function activateOnSpace( event, ref ) {
	if ( ' ' === event.key ) {
		event.preventDefault();

		if ( ! event.repeat ) {
			ref.click();
		}
	}
}

/**
 * Manages focus trapping within a specified set of elements.
 *
 * This function ensures that keyboard navigation (using the `Tab` key) is
 * confined to the provided focusable elements. The caller removes the trap
 * with the returned cleanup function when its element closes. The trap does
 * not remove itself on `Escape`: with nested modals, `Escape` closes only the
 * top-most one, and the modal under it must keep its trap.
 *
 * @since 0.33.0
 * @since 0.36.0 No longer removes itself on `Escape`.
 *
 * @param {HTMLElement[]} focusableElements - An array of focusable elements.
 *                                          These elements will be used to define
 *                                          the boundaries of the focus trap.
 *
 * @return {Function} A cleanup function that removes the event listeners
 *                    and disables the focus trap.
 *
 * @example
 * const focusableElements = document.querySelectorAll('a, button, input');
 * const cleanup = manageFocusTrap(focusableElements);
 *
 * // Call the cleanup function when focus trapping is no longer needed.
 * cleanup();
 */
export function manageFocusTrap( focusableElements ) {
	if ( ! focusableElements || 0 === focusableElements.length ) {
		return () => {}; // Return an empty cleanup function if no elements.
	}

	const isElementVisible = ( element ) => {
		return (
			null !== element.offsetParent && // Excludes elements with `display: none`.
			'hidden' !== window.getComputedStyle( element ).visibility && // Excludes elements with `visibility: hidden`.
			'0' !== window.getComputedStyle( element ).opacity // Excludes fully transparent elements.
		);
	};

	// Filter out hidden elements.
	const visibleFocusableElements = focusableElements.filter( isElementVisible );

	if ( 0 === visibleFocusableElements.length ) {
		return () => {}; // No visible elements, no trap needed.
	}

	const firstFocusableElement = visibleFocusableElements[ 0 ];
	const lastFocusableElement = visibleFocusableElements.at( -1 );

	const handleFocusTrap = ( e ) => {
		if ( 'Tab' === e.key ) {
			if (
				e.shiftKey && // Shift + Tab.
				firstFocusableElement.ownerDocument.activeElement === firstFocusableElement
			) {
				e.preventDefault();
				lastFocusableElement.focus();
			} else if (
				! e.shiftKey && // Tab.
				lastFocusableElement.ownerDocument.activeElement === lastFocusableElement
			) {
				e.preventDefault();
				firstFocusableElement.focus();
			}
		}
	};

	const cleanup = () => {
		document.removeEventListener( 'keydown', handleFocusTrap );
	};

	// Attach the event listener for focus trap.
	document.addEventListener( 'keydown', handleFocusTrap );

	// Return a cleanup function for the caller.
	return cleanup;
}

/**
 * Selectors with close handlers attached, and how many handlers use each.
 *
 * Escape handling looks across all of them, so a dropdown open inside a modal
 * closes before the modal does.
 *
 * @since 0.36.0
 *
 * @type {Map<string, number>}
 */
const activeCloseSelectors = new Map();

/**
 * Finds the open element that `Escape` should close.
 *
 * That is the innermost open element: the last one in document order that
 * holds no other open element. For nested modals, it is the top-most modal.
 *
 * @since 0.36.0
 *
 * @return {HTMLElement|null} The element to close, or null when none is open.
 */
function getTopMostOpenElement() {
	const selector = Array.from( activeCloseSelectors.keys() )
		.map( ( key ) => `${ key }.gatherpress--is-visible` )
		.join( ',' );
	const openElements = Array.from( document.querySelectorAll( selector ) );
	const innermost = openElements.filter(
		( element ) =>
			! openElements.some(
				( other ) => other !== element && element.contains( other ),
			),
	);

	return innermost.at( -1 ) ?? null;
}

/**
 * Generalized function to handle close events for modals and dropdowns.
 *
 * `Escape` closes only the top-most open element, even when several close
 * handlers are listening: with nested modals, one press closes the inner
 * modal and leaves the outer one open.
 *
 * @since 0.32.0
 * @since 0.36.0 `Escape` closes only the top-most open element.
 * @since 0.37.0 `Escape` is cancelled once handled, so a modal `<dialog>` around the element stays open.
 *
 * @param {string}   elementSelector - Selector for the parent element (modal or dropdown).
 * @param {string}   contentSelector - Selector for the inner content element.
 * @param {Function} onClose         - Callback to execute when the element is closed.
 *
 * @return {Function} A cleanup function that removes the event listeners.
 */
export function setupCloseHandlers( elementSelector, contentSelector, onClose ) {
	const handleClose = ( element ) => {
		// Remove the visible class.
		element.classList.remove( 'gatherpress--is-visible' );

		// Execute the custom close callback.
		if ( 'function' === typeof onClose ) {
			onClose( element );
		}
	};

	const handleEscapeKey = ( event ) => {
		// Every open element registers a listener; the first one that owns
		// the top-most element handles the key, and the rest stand down.
		if ( 'Escape' !== event.key || event.gatherpressEscapeHandled ) {
			return;
		}

		const topMost = getTopMostOpenElement();

		if ( ! topMost || ! topMost.matches( elementSelector ) ) {
			return;
		}

		event.gatherpressEscapeHandled = true;
		// The key closed this element, so a modal <dialog> around it stays open.
		event.preventDefault();
		handleClose( topMost );
	};

	const handleOutsideClick = ( event ) => {
		const openElements = document.querySelectorAll(
			`${ elementSelector }.gatherpress--is-visible`,
		);
		openElements.forEach( ( element ) => {
			if ( contentSelector ) {
				const content = element.querySelector( contentSelector );
				if (
					element.contains( event.target ) &&
					! content.contains( event.target )
				) {
					handleClose( element );
				}
			} else {
				const parentContainer = element.parentElement;
				if ( ! parentContainer.contains( event.target ) ) {
					handleClose( element );
				}
			}
		} );
	};

	// Attach event listeners.
	document.addEventListener( 'keydown', handleEscapeKey );
	document.addEventListener( 'click', handleOutsideClick );
	activeCloseSelectors.set(
		elementSelector,
		( activeCloseSelectors.get( elementSelector ) ?? 0 ) + 1,
	);

	let cleanedUp = false;

	// Return a cleanup function to remove event listeners if needed.
	return () => {
		// Callers may clean up twice (on close and before re-opening), so
		// release the selector only once.
		if ( cleanedUp ) {
			return;
		}

		cleanedUp = true;
		document.removeEventListener( 'keydown', handleEscapeKey );
		document.removeEventListener( 'click', handleOutsideClick );

		const count = activeCloseSelectors.get( elementSelector ) - 1;

		if ( 0 < count ) {
			activeCloseSelectors.set( elementSelector, count );
		} else {
			activeCloseSelectors.delete( elementSelector );
		}
	};
}
