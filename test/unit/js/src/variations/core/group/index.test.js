/**
 * External dependencies
 */
import { describe, expect, it, jest } from '@jest/globals';
import { render } from '@testing-library/react';

jest.mock( '@wordpress/blocks', () => ( { registerBlockVariation: jest.fn() } ) );
jest.mock( '@wordpress/components', () => ( { Path: () => null, SVG: () => null } ) );
jest.mock( '@wordpress/hooks', () => ( { addFilter: jest.fn() } ) );

/**
 * WordPress dependencies
 */
import { registerBlockVariation } from '@wordpress/blocks';
import { addFilter } from '@wordpress/hooks';

/**
 * Internal dependencies
 */
import '@src/variations/core/group';
import { isScrollableLayout, SCROLLABLE_LAYOUT } from '@src/helpers/scrollable';

const [ blockName, variation ] = registerBlockVariation.mock.calls[ 0 ];
const [ hook, , withScrollableClass ] = addFilter.mock.calls[ 0 ];

describe( 'Scrollable Group variation', () => {
	it( 'matches on more of the layout than Row, so it wins over it', () => {
		expect( blockName ).toBe( 'core/group' );
		expect( variation.attributes ).toEqual( { layout: SCROLLABLE_LAYOUT } );
		expect( variation.isActive ).toEqual( [
			'layout.type',
			'layout.flexWrap',
			'layout.orientation',
			'layout.gatherpressScrollable',
		] );
		// Each has a value to match, or WordPress would never pick it. A vertical one isn't Scrollable.
		expect( SCROLLABLE_LAYOUT.orientation ).toBe( 'horizontal' );
		expect( variation.scope ).toContain( 'transform' );
	} );

	it.each( [
		[ 'a Scrollable Group', { name: 'core/group', attributes: { layout: SCROLLABLE_LAYOUT }, className: 'a' }, 'a gatherpress--is-scrollable' ],
		[ 'another Group', { name: 'core/group', attributes: {}, className: 'a' }, 'a' ],
		[ 'a block without attributes', { name: 'core/group', className: 'a' }, 'a' ],
		[ 'another block', { name: 'core/columns', attributes: { layout: SCROLLABLE_LAYOUT }, className: 'a' }, 'a' ],
	] )( 'sets the class in the editor for %s', ( label, props, expected ) => {
		const Block = withScrollableClass( ( { className } ) => <div className={ className } /> );
		const { container } = render( <Block { ...props } /> );

		expect( hook ).toBe( 'editor.BlockListBlock' );
		expect( container.firstChild.className ).toBe( expected );
	} );

	it.each( [
		[ SCROLLABLE_LAYOUT, true ],
		[ { type: 'flex', flexWrap: 'nowrap', gatherpressScrollable: true }, true ],
		[ undefined, false ],
		[ { type: 'flex', flexWrap: 'nowrap' }, false ],
		[ { ...SCROLLABLE_LAYOUT, type: 'grid' }, false ],
		[ { ...SCROLLABLE_LAYOUT, flexWrap: 'wrap' }, false ],
		[ { ...SCROLLABLE_LAYOUT, orientation: 'vertical' }, false ],
	] )( 'scrolls only a row that does not wrap: %j', ( layout, expected ) => {
		expect( isScrollableLayout( layout ) ).toBe( expected );
	} );
} );
