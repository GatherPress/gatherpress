/**
 * External dependencies
 */
import { expect, it, jest } from '@jest/globals';
import { render } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import { registerBlockType } from '@wordpress/blocks';

jest.mock( '@wordpress/blocks', () => ( { registerBlockType: jest.fn() } ) );
jest.mock( '@wordpress/block-editor', () => ( {
	InnerBlocks: { Content: () => <p>Blocks</p> },
	useBlockProps: { save: ( props ) => ( { className: 'block', ...props } ) },
} ) );
jest.mock( '@src/blocks/modal/edit', () => () => null );
jest.mock( '@src/blocks/modal-content/edit', () => () => null );
jest.mock( '@src/blocks/modal-manager/edit', () => () => null );

it( 'saves the blocks in each modal block, and the width of the content', () => {
	require( '@src/blocks/modal' );
	require( '@src/blocks/modal-content' );
	require( '@src/blocks/modal-manager' );

	const saved = ( attributes ) =>
		Object.fromEntries(
			registerBlockType.mock.calls.map( ( [ { name }, { save: Save } ] ) => [
				name,
				render( <Save attributes={ attributes } /> ).container.innerHTML,
			] ),
		);
	const plain = '<div class="block"><p>Blocks</p></div>';

	expect( saved( {} ) ).toEqual( {
		'gatherpress/modal': plain,
		'gatherpress/modal-content': plain,
		'gatherpress/modal-manager': plain,
	} );
	expect( saved( { style: { dimensions: { maxWidth: '500px' } } } )[ 'gatherpress/modal-content' ] ).toBe(
		'<div class="block" style="max-width: 500px;"><p>Blocks</p></div>',
	);
} );
