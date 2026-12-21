/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { act, fireEvent, render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * WordPress dependencies
 */
import { StrictMode } from '@wordpress/element';

/**
 * Internal dependencies
 */
import Edit from '@src/blocks/rsvp-template/edit';

jest.mock( '@wordpress/block-editor', () => ( {
	__experimentalUseBlockPreview: () => ( {} ),
	BlockContextProvider: ( { children } ) => children,
	store: 'core/block-editor',
	useBlockProps: () => ( {} ),
	useInnerBlocksProps: ( props ) => ( { ...props, children: <p>RSVP template</p> } ),
} ) );
jest.mock( '@wordpress/data', () => ( { useSelect: () => ( { blocks: [] } ) } ) );

/**
 * The RSVP Response block's context, with these attending RSVPs.
 *
 * @since TBD
 *
 * @param {number[]} ids The RSVPs' comment IDs.
 *
 * @return {Object} The context.
 */
const contextWith = ( ids ) => ( {
	postId: 7,
	'gatherpress/rsvpResponses': {
		attending: { records: ids.map( ( commentId ) => ( { commentId: String( commentId ) } ) ) },
	},
} );

/**
 * Render the block after a button outside it, which has focus.
 *
 * @since TBD
 *
 * @param {Object}  context The block's context.
 * @param {boolean} strict  Whether to render in React's Strict Mode, as the editor does.
 *
 * @return {HTMLElement} The button outside the block.
 */
const renderWithFocusOutside = ( context, strict = false ) => {
	const tree = (
		<>
			<button type="button">Event tab</button>
			<Edit clientId="template" context={ context } />
		</>
	);

	render( strict ? <StrictMode>{ tree }</StrictMode> : tree );

	const outside = screen.getByRole( 'button', { name: 'Event tab' } );

	outside.focus();

	return outside;
};

describe( 'RSVP Template Edit', () => {
	beforeEach( () => {
		document.activeElement?.blur();
	} );

	it.each( [
		[ 'with RSVPs', [ 11, 12 ] ],
		[ 'without RSVPs', [] ],
	] )( 'leaves focus where it is when the editor opens, %s', ( label, ids ) => {
		render(
			<StrictMode>
				<button type="button">Event tab</button>
			</StrictMode>,
		);
		const outside = screen.getByRole( 'button', { name: 'Event tab' } );

		outside.focus();

		// Mounted after focus is placed, as the block mounts when its RSVPs have loaded.
		render(
			<StrictMode>
				<Edit clientId="template" context={ contextWith( ids ) } />
			</StrictMode>,
		);

		expect( outside ).toHaveFocus();
	} );

	it.each( [
		[ 'Enter', 'keyDown' ],
		[ ' ', 'keyUp' ],
	] )( 'moves focus to the template a preview reveals, with %p', ( key, event ) => {
		renderWithFocusOutside( contextWith( [ 11, 12 ] ), true );

		const preview = screen.getByRole( 'button', { name: '' } );

		preview.focus();
		act( () => {
			fireEvent[ event ]( preview, { key } );
		} );

		const template = screen.getByText( 'RSVP template' ).parentElement;

		expect( template ).toHaveFocus();
	} );

	it( 'moves focus to the template a preview reveals, with a click', () => {
		renderWithFocusOutside( contextWith( [ 11, 12 ] ) );

		act( () => {
			fireEvent.click( screen.getByRole( 'button', { name: '' } ) );
		} );

		expect( screen.getByText( 'RSVP template' ).parentElement ).toHaveFocus();
	} );
} );
