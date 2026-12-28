/**
 * External dependencies
 */
import { expect, it, jest } from '@jest/globals';

/**
 * WordPress dependencies
 */
import { registerBlockType } from '@wordpress/blocks';

jest.mock( '@wordpress/blocks', () => ( { registerBlockType: jest.fn() } ) );
jest.mock( '@src/blocks/event-date/edit', () => () => null );
jest.mock( '@src/blocks/event-date/transforms', () => ( {} ) );

it( 'leaves the date to the page, so a saved post never shows an old one', () => {
	require( '@src/blocks/event-date' );

	const [ [ { name }, { save } ] ] = registerBlockType.mock.calls;

	expect( name ).toBe( 'gatherpress/event-date' );
	expect( save() ).toBeNull();
} );
