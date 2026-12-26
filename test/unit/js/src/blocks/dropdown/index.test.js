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
	InnerBlocks: { Content: () => <p>Items</p> },
	RichText: { Content: ( { tagName: Tag, value, ...props } ) => <Tag { ...props } dangerouslySetInnerHTML={ { __html: value } } /> },
	useBlockProps: { save: () => ( { className: 'block' } ) },
} ) );
jest.mock( '@src/blocks/dropdown/edit', () => () => null );
jest.mock( '@src/blocks/dropdown-item/edit', () => () => null );

it( 'saves a dropdown and its items as links, for a page without JavaScript', () => {
	require( '@src/blocks/dropdown' );
	require( '@src/blocks/dropdown-item' );

	const saved = Object.fromEntries(
		registerBlockType.mock.calls.map( ( [ name, { save: Save } ] ) => [
			name,
			render( <Save attributes={ { label: 'Calendars', text: '<a href="#">Google</a>' } } /> ).container.innerHTML,
		] ),
	);

	expect( saved ).toEqual( {
		'gatherpress/dropdown':
			'<div class="block"><a href="#" class="wp-block-gatherpress-dropdown__trigger">Calendars</a>' +
			'<div class="wp-block-gatherpress-dropdown__menu"><p>Items</p></div></div>',
		'gatherpress/dropdown-item': '<div class="block"><a href="#">Google</a></div>',
	} );
} );
