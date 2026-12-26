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
	InnerBlocks: { Content: () => <p>Calendars</p> },
	useBlockProps: { save: () => ( { className: 'wp-block-gatherpress-add-to-calendar' } ) },
} ) );
jest.mock( '@src/blocks/add-to-calendar/edit', () => () => null );

it( 'saves the calendars in an Add to Calendar block', () => {
	require( '@src/blocks/add-to-calendar' );

	const [ [ { name }, { save: Save } ] ] = registerBlockType.mock.calls;

	render( <Save /> );
	expect( name ).toBe( 'gatherpress/add-to-calendar' );
	expect( screen.getByText( 'Calendars' ).parentElement.className ).toBe( 'wp-block-gatherpress-add-to-calendar' );
} );
