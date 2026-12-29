/**
 * WordPress dependencies
 */
import { store, getElement, getContext } from '@wordpress/interactivity';

/**
 * GatherPress dependencies
 */
import '@gatherpress/config';

/**
 * Internal dependencies
 */
import { initPostContext, getNonce, postKey } from '../../helpers/interactivity';
import {
	clearFormErrors,
	reportSubmissionError,
} from './form-errors';
import { noRsvpRules, isNotice } from './visibility';

const { state } = store( 'gatherpress', {
	state: {
		posts: {},
		rsvpForm: {
			isSubmitting: false,
		},
	},
	actions: {
		async handleRsvpFormSubmit( event ) {
			event.preventDefault();

			const element = getElement();
			const form = element.ref;
			const context = getContext();
			const postId = context?.postId || 0;

			// Prevent multiple submissions.
			if ( state.rsvpForm.isSubmitting ) {
				return;
			}

			// Drop anything the previous attempt reported, so a field the
			// person has since fixed stops being marked while the new
			// submission is in flight.
			clearFormErrors( form );

			// Find submit button for loading state.
			const submitButton = form.querySelector( '.gatherpress-submit-button' );
			const loadingClass = 'gatherpress--is-loading';

			state.rsvpForm.isSubmitting = true;

			// Add loading class to submit button.
			if ( submitButton ) {
				submitButton.classList.add( loadingClass );
			}

			// Get form data.
			const formData = new FormData( form );
			const data = {
				comment_post_ID: postId,
				author: formData.get( 'author' ),
				email: formData.get( 'email' ),
				gatherpress_rsvp_form_guests: formData.get( 'gatherpress_rsvp_form_guests' ) || '0',
			};

			// Handle checkbox fields - they only appear in FormData when checked.
			// When checked, they typically have value 'on' or a custom value.
			// When unchecked, formData.get() returns null.
			data.gatherpress_rsvp_anonymous = formData.get( 'gatherpress_rsvp_anonymous' ) ? '1' : '0';
			data.gatherpress_event_updates_opt_in = formData.get( 'gatherpress_event_updates_opt_in' ) ? '1' : '0';

			// Add any custom fields and schema ID from the form.
			for ( const [ key, value ] of formData.entries() ) {
				// Skip fields we've already explicitly handled above.
				const skipFields = [
					'comment_post_ID',
					'author',
					'email',
					'gatherpress_rsvp_form_guests',
					'gatherpress_rsvp_anonymous',
					'gatherpress_event_updates_opt_in',
				];

				if ( ! skipFields.includes( key ) ) {
					data[ key ] = value;
				}
			}

			// Set when the form falls back to a regular submission, so the page is already loading.
			let submittedWithoutAjax = false;

			const makeRequest = async ( isRetry = false ) => {
				const nonce = await getNonce();
				if ( ! nonce ) {
					// If we can't get a nonce, fall back to regular form submission.
					// The guard and the loading state stay on while the page
					// loads, so a second press cannot send the form again.
					// initRsvpForm() clears them if the browser brings the
					// page back from its back/forward cache.
					submittedWithoutAjax = true;
					form.submit();
					return;
				}

				const response = await fetch(
					state.eventApiUrl + '/rsvp-form',
					{
						method: 'POST',
						headers: {
							'Content-Type': 'application/json',
							'X-WP-Nonce': nonce,
						},
						body: JSON.stringify( data ),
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
				const result = await makeRequest();

				// The fallback submission has no result to report, and no error
				// may show while the page loads its response.
				if ( submittedWithoutAjax ) {
					return;
				}

				if ( result?.success ) {
					// Handle blocks with form visibility attributes.
					const blocksWithVisibility = form.querySelectorAll( '[data-gatherpress-rsvp-form-visibility]' );
					const isPast = 'past' === form.dataset.gatherpressEventState;
					let firstShown = null;

					blocksWithVisibility.forEach( ( block ) => {
						const visibilityAttr = block.dataset.gatherpressRsvpFormVisibility;
						let visibility = {};

						try {
							visibility = JSON.parse( visibilityAttr );
						} catch ( e ) {
							// Invalid JSON, treat as no visibility rules (always visible).
							// eslint-disable-next-line no-console
							console.warn( 'Failed to parse RSVP form visibility JSON:', e );
							visibility = {};
						}

						const { onSuccess, whenPast } = visibility;

						let shouldShow = null; // null = default (no change)

						// whenPast takes precedence.
						if ( isPast && whenPast ) {
							shouldShow = 'show' === whenPast;
						} else if ( onSuccess ) {
							// After successful submission.
							shouldShow = 'show' === onSuccess;
						}

						// Apply visibility changes.
						if ( true === shouldShow ) {
							block.style.removeProperty( 'display' );
							block.setAttribute( 'aria-hidden', 'false' );
							block.setAttribute( 'aria-live', 'polite' );
							block.setAttribute( 'role', 'status' );
							firstShown = firstShown || block;
						} else if ( false === shouldShow ) {
							block.style.display = 'none';
							block.setAttribute( 'aria-hidden', 'true' );
						}
					} );

					// The submit button is usually among the hidden blocks, so
					// focus would fall to the page. Move it to the message.
					if ( firstShown ) {
						firstShown.setAttribute( 'tabindex', '-1' );
						firstShown.focus();
					}

					// Update the responses data if available.
					if ( result.responses ) {
						const stateKey = postKey( context );

						initPostContext( state, stateKey );
						if ( state.posts[ stateKey ] ) {
							state.posts[ stateKey ].eventResponses = {
								attending:
									result.responses?.attending?.count || 0,
								waitingList:
									result.responses?.waiting_list?.count || 0,
								notAttending:
									result.responses?.not_attending?.count || 0,
							};
						}
					}
				} else {
					// Report in the form itself. The server names each failing
					// field, so the messages go against the inputs rather than
					// into an alert the person has to dismiss and remember.
					reportSubmissionError( form, result );
				}
			} catch ( error ) {
				// Network or other errors - fall back to regular form submission.
				// eslint-disable-next-line no-console
				console.warn(
					'Ajax RSVP submission failed, falling back to regular form submission:',
					error,
				);

				// Let the form submit normally as a fallback. The guard stays
				// on, as in the no-nonce fallback above.
				form.submit();
				return;
			}

			state.rsvpForm.isSubmitting = false;

			// Remove loading class from submit button.
			if ( submitButton ) {
				submitButton.classList.remove( loadingClass );
			}
		},
	},
	callbacks: {
		initRsvpForm() {
			const element = getElement();
			const form = element.ref;
			const context = getContext();
			const stateKey = postKey( context );

			// Initialize post context.
			initPostContext( state, stateKey );

			// Reset submission state.
			state.rsvpForm.isSubmitting = false;

			// A fallback submission leaves the guard and the loading state on
			// while the page loads. When the browser restores this page from
			// its back/forward cache, this callback does not run again, so
			// make the form usable here.
			window.addEventListener( 'pageshow', ( event ) => {
				if ( ! event.persisted ) {
					return;
				}

				state.rsvpForm.isSubmitting = false;
				form
					.querySelector( '.gatherpress-submit-button' )
					?.classList.remove( 'gatherpress--is-loading' );
			} );

			// Check if this is a success page (form was just submitted).
			const urlParams = new URLSearchParams( window.location.search );
			const isSuccess = 'true' === urlParams.get( 'gatherpress_rsvp_success' );
			const isPast = 'past' === form.dataset.gatherpressEventState;
			const noRsvpRule = noRsvpRules()[ form.dataset.gatherpressEventState ];

			// Set initial visibility for blocks based on their attributes and current state.
			const blocksWithVisibility = form.querySelectorAll( '[data-gatherpress-rsvp-form-visibility]' );
			blocksWithVisibility.forEach( ( block ) => {
				const visibilityAttr = block.dataset.gatherpressRsvpFormVisibility;
				let visibility = {};

				try {
					visibility = JSON.parse( visibilityAttr );
				} catch ( e ) {
					// Invalid JSON, treat as no visibility rules (always visible).
					// eslint-disable-next-line no-console
					console.warn( 'Failed to parse RSVP form visibility JSON:', e );
					visibility = {};
				}

				const { onSuccess, whenPast } = visibility;

				let shouldShow = null; // null = default (always visible)

				if ( noRsvpRule ) {
					// The event takes no RSVPs, so blocks tied to the RSVP flow hide by default.
					if ( visibility[ noRsvpRule ] ) {
						shouldShow = 'show' === visibility[ noRsvpRule ];
					} else if ( onSuccess || whenPast || isNotice( visibility ) ) {
						shouldShow = false;
					}
				} else if ( isPast && whenPast ) {
					shouldShow = 'show' === whenPast;
				} else if ( isNotice( visibility ) ) {
					shouldShow = false;
				} else if ( ! isPast && whenPast && ! onSuccess ) {
					// When not past but block has ONLY whenPast setting (no onSuccess).
					shouldShow = 'show' !== whenPast;
				} else if ( onSuccess ) {
					// Check onSuccess.
					if ( isSuccess ) {
						shouldShow = 'show' === onSuccess;
					} else {
						// Not success: hide if set to show on success.
						shouldShow = 'show' !== onSuccess;
					}
				}

				// Apply visibility changes.
				if ( true === shouldShow ) {
					block.style.removeProperty( 'display' );
					block.setAttribute( 'aria-hidden', 'false' );
					if ( isSuccess ) {
						block.setAttribute( 'aria-live', 'polite' );
						block.setAttribute( 'role', 'status' );
					}
				} else if ( false === shouldShow ) {
					block.style.display = 'none';
					block.setAttribute( 'aria-hidden', 'true' );
				}
			} );
		},
	},
} );
