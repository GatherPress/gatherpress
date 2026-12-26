/**
 * External dependencies
 */
import { expect, it, jest } from '@jest/globals';
import { render, screen } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import { registerBlockType } from '@wordpress/blocks';
import { registerPlugin } from '@wordpress/plugins';

jest.mock( '@wordpress/blocks', () => ( { registerBlockType: jest.fn() } ) );
jest.mock( '@wordpress/block-editor', () => ( { InnerBlocks: { Content: () => <p>Details</p> } } ) );
jest.mock( '@wordpress/plugins', () => ( { registerPlugin: jest.fn() } ) );
jest.mock( '@src/blocks/venue/edit', () => () => null );
jest.mock( '@src/blocks/venue/slotfill', () => () => null );
jest.mock( '@src/blocks/venue-detail/edit', () => () => null );

it( 'saves the blocks in a venue, and leaves each detail to the page', () => {
	require( '@src/blocks/venue' );
	require( '@src/blocks/venue-detail' );

	const [ [ venue, { save: Save } ], [ detail, settings ] ] = registerBlockType.mock.calls;

	render( <Save /> );
	expect( venue.name ).toBe( 'gatherpress/venue' );
	expect( screen.getByText( 'Details' ) ).toBeTruthy();

	// Without a save function the block is dynamic: PHP prints it.
	expect( detail ).toBe( 'gatherpress/venue-detail' );
	expect( settings.save ).toBeUndefined();
	expect( settings.variations.map( ( { attributes } ) => attributes.fieldType ) ).toEqual(
		expect.arrayContaining( [ 'address', 'phone', 'url' ] ),
	);

	// The venue picker in the event's settings.
	expect( registerPlugin ).toHaveBeenCalledWith( 'venue-block-slot-fill', { render: expect.any( Function ) } );
} );
