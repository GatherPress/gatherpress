/**
 * External dependencies
 */
import { describe, expect, it, jest } from '@jest/globals';
import { render } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import { useInnerBlocksProps } from '@wordpress/block-editor';

/**
 * Internal dependencies
 */
import Edit from '@src/blocks/occurrence-selector-control/edit';
import { getAttributes } from '@src/blocks/occurrence-selector-control/template';

jest.mock( '@wordpress/block-editor', () => ( {
	useBlockProps: ( props ) => props,
	useInnerBlocksProps: jest.fn( ( props ) => props ),
} ) );

describe( 'Occurrence Selector Button Edit', () => {
	it.each( [
		[ 'previous', 'core/chevron-left' ],
		[ 'next', 'core/chevron-right' ],
	] )( 'points to the %s occurrences, with a locked icon', ( direction, icon ) => {
		const { container } = render( <Edit attributes={ { direction } } /> );
		const { template } = useInnerBlocksProps.mock.lastCall[ 1 ];

		expect( container.firstChild.className ).toBe( `gatherpress--is-${ direction }` );
		expect( template ).toEqual( [ [ 'core/icon', expect.objectContaining( { icon, lock: { move: true, remove: true } } ) ] ] );
	} );
} );

describe( 'Occurrence Selector Button attributes', () => {
	it( 'starts round and outlined', () => {
		const { className, style } = getAttributes( 'next' );

		expect( className ).toBeUndefined();
		expect( style.border ).toEqual( { radius: '50%', style: 'solid', width: '1px' } );
	} );

	it( 'starts round, filled and raised as an overlay', () => {
		const { className, backgroundColor, style } = getAttributes( 'previous', true );

		expect( className ).toBe( 'is-style-overlay' );
		expect( backgroundColor ).toBe( 'base' );
		expect( style.border ).toEqual( { radius: '50%' } );
		// WordPress drops a shadow written with rgb().
		expect( style.shadow ).not.toContain( 'rgb' );
	} );
} );
