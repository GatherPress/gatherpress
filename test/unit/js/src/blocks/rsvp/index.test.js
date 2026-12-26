/**
 * External dependencies
 */
import { expect, it, jest } from '@jest/globals';
import { render } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import { registerBlockType } from '@wordpress/blocks';

/**
 * Internal dependencies
 */
import metadata from '@src/blocks/rsvp/block.json';

jest.mock( '@wordpress/blocks', () => ( { registerBlockType: jest.fn() } ) );
jest.mock( '@wordpress/block-editor', () => ( {
	InnerBlocks: { Content: () => <p>Saved blocks</p> },
	useBlockProps: { save: () => ( { className: 'wp-block-gatherpress-rsvp' } ) },
} ) );
jest.mock( '@src/blocks/rsvp/edit', () => () => null );

it( 'saves the blocks in an RSVP block', () => {
	require( '@src/blocks/rsvp' );

	const [ block, { save } ] = registerBlockType.mock.calls[ 0 ];
	const { container } = render( save() );

	expect( block ).toBe( metadata );
	expect( container.innerHTML ).toBe( '<div class="wp-block-gatherpress-rsvp"><p>Saved blocks</p></div>' );
} );
