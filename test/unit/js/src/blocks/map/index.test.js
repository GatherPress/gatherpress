/**
 * External dependencies
 */
import { describe, expect, it, jest } from '@jest/globals';

/**
 * WordPress dependencies
 */
import { registerBlockType } from '@wordpress/blocks';

/**
 * Internal dependencies
 */
import metadata from '@src/blocks/map/block.json';

const mockReplaceBlocks = jest.fn();
const mockMarkNotPersistent = jest.fn();
let mockCanReplace = true;
let mockDispatch = {};

jest.mock( '@wordpress/blocks', () => ( {
	createBlock: jest.fn( ( name, attributes ) => ( { name, attributes } ) ),
	registerBlockType: jest.fn(),
} ) );

jest.mock( '@wordpress/block-editor', () => ( { store: 'core/block-editor' } ) );

jest.mock( '@wordpress/data', () => ( {
	useDispatch: () => mockDispatch,
	useSelect: ( selector ) =>
		selector( () => ( {
			canInsertBlockType: ( name, root ) =>
				mockCanReplace && 'gatherpress/map' === name && 'root' === root,
			getBlockRootClientId: () => 'root',
		} ) ),
} ) );

// Effects run as soon as the component renders.
jest.mock( '@wordpress/element', () => ( { useEffect: ( effect ) => effect() } ) );

jest.mock( 'leaflet/dist/leaflet.css', () => ( {} ), { virtual: true } );
jest.mock( 'leaflet-gesture-handling/dist/leaflet-gesture-handling.css', () => ( {} ), { virtual: true } );
const mockEdit = () => null;

jest.mock( '@src/blocks/map/edit', () => mockEdit );
jest.mock( '@src/blocks/map/style.scss', () => ( {} ), { virtual: true } );

require( '@src/blocks/map' );

describe( 'Map registration', () => {
	it( 'registers the Map block, named after what it shows', () => {
		expect( registerBlockType ).toHaveBeenCalledWith( 'gatherpress/map', expect.any( Object ) );
		expect( metadata.title ).toBe( 'Map' );

		// The variations only name the block, so the inserter offers the one Map block.
		expect( metadata.variations ).toEqual( [
			expect.objectContaining( {
				name: 'venue',
				title: 'Venue Map',
				attributes: { showQueryEvents: false },
				isActive: [ 'showQueryEvents' ],
				scope: [ 'block' ],
			} ),
			expect.objectContaining( {
				name: 'query-events',
				title: 'Query Loop Map',
				attributes: { showQueryEvents: true },
				isActive: [ 'showQueryEvents' ],
				scope: [ 'block' ],
			} ),
		] );
	} );

	it( 'keeps the old Venue Map block, turning into the Map block when opened', () => {
		const [ , settings ] = registerBlockType.mock.calls.find(
			( [ name ] ) => 'gatherpress/venue-map' === name,
		);

		// Its attributes, with the site's map defaults, and its hidden inserter
		// entry come from the server registration.
		expect( settings ).not.toHaveProperty( 'attributes' );
		expect( settings ).not.toHaveProperty( 'supports' );
		expect( settings.save() ).toBeNull();

		const props = { clientId: 'old', attributes: { zoom: 12 } };

		mockDispatch = {
			replaceBlocks: mockReplaceBlocks,
			__unstableMarkNextChangeAsNotPersistent: mockMarkNotPersistent,
		};

		const element = settings.edit( props );

		expect( mockMarkNotPersistent ).toHaveBeenCalledTimes( 1 );
		expect( mockReplaceBlocks ).toHaveBeenCalledWith( 'old', {
			name: 'gatherpress/map',
			attributes: { zoom: 12 },
		} );
		expect( element.type ).toBe( mockEdit );
		expect( element.props ).toEqual( props );

		// Without the undo marker, it still replaces.
		mockDispatch = { replaceBlocks: mockReplaceBlocks };
		settings.edit( props );

		expect( mockReplaceBlocks ).toHaveBeenCalledTimes( 2 );

		// Where the editor won't take the Map block, it keeps the old one and shows
		// the map, and leaves the next edit its undo step.
		mockCanReplace = false;
		mockDispatch = {
			replaceBlocks: mockReplaceBlocks,
			__unstableMarkNextChangeAsNotPersistent: mockMarkNotPersistent,
		};

		expect( settings.edit( props ).type ).toBe( mockEdit );
		expect( mockReplaceBlocks ).toHaveBeenCalledTimes( 2 );
		expect( mockMarkNotPersistent ).toHaveBeenCalledTimes( 1 );
	} );
} );
