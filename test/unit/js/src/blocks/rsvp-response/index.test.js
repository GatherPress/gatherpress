/**
 * External dependencies
 */
import { expect, it, jest } from '@jest/globals';
import { render, screen } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import { registerBlockType } from '@wordpress/blocks';

jest.mock( '@wordpress/blocks', () => ( { registerBlockType: jest.fn() } ) );
jest.mock( '@wordpress/block-editor', () => ( {
	InnerBlocks: { Content: () => <p>Attendees</p> },
	useBlockProps: { save: () => ( { className: 'wp-block' } ) },
} ) );
jest.mock( '@src/blocks/rsvp-response/filters/dropdown-item-count', () => ( {} ) );
jest.mock( '@src/blocks/rsvp-response/edit', () => () => null );
jest.mock( '@src/blocks/rsvp-template/edit', () => () => null );
jest.mock( '@src/blocks/rsvp-response-toggle/edit', () => () => null );
jest.mock( '@src/blocks/rsvp-count/edit', () => () => null );
jest.mock( '@src/blocks/rsvp-guest-count-display/edit', () => () => null );

it( 'saves the layout of a list of attendees, and leaves the attendees to the page', () => {
	require( '@src/blocks/rsvp-response' );
	require( '@src/blocks/rsvp-template' );
	require( '@src/blocks/rsvp-response-toggle' );
	require( '@src/blocks/rsvp-count' );
	require( '@src/blocks/rsvp-guest-count-display' );

	const saves = Object.fromEntries(
		registerBlockType.mock.calls.map( ( [ block, { save } ] ) => [ block.name ?? block, save ] ),
	);
	const Response = saves[ 'gatherpress/rsvp-response' ];
	const Template = saves[ 'gatherpress/rsvp-template' ];
	const { rerender } = render( <Response /> );

	expect( screen.getByText( 'Attendees' ).parentElement.className ).toBe( 'wp-block' );

	// The page repeats what's in the template for each attendee, so it has no element of its own.
	rerender( <Template /> );
	expect( screen.getByText( 'Attendees' ).parentElement.className ).toBe( '' );

	expect( saves[ 'gatherpress/rsvp-response-toggle' ]() ).toBeNull();
	expect( saves[ 'gatherpress/rsvp-count' ]() ).toBeNull();
	expect( saves[ 'gatherpress/rsvp-guest-count-display' ]() ).toBeNull();
} );
