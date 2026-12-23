/**
 * External dependencies
 */
import { renderHook } from '@testing-library/react';
import { describe, expect, it, jest, afterEach } from '@jest/globals';

/**
 * WordPress dependencies
 */
import { useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import {
	getColor,
	getDropdownId,
	getDropdownStyles,
	getItemPadding,
	getSelectedItemReset,
	needsNewDropdownId,
	useIsBlockOrDescendantSelected,
} from '@src/blocks/dropdown/helpers';

// Mock @wordpress/data.
jest.mock( '@wordpress/data', () => ( {
	useSelect: jest.fn(),
} ) );

describe( 'useIsBlockOrDescendantSelected', () => {
	const testClientId = 'test-block-id';

	afterEach( () => {
		jest.clearAllMocks();
	} );

	it( 'should return true when the block itself is selected', () => {
		useSelect.mockImplementation( ( mapSelect ) => {
			const mockSelect = ( store ) => {
				if ( 'core/block-editor' === store ) {
					return {
						getSelectedBlockClientId: () => testClientId,
						getBlockParents: () => [],
					};
				}
				return {};
			};
			return mapSelect( mockSelect );
		} );

		const { result } = renderHook( () =>
			useIsBlockOrDescendantSelected( testClientId ),
		);

		expect( result.current ).toBe( true );
	} );

	it( 'should return true when a child block is selected', () => {
		const childBlockId = 'child-block-id';

		useSelect.mockImplementation( ( mapSelect ) => {
			const mockSelect = ( store ) => {
				if ( 'core/block-editor' === store ) {
					return {
						getSelectedBlockClientId: () => childBlockId,
						getBlockParents: () => [ testClientId, 'parent-id' ],
					};
				}
				return {};
			};
			return mapSelect( mockSelect );
		} );

		const { result } = renderHook( () =>
			useIsBlockOrDescendantSelected( testClientId ),
		);

		expect( result.current ).toBe( true );
	} );

	it( 'should return false when a different block is selected', () => {
		const differentBlockId = 'different-block-id';

		useSelect.mockImplementation( ( mapSelect ) => {
			const mockSelect = ( store ) => {
				if ( 'core/block-editor' === store ) {
					return {
						getSelectedBlockClientId: () => differentBlockId,
						getBlockParents: () => [ 'other-parent-id' ],
					};
				}
				return {};
			};
			return mapSelect( mockSelect );
		} );

		const { result } = renderHook( () =>
			useIsBlockOrDescendantSelected( testClientId ),
		);

		expect( result.current ).toBe( false );
	} );

	it( 'should return false when no block is selected', () => {
		useSelect.mockImplementation( ( mapSelect ) => {
			const mockSelect = ( store ) => {
				if ( 'core/block-editor' === store ) {
					return {
						getSelectedBlockClientId: () => null,
						getBlockParents: () => [],
					};
				}
				return {};
			};
			return mapSelect( mockSelect );
		} );

		const { result } = renderHook( () =>
			useIsBlockOrDescendantSelected( testClientId ),
		);

		expect( result.current ).toBe( false );
	} );

	it( 'should return false when selected block is a sibling', () => {
		const siblingBlockId = 'sibling-block-id';

		useSelect.mockImplementation( ( mapSelect ) => {
			const mockSelect = ( store ) => {
				if ( 'core/block-editor' === store ) {
					return {
						getSelectedBlockClientId: () => siblingBlockId,
						getBlockParents: () => [ 'shared-parent-id' ],
					};
				}
				return {};
			};
			return mapSelect( mockSelect );
		} );

		const { result } = renderHook( () =>
			useIsBlockOrDescendantSelected( testClientId ),
		);

		expect( result.current ).toBe( false );
	} );

	it( 'should return true when a deeply nested child is selected', () => {
		const deeplyNestedChildId = 'deeply-nested-child-id';

		useSelect.mockImplementation( ( mapSelect ) => {
			const mockSelect = ( store ) => {
				if ( 'core/block-editor' === store ) {
					return {
						getSelectedBlockClientId: () => deeplyNestedChildId,
						getBlockParents: () => [
							'immediate-parent',
							'grandparent',
							testClientId,
							'root-parent',
						],
					};
				}
				return {};
			};
			return mapSelect( mockSelect );
		} );

		const { result } = renderHook( () =>
			useIsBlockOrDescendantSelected( testClientId ),
		);

		expect( result.current ).toBe( true );
	} );
} );

describe( 'getSelectedItemReset', () => {
	const items = ( count ) =>
		Array.from( { length: count }, ( _, index ) => ( {
			attributes: { text: `Item ${ index + 1 }` },
		} ) );

	it( 'returns null when select mode is disabled', () => {
		expect(
			getSelectedItemReset( false, items( 3 ), 5, 'Dropdown' ),
		).toBeNull();
	} );

	it( 'returns null when the selected index still points at a valid item', () => {
		expect(
			getSelectedItemReset( true, items( 3 ), 2, 'Dropdown' ),
		).toBeNull();
	} );

	it( 'falls back to the first item when the selected item was removed but others remain', () => {
		expect(
			getSelectedItemReset( true, items( 3 ), 4, 'Dropdown' ),
		).toEqual( { selectedIndex: 0 } );
	} );

	it( 'falls back to the first item when the selected index is negative', () => {
		expect(
			getSelectedItemReset( true, items( 3 ), -1, 'Dropdown' ),
		).toEqual( { selectedIndex: 0 } );
	} );

	it( 'switches select mode off and resets the label when all items are removed', () => {
		expect( getSelectedItemReset( true, [], 2, 'Dropdown' ) ).toEqual( {
			actAsSelect: false,
			selectedIndex: 0,
			label: 'Dropdown',
		} );
	} );

	it( 'treats a non-array innerBlocks value as an empty dropdown', () => {
		expect(
			getSelectedItemReset( true, undefined, 0, 'Dropdown' ),
		).toEqual( {
			actAsSelect: false,
			selectedIndex: 0,
			label: 'Dropdown',
		} );
	} );
} );

describe( 'getColor', () => {
	const fallback = '#123456';

	it.each( [
		'#abc',
		'#AABBCC',
		'#aabbcc80',
		'transparent',
		'currentColor',
		'rgb(1, 2, 3)',
		'rgba(1,2,3,0.5)',
		'hsl(120deg 50% 50% / 50%)',
		'oklch(0.7 0.1 200)',
		'var(--wp--preset--color--accent-1)',
		'var(--wp--preset--color--accent, #fff)',
		'color-mix(in srgb, var(--wp--preset--color--base) 20%, transparent)',
	] )( 'keeps the color %s', ( color ) => {
		expect( getColor( color, fallback ) ).toBe( color );
	} );

	it.each( [
		[ 'empty', '' ],
		[ 'missing', undefined ],
		[ 'not text', [ '#abc' ] ],
		[ 'second declaration', 'red; outline: 1px solid red' ],
		[ 'closes the rule', 'red;} .probe { outline: 1px solid red' ],
		[ 'declaration in a color', 'rgb(1, 2, 3); outline: 1px solid red' ],
		[ 'open parenthesis', 'rgb(1, 2, 3' ],
		[ 'extra parenthesis', 'rgb(1, 2, 3))' ],
		[ 'second group', 'rgb(1, 2, 3)(4)' ],
		[ 'no closing parenthesis at the end', 'rgb(1, 2, 3) red' ],
		[ 'comment', 'rgb(1, 2, 3 /* )' ],
		[ 'unclosed comment', 'red /*' ],
		[ 'other function', 'url(probe.png)' ],
		[ 'url in a fallback', 'var(--x, URL(probe.png))' ],
		[ 'trailing line break', '#aabbcc\n' ],
		[ 'non-breaking space', 'rgb(1,\u00a02, 3)' ],
	] )( 'gives the fallback for %s', ( name, color ) => {
		expect( getColor( color, fallback ) ).toBe( fallback );
	} );
} );

describe( 'getDropdownId', () => {
	it.each( [
		[ 'dropdown-1a_B', 'dropdown-1a_B' ],
		[ 'menu { } .probe', 'menuprobe' ],
		[ [ 'menu' ], '' ],
		[ undefined, '' ],
	] )( 'reduces %p to %p', ( id, expected ) => {
		expect( getDropdownId( id ) ).toBe( expected );
	} );
} );

describe( 'getItemPadding', () => {
	const sides = ( top, right, bottom, left ) => ( {
		top,
		right,
		bottom,
		left,
	} );

	it.each( [
		[ 'missing', undefined, sides( 8, 8, 8, 8 ) ],
		[ 'null', null, sides( 8, 8, 8, 8 ) ],
		[ 'text', '8px', sides( 8, 8, 8, 8 ) ],
		[ 'a number', 4, sides( 8, 8, 8, 8 ) ],
		[
			'every side',
			{ top: 1, right: '2px', bottom: 3.5, left: '4' },
			sides( 1, 2, 3, 4 ),
		],
		[
			'missing and odd sides',
			{ top: 4, right: [ 5 ], bottom: 'abc', left: null },
			sides( 4, 0, 0, 0 ),
		],
		[
			'numbers PHP reads the same way',
			{ top: '1e3', right: ' 4px', bottom: -3.5, left: '1e999' },
			sides( 1000, 4, -3, 0 ),
		],
	] )( 'reads padding that is %s', ( name, itemPadding, expected ) => {
		expect( getItemPadding( itemPadding ) ).toEqual( expected );
	} );
} );

describe( 'getDropdownStyles', () => {
	const bad = 'red;} body { outline: 1px solid red';

	it( 'prints checked values for every setting', () => {
		const styles = getDropdownStyles( {
			dropdownId: 'menu {} .probe',
			itemPadding: { top: 1, right: 2, bottom: 3, left: 4 },
			itemTextColor: '#111111',
			itemBgColor: 'var(--wp--preset--color--base)',
			itemHoverTextColor: 'rgba(1, 2, 3, 0.5)',
			itemHoverBgColor: '#222222',
			itemDividerColor: '#333333',
			itemDividerThickness: 0,
		} );

		expect( styles ).toContain( '#menuprobe .wp-block-gatherpress-dropdown-item {' );
		expect( styles ).toContain( 'padding: 1px 2px 3px 4px;' );
		expect( styles ).toContain( 'color: #111111;' );
		expect( styles ).toContain( 'background-color: var(--wp--preset--color--base);' );
		expect( styles ).toContain( 'color: rgba(1, 2, 3, 0.5);' );
		expect( styles ).toContain( 'background-color: #222222;' );
		expect( styles ).toContain( 'border-top: 0px solid #333333;' );
	} );

	it.each( [
		[ 'null', null, 1 ],
		[ 'text', '2.9px', 2 ],
		[ 'a list', [ 3 ], 0 ],
	] )( 'reads a divider thickness that is %s', ( name, thickness, pixels ) => {
		expect(
			getDropdownStyles( { itemDividerThickness: thickness } ),
		).toContain( `border-top: ${ pixels }px solid transparent;` );
	} );

	it( 'gives defaults when settings are missing', () => {
		const styles = getDropdownStyles( {} );

		expect( styles ).toContain( 'padding: 8px 8px 8px 8px;' );
		expect( styles ).toContain( 'color: inherit;' );
		expect( styles ).toContain( 'background-color: transparent;' );
		expect( styles ).toContain( 'border-top: 1px solid transparent;' );
	} );

	it( 'lets no setting add a CSS rule or declaration', () => {
		const styles = getDropdownStyles( {
			dropdownId: 'menu {} .probe',
			itemPadding: { top: bad },
			itemTextColor: bad,
			itemBgColor: bad,
			itemHoverTextColor: bad,
			itemHoverBgColor: bad,
			itemDividerColor: bad,
			itemDividerThickness: bad,
		} );

		expect( styles ).not.toContain( 'outline' );
		expect( styles ).not.toContain( 'body' );
		expect( styles ).not.toContain( '.probe' );
		expect( styles ).toContain( '#menuprobe .wp-block-gatherpress-dropdown-item {' );
		expect( styles ).toContain( 'border-top: 0px solid transparent;' );
	} );
} );

describe( 'needsNewDropdownId', () => {
	it.each( [
		[ undefined, true ],
		[ '', true ],
		[ '{}', true ],
		[ '1menu', true ],
		[ [ 'menu' ], true ],
		[ '-1menu', true ],
		[ 'dropdown-1a2b', false ],
		[ '_menu', false ],
		[ '-menu', false ],
		[ '--menu', false ],
		[ 'menu {} .probe', false ],
	] )( 'for %p gives %p', ( id, expected ) => {
		expect( needsNewDropdownId( id ) ).toBe( expected );
	} );
} );
