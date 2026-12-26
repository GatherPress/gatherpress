/**
 * WordPress dependencies
 */
import { store, getElement, withSyncEvent } from '@wordpress/interactivity';

/**
 * Internal dependencies
 */
import {
	activateOnSpace as activateOnSpaceHelper,
	setupCloseHandlers,
} from '../../helpers/interactivity';

/**
 * Query arg that opens a dropdown on page load, as `Dropdown::OPEN_QUERY_ARG`.
 *
 * @since TBD
 *
 * @type {string}
 */
const OPEN_QUERY_ARG = 'gatherpress_dropdown';

/**
 * Hides a panel shown by hover until the pointer leaves the dropdown.
 *
 * Content shown on hover must be dismissible without moving the pointer.
 *
 * @since 0.37.0
 *
 * @param {HTMLElement} wrapper The dropdown block.
 *
 * @return {void}
 */
function dismissHover( wrapper ) {
	if (
		wrapper.classList.contains( 'gatherpress--hover-dismissed' ) ||
		! wrapper.matches( ':hover' )
	) {
		return;
	}

	wrapper.classList.add( 'gatherpress--hover-dismissed' );
	wrapper.addEventListener(
		'mouseleave',
		() => wrapper.classList.remove( 'gatherpress--hover-dismissed' ),
		{ once: true },
	);
}

