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
import metadata from '@src/blocks/occurrence-selector-control/block.json';

jest.mock( '@wordpress/blocks', () => ( { registerBlockType: jest.fn() } ) );
jest.mock( '@wordpress/block-editor', () => ( {
	InnerBlocks: { Content: () => <p>Saved blocks</p> },
} ) );
jest.mock( '@src/blocks/occurrence-selector-control/edit', () => () => null );

it( 'saves the blocks inside it', () => {
	require( '@src/blocks/occurrence-selector-control' );

	const [ block, { save } ] = registerBlockType.mock.calls[ 0 ];
	const { container } = render( save() );

	expect( block ).toBe( metadata.name );
	expect( container.innerHTML ).toBe( '<p>Saved blocks</p>' );
} );
