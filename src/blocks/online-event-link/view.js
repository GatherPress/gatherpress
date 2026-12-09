/**
 * WordPress dependencies
 */
import { store, getElement, getContext } from '@wordpress/interactivity';

/**
 * Internal dependencies
 */
import { initPostContext, postKey } from '../../helpers/interactivity';

/**
 * Attributes of the tooltip format kept when link text is rebuilt.
 *
 * @since 0.37.1
 *
 * @type {string[]}
 */
const TOOLTIP_ATTRIBUTES = [
	'data-gatherpress-tooltip',
	'data-gatherpress-tooltip-text-color',
	'data-gatherpress-tooltip-bg-color',
	'tabindex',
];

/**
 * Copies the text and tooltips of a node's children into an element.
 *
 * @since 0.37.1
 *
 * @param {Node} target The node to append to.
 * @param {Node} source The node to read.
 *
 * @return {void}
 */
function appendTextAndTooltips( target, source ) {
	source.childNodes.forEach( ( node ) => {
		if ( node.TEXT_NODE === node.nodeType ) {
			target.append( node.textContent );
			return;
		}

		if (
			node.ELEMENT_NODE !== node.nodeType ||
			node.classList.contains( 'gatherpress-tooltip-notice' )
		) {
			return;
		}

		if ( 'BR' === node.tagName ) {
			target.append( document.createElement( 'br' ) );
			return;
		}

		if ( ! node.classList.contains( 'gatherpress-tooltip' ) ) {
			appendTextAndTooltips( target, node );
			return;
		}

		const tooltip = document.createElement( 'span' );
		tooltip.className = 'gatherpress-tooltip';

		Array.from( node.attributes ).forEach( ( { name, value } ) => {
			if ( TOOLTIP_ATTRIBUTES.includes( name ) ) {
				tooltip.setAttribute( name, value );
			}
		} );

		appendTextAndTooltips( tooltip, node );
		target.append( tooltip );
	} );
}

/**
 * Builds link text from its saved markup.
 *
 * The link text only takes the tooltip format and line breaks, so this keeps
 * the text, the tooltips and the line breaks, and nothing else.
 *
 * @since 0.37.1
 *
 * @param {string} html The saved link text.
 *
 * @return {DocumentFragment} The link text.
 */
export function buildLinkText( html ) {
	const { body } = new window.DOMParser().parseFromString( html, 'text/html' );
	const fragment = document.createDocumentFragment();

	appendTextAndTooltips( fragment, body );

	return fragment;
}

/**
 * Turns every tooltip inside an element into a plain element.
 *
 * The link text can carry an "attendees only" tooltip, which explains why
 * there is no link. A working link must not keep that note in its name, so
 * this removes the tooltip attributes and classes, the screen-reader copy of
 * the note, and the tab stop the tooltip script adds. The text stays.
 *
 * @since 0.37.0
 *
 * @param {HTMLElement} element The element that holds the link text.
 *
 * @return {void}
 */
export function removeTooltips( element ) {
	element.querySelectorAll( '.gatherpress-tooltip' ).forEach( ( tooltip ) => {
		tooltip
			.querySelectorAll( ':scope > .gatherpress-tooltip-notice' )
			.forEach( ( notice ) => notice.remove() );
		tooltip.classList.remove(
			'gatherpress-tooltip',
			'gatherpress-tooltip--is-active',
			'gatherpress-tooltip--is-dismissed',
		);

		// Match the server output, which drops an empty class attribute.
		if ( 0 === tooltip.classList.length ) {
			tooltip.removeAttribute( 'class' );
		}

		tooltip.removeAttribute( 'data-gatherpress-tooltip' );
		tooltip.removeAttribute( 'data-gatherpress-tooltip-text-color' );
		tooltip.removeAttribute( 'data-gatherpress-tooltip-bg-color' );
		tooltip.removeAttribute( 'tabindex' );
	} );
}

const { state } = store( 'gatherpress', {
	callbacks: {
		/**
		 * Update online event link based on RSVP API response.
		 *
		 * This callback monitors the onlineEventLink in state (updated by RSVP API)
		 * and swaps between a clickable link and plain text. The element uses
		 * class "gatherpress-online-event__text" whether it's a <span> or <a>.
		 *
		 * @since 0.34.0
		 *
		 * @return {void}
		 */
		updateOnlineEventLink() {
			const context = getContext();
			const postId = context?.postId || 0;

			if ( ! postId ) {
				return;
			}

			const stateKey = postKey( context );

			initPostContext( state, stateKey );

			const element = getElement();
			const currentElement = element.ref.querySelector( '.gatherpress-online-event__text' );

			if ( ! currentElement ) {
				return;
			}

			const isLink = 'A' === currentElement.tagName;

			// Initialize state from DOM on first run.
			if ( undefined === state.posts[ stateKey ].onlineEventLink ) {
				state.posts[ stateKey ].onlineEventLink = isLink ? currentElement.href : '';
				// Don't manipulate DOM on first run - PHP already rendered it correctly.
				return;
			}

			// Access state.posts[postId].onlineEventLink for reactivity.
			const onlineEventLink = state.posts[ stateKey ]?.onlineEventLink || '';
			const hasLink = '' !== onlineEventLink;

			// Start from the full link text in the context (tooltip markup
			// included), because the server removes the tooltip from a
			// working link and the plain text must get it back. Fall back to
			// the current inner HTML.
			const linkText = context.linkText || currentElement.innerHTML;

			if ( hasLink && ! isLink ) {
				const linkElement = document.createElement( 'a' );
				linkElement.className = 'gatherpress-online-event__text';
				linkElement.href = onlineEventLink;
				linkElement.target = '_blank';
				linkElement.rel = 'noopener noreferrer';
				linkElement.append( buildLinkText( linkText ) );
				removeTooltips( linkElement );
				currentElement.replaceWith( linkElement );
			} else if ( ! hasLink && isLink ) {
				const spanElement = document.createElement( 'span' );
				spanElement.className = 'gatherpress-online-event__text';
				spanElement.append( buildLinkText( linkText ) );
				currentElement.replaceWith( spanElement );
			} else if ( hasLink && isLink && currentElement.href !== onlineEventLink ) {
				currentElement.href = onlineEventLink;
			}
		},
	},
} );
