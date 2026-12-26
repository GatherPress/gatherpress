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
	InnerBlocks: { Content: () => <p>Icon and link</p> },
	useBlockProps: { save: () => ( { className: 'wp-block-gatherpress-online-event' } ) },
} ) );
jest.mock( '@src/blocks/online-event/edit', () => () => null );
jest.mock( '@src/blocks/online-event-link/edit', () => () => null );

it( 'saves the blocks in an online event, and leaves its link to the page', () => {
	require( '@src/blocks/online-event' );
	require( '@src/blocks/online-event-link' );

	const [ [ event, { save: Save } ], [ link, { save } ] ] = registerBlockType.mock.calls;

	render( <Save /> );
	expect( event.name ).toBe( 'gatherpress/online-event' );
	expect( screen.getByText( 'Icon and link' ).parentElement.className ).toBe( 'wp-block-gatherpress-online-event' );

	// The page decides who sees the link, so it's never in the saved content.
	expect( link.name ).toBe( 'gatherpress/online-event-link' );
	expect( save() ).toBeNull();
} );