const { actions } = store( 'gatherpress', {
	actions: {
		preventDefault( event ) {
			if ( event ) {
				event.preventDefault();
			}
		},
		activateOnSpace( event ) {
			activateOnSpaceHelper( event, getElement().ref );
		},
		dismissHoverOnEscape( event ) {
			if ( 'Escape' !== event.key ) {
				return;
			}

			const trigger = getElement().ref;

			dismissHover( trigger.parentElement );

			if ( trigger.parentElement.classList.contains( 'gatherpress--hover-dismissed' ) ) {
				trigger.setAttribute( 'aria-expanded', 'false' );
			}
		},
		syncHoverExpanded( event ) {
			const wrapper = getElement().ref;
			const menu = wrapper.querySelector( '.wp-block-gatherpress-dropdown__menu' );
			const trigger = wrapper.querySelector( '.wp-block-gatherpress-dropdown__trigger' );

			if ( ! menu || ! trigger ) {
				return;
			}

			// The menu shows while hovered, unless it was just dismissed, and
			// stays open after the pointer leaves only when it was opened.
			const hovered =
				'mouseenter' === event.type &&
				! wrapper.classList.contains( 'gatherpress--hover-dismissed' );
			const open = hovered || menu.classList.contains( 'gatherpress--is-visible' );

			trigger.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
		},
		linkHandler( event ) {
			actions.preventDefault( event );

			const element = getElement();
			const dropdownParent = element.ref.closest(
				'.wp-block-gatherpress-dropdown',
			);

			// Bail unless the dropdown is in select mode and the click landed
			// on a non-disabled item — flattens the original four-deep nest
			// into early returns so the per-item update can stay readable.
			if ( 'select' !== dropdownParent?.dataset.dropdownMode ) {
				return;
			}

			const clickedItem = element.ref.closest(
				'.wp-block-gatherpress-dropdown-item',
			);

			if ( ! clickedItem ) {
				return;
			}

			const clickedAnchor = clickedItem.querySelector( 'a' );

			if ( clickedAnchor?.classList.contains( 'gatherpress--is-disabled' ) ) {
				return;
			}

			const dropdownMenu = dropdownParent.querySelector(
				'.wp-block-gatherpress-dropdown__menu',
			);
			const dropdownTrigger = dropdownParent.querySelector(
				'.wp-block-gatherpress-dropdown__trigger',
			);

			// Disable the clicked item.
			if ( clickedAnchor ) {
				clickedAnchor.classList.add( 'gatherpress--is-disabled' );
				clickedAnchor.setAttribute( 'tabindex', '-1' );
				clickedAnchor.setAttribute( 'aria-disabled', 'true' );
			}

			// Enable sibling items.
			const siblingItems = dropdownMenu.querySelectorAll(
				'.wp-block-gatherpress-dropdown-item',
			);

			siblingItems.forEach( ( sibling ) => {
				const siblingAnchor = sibling.querySelector( 'a' );

				if ( siblingAnchor && sibling !== clickedItem ) {
					siblingAnchor.classList.remove( 'gatherpress--is-disabled' );
					siblingAnchor.removeAttribute( 'tabindex' );
					siblingAnchor.removeAttribute( 'aria-disabled' );
				}
			} );

			// Update the dropdown trigger text.
			if ( dropdownTrigger && clickedAnchor ) {
				dropdownTrigger.textContent =
					clickedAnchor.textContent.trim();
			}

			// Close the dropdown menu.
			if ( dropdownMenu ) {
				dropdownMenu.classList.remove( 'gatherpress--is-visible' );
				dropdownTrigger.setAttribute( 'aria-expanded', 'false' );
				dismissHover( dropdownParent );
				dropdownTrigger.focus();
			}
		},
		/**
		 * Opens or closes the dropdown panel.
		 *
		 * The dropdown is a disclosure, not a menu: Tab moves through the
		 * items and on out of the dropdown, and the panel closes when focus
		 * leaves it. Escape and an outside click close it as well.
		 *
		 * The trigger is a link that opens the panel by loading the page again,
		 * for when there is no JavaScript. So the action is synchronous, which
		 * lets `preventDefault()` stop that.
		 *
		 * @since 0.32.0
		 * @since 0.37.0 Takes `returnFocus`, and the panel is a disclosure that Tab can leave.
		 * @since TBD `returnFocus` also applies to opening.
		 *
		 * @param {Event|null}  event       The triggering event, if any.
		 * @param {Object|null} element     The element from `getElement()`; read when omitted.
		 * @param {boolean}     forceClose  Close the panel instead of toggling it.
		 * @param {boolean}     returnFocus Move focus to the trigger.
		 *
		 * @return {void}
		 */
		toggleDropdown: withSyncEvent( (
			event = null,
			element = null,
			forceClose = false,
			returnFocus = true,
		) => {
			actions.preventDefault( event );
			element = element ?? getElement();

			const wrapper = element.ref.parentElement;
			const menu = wrapper.querySelector(
				'.wp-block-gatherpress-dropdown__menu',
			);

			const trigger = wrapper.querySelector(
				'.wp-block-gatherpress-dropdown__trigger',
			);

			if ( ! menu || ! trigger ) {
				return;
			}

			let isVisible = false;

			if ( forceClose ) {
				menu.classList.remove( 'gatherpress--is-visible' );
			} else {
				isVisible = menu.classList.toggle( 'gatherpress--is-visible' );
			}

			trigger.setAttribute( 'aria-expanded', isVisible ? 'true' : 'false' );

			if ( ! isVisible ) {
				dismissHover( wrapper );
			}

			// Remove the handlers of an earlier opening before adding new
			// ones, and remove them all when the panel closes.
			if ( 'function' === typeof element.ref.cleanupFocusOut ) {
				element.ref.cleanupFocusOut();
			}

			if ( 'function' === typeof element.ref.cleanupCloseHandlers ) {
				element.ref.cleanupCloseHandlers();
			}

			if ( returnFocus ) {
				trigger.focus();
			}

			if ( isVisible ) {
				// Close when focus moves to something outside the dropdown, and
				// leave focus where it went.
				//
				// No related target means one of three things. A pointer press
				// on something that takes no focus: the outside-click handler
				// closes the panel and returns focus to the trigger. The window
				// losing focus: focus stays inside the dropdown, so the panel
				// stays open. Tab leaving the page: focus is no longer inside,
				// so the panel closes.
				const ownerDocument = wrapper.ownerDocument;
				let pointerPressed = false;

				const handlePointerDown = () => {
					pointerPressed = true;
				};
				const handleKeyDown = () => {
					pointerPressed = false;
				};
				const handleFocusOut = ( focusEvent ) => {
					const next = focusEvent.relatedTarget;

					if ( next ) {
						if ( ! wrapper.contains( next ) ) {
							actions.toggleDropdown( null, element, true, false );
						}

						return;
					}

					if ( pointerPressed ) {
						return;
					}

					// Focus has not settled yet while focusout runs.
					setTimeout( () => {
						if (
							menu.classList.contains( 'gatherpress--is-visible' ) &&
							! wrapper.contains( ownerDocument.activeElement )
						) {
							actions.toggleDropdown( null, element, true, false );
						}
					}, 0 );
				};

				wrapper.addEventListener( 'focusout', handleFocusOut );
				ownerDocument.addEventListener( 'pointerdown', handlePointerDown, true );
				ownerDocument.addEventListener( 'keydown', handleKeyDown, true );
				element.ref.cleanupFocusOut = () => {
					wrapper.removeEventListener( 'focusout', handleFocusOut );
					ownerDocument.removeEventListener( 'pointerdown', handlePointerDown, true );
					ownerDocument.removeEventListener( 'keydown', handleKeyDown, true );
				};

				element.ref.cleanupCloseHandlers = setupCloseHandlers(
					'.wp-block-gatherpress-dropdown__menu',
					null,
					() => {
						// Focus may be elsewhere, such as in the dropdown just
						// clicked, when the server opened this panel. It stays there.
						const focused = ownerDocument.activeElement;

						actions.toggleDropdown(
							null,
							element,
							true,
							! focused || focused === ownerDocument.body || wrapper.contains( focused ),
						);
					},
				);
			}
		} ),
	},
	callbacks: {
		/**
		 * Makes a panel the server opened on page load work like one opened by a click.
		 *
		 * The panel gets the handlers that close it. Focus stays where it is,
		 * since the viewer may have moved on while the script loaded. The query
		 * arg comes off the URL so a reload does not open the panel again.
		 *
		 * @since TBD
		 *
		 * @return {void}
		 */
		takeOverOpenedDropdown() {
			const element = getElement();
			const url = new URL( window.location.href );

			url.searchParams.delete( OPEN_QUERY_ARG );
			window.history.replaceState( window.history.state, '', url );

			// toggleDropdown() only adds the handlers to a panel it opens itself.
			element.ref.parentElement
				.querySelector( '.wp-block-gatherpress-dropdown__menu' )
				?.classList.remove( 'gatherpress--is-visible' );
			actions.toggleDropdown( null, element, false, false );
		},
	},
} );
