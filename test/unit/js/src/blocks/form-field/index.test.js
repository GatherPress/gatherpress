/**
 * External dependencies
 */
import { expect, it, jest } from '@jest/globals';

/**
 * WordPress dependencies
 */
import { registerBlockType } from '@wordpress/blocks';

/**
 * Internal dependencies
 */
import metadata from '@src/blocks/form-field/block.json';

jest.mock( '@wordpress/blocks', () => ( { registerBlockType: jest.fn() } ) );
jest.mock( '@src/blocks/form-field/edit', () => () => null );

it( 'saves no HTML of a Form Field, which the server renders', () => {
	require( '@src/blocks/form-field' );

	const [ block, { save } ] = registerBlockType.mock.calls[ 0 ];

	expect( block ).toBe( metadata );
	expect( save() ).toBeNull();
} );
