/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { act, fireEvent, render, screen } from '@testing-library/react';

const mockPolling = jest.fn();
const mockSettings = {};
let mockEditor;
let mockSealed;
let mockTemplate;
let mockEditsVenue;
let mockResize;
let mockVenue;

jest.mock( '@wordpress/block-editor', () => ( {
	BlockControls: ( { children } ) => <div>{ children }</div>,
	InspectorControls: ( { children } ) => <aside>{ children }</aside>,
	useBlockProps: () => ( {} ),
} ) );
jest.mock( '@wordpress/components', () => {
	const Input = ( { label, value, onChange } ) => (
		<input aria-label={ label } value={ value } onChange={ ( event ) => onChange( event.target.value ) } />
	);

	return {
		Dropdown: ( { renderToggle, renderContent } ) => (
			<>
				{ renderToggle( { isOpen: true, onToggle: () => {} } ) }
				{ renderContent() }
			</>
		),
		PanelBody: ( { children } ) => children,
		RangeControl: Input,
		ResizableBox: ( { children, onResizeStop, size } ) => {
			mockResize = ( height ) => onResizeStop( null, 'bottom', null, { height } );

			return <div data-testid="box" data-height={ size.height }>{ children }</div>;
		},
		SelectControl: ( { label, value, options, onChange } ) => (
			<select aria-label={ label } value={ value } onChange={ ( event ) => onChange( event.target.value ) }>
				{ options.map( ( option ) => <option key={ option.value } value={ option.value }>{ option.label }</option> ) }
			</select>
		),
		TextControl: Input,
		ToggleControl: ( { label, checked, onChange } ) => (
			<input type="checkbox" aria-label={ label } checked={ checked } onChange={ () => onChange( ! checked ) } />
		),
		ToolbarButton: ( { title, isActive } ) => <button aria-pressed={ isActive }>{ title }</button>,
		ToolbarGroup: ( { children } ) => children,
		__experimentalToolsPanelItem: ( { label, hasValue, onDeselect, resetAllFilter, children } ) => (
			<fieldset data-testid={ label } data-changed={ hasValue() } data-reset={ JSON.stringify( resetAllFilter( { zoom: 9 } ) ) }>
				<button onClick={ onDeselect }>{ `Reset ${ label }` }</button>
				{ children }
			</fieldset>
		),
	};
} );
jest.mock( '@wordpress/icons', () => ( { Icon: () => <i data-testid="icon" /> } ) );
jest.mock( '@wordpress/data', () => {
	const stores = {
		'core/editor': () => mockEditor,
		core: () => ( { getEditedEntityRecord: () => mockVenue } ),
		'core/block-editor': () => ( {
			getBlockParentsByBlockName: () => ( mockSealed ? [ 'outer', 'venue' ] : [] ),
			getBlockRootClientId: () => 'venue',
			getBlockName: () => 'gatherpress/venue',
		} ),
		'gatherpress/venue': () => ( {
			getVenueLatitude: () => mockEditor.latitude,
			getVenueLongitude: () => mockEditor.longitude,
		} ),
	};

	return {
		useDispatch: () => ( {} ),
		useSelect: ( callback ) => callback( ( name ) => stores[ name ]() ),
	};
} );
jest.mock( '@src/helpers/editor', () => ( { isInFSETemplate: () => mockTemplate } ) );
jest.mock( '@src/helpers/editor-settings', () => ( { getFromConfig: () => '', getFromSettings: ( key ) => mockSettings[ key ] } ) );
jest.mock( '@src/helpers/venue', () => ( { isVenuePostType: () => mockEditsVenue } ) );
jest.mock( '@src/supports/block-guard', () => ( { useIsBlockSealed: ( id ) => 'venue' === id } ) );
jest.mock( '@src/blocks/map/mount', () => ( { mountMap: () => {} } ) );
jest.mock( '@src/components/MapEmbed', () => ( { latitude, longitude, location } ) => (
	<p>{ [ 'Map', latitude, longitude, location ].join( '|' ) }</p>
) );
jest.mock( '@src/blocks/map/helpers', () => ( {
	...jest.requireActual( '@src/blocks/map/helpers' ),
	RegenerateMapButton: ( { label = 'Regenerate map', disabled = false } ) => <button disabled={ disabled }>{ label }</button>,
	usePlaceholderPolling: ( options ) => mockPolling( options ),
} ) );

/**
 * WordPress dependencies
 */
import { useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import Edit from '@src/blocks/map/edit';
import metadata from '@src/blocks/map/block.json';

const defaults = Object.fromEntries(
	Object.entries( metadata.attributes ).map( ( [ name, attribute ] ) => [ name, attribute.default ] ),
);
const hall = { gatherpress_address: '1 Main Street', gatherpress_latitude: '52.5', gatherpress_longitude: '13.4' };
const image = { osm: { '16x600x300xroadmap': { url: 'https://example.test/map.png' } } };

describe( 'Map Edit controls', () => {
	let saved;

	const MapBlock = ( { initial, context } ) => {
		const [ attributes, setAttributes ] = useState( { ...defaults, ...initial } );

		saved = attributes;

		return (
			<Edit
				attributes={ attributes }
				setAttributes={ ( next ) => setAttributes( ( current ) => ( { ...current, ...next } ) ) }
				clientId="map"
				context={ context }
			/>
		);
	};
	const renderMap = ( initial = {}, context = { postId: 7, postType: 'gatherpress_venue' } ) =>
		render( <MapBlock initial={ initial } context={ context } /> );
	const change = ( label, value ) => fireEvent.change( screen.getByLabelText( label ), { target: { value } } );
	const map = () => document.querySelector( '.gatherpress-map' );

	beforeEach( () => {
		mockPolling.mockClear();
		Object.keys( mockSettings ).forEach( ( key ) => delete mockSettings[ key ] );
		mockEditor = {
			getCurrentPostId: () => 1,
			getCurrentPostType: () => 'gatherpress_event',
			latitude: null,
			longitude: null,
		};
		mockSealed = false;
		mockTemplate = false;
		mockEditsVenue = false;
		mockVenue = { title: 'Hall', meta: { ...hall, gatherpress_static_map: image } };
	} );

	it( 'saves how it shows the map', () => {
		renderMap();
		expect( map().textContent ).toBe( 'Map|52.5|13.4|1 Main Street' );

		change( 'Zoom level', '9' );
		change( 'Render mode', 'static' );
		expect( saved ).toMatchObject( { zoom: '9', renderMode: 'static' } );
	} );

	it( 'shows the venue of a context without a post type', () => {
		renderMap( {}, { postId: 7 } );

		expect( map().textContent ).toBe( 'Map|52.5|13.4|1 Main Street' );
	} );

	it( 'saves the type of a Google map', () => {
		mockSettings.mapPlatform = 'google';
		renderMap();
		change( 'Map type', 'satellite' );

		expect( saved.type ).toBe( 'satellite' );
	} );

	it( 'saves its shape, and a preset takes the place of a height', () => {
		renderMap( { style: { dimensions: { height: '400px', minHeight: '1px' } } } );
		const panel = () => screen.getByTestId( 'Aspect ratio' ).dataset;

		expect( panel().changed ).toBe( 'false' );
		expect( map().style.height ).toBe( '100%' );

		change( 'Aspect ratio', '1/1' );
		expect( saved ).toMatchObject( { aspectRatio: '1/1', style: { dimensions: { minHeight: '1px' } } } );
		expect( saved.style.dimensions ).not.toHaveProperty( 'height' );
		expect( panel().changed ).toBe( 'true' );
		expect( JSON.parse( panel().reset ) ).toEqual( { zoom: 9, aspectRatio: '2/1' } );

		change( 'Aspect ratio', 'custom' );
		expect( saved.aspectRatio ).toBe( '' );
		change( 'Custom aspect ratio', '5/4' );
		expect( saved.aspectRatio ).toBe( '5/4' );

		fireEvent.click( screen.getByText( 'Reset Aspect ratio' ) );
		expect( saved.aspectRatio ).toBe( '2/1' );
	} );

	it( 'keeps a height dragged past its limits within them', () => {
		renderMap();

		act( () => mockResize( -1000 ) );
		expect( saved.style.dimensions.height ).toBe( '100px' );
		expect( screen.getByTestId( 'box' ).dataset.height ).toBe( '100' );

		act( () => mockResize( 9000 ) );
		expect( saved.style.dimensions.height ).toBe( '4000px' );
	} );

	it( 'has no resize handle while its Venue block is sealed', () => {
		mockSealed = true;
		mockSettings.mapHeight = '250';
		const { unmount } = renderMap();

		expect( screen.queryByTestId( 'box' ) ).toBeNull();
		expect( map().style.height ).toBe( '250px' );
		unmount();

		mockSettings.mapHeight = '';
		renderMap( { style: { dimensions: { height: '20rem' } } } );
		expect( map().style.height ).toBe( '20rem' );
	} );

	describe( 'with a static image', () => {
		const renderStatic = ( initial, context ) => renderMap( { renderMode: 'static', ...initial }, context );
		const img = () => document.querySelector( 'img' );

		it( 'shows the image of the map, which can be made again', () => {
			renderStatic();

			expect( img().src ).toBe( 'https://example.test/map.png' );
			expect( img().alt ).toBe( 'Map of 1 Main Street' );
			expect( screen.getByText( 'Regenerate map' ).disabled ).toBe( false );
			expect( mockPolling.mock.lastCall[ 0 ] ).toMatchObject( { active: false, combo: null } );
		} );

		it( 'names an image left from before the address was removed', () => {
			mockVenue.meta.gatherpress_address = '';
			renderStatic();

			expect( img().alt ).toBe( 'Venue map' );
			expect( screen.getByText( 'Regenerate map' ).disabled ).toBe( true );
		} );

		it( "saves how the image fills its space, starting from the site's choice", () => {
			mockSettings.mapScale = 'contain';
			renderStatic( { scale: 'stretch' } );
			const panel = () => screen.getByTestId( 'Scale' ).dataset;

			expect( img().style.objectFit ).toBe( 'contain' );

			change( 'Scale', 'fill' );
			expect( img().style.objectFit ).toBe( 'fill' );
			expect( panel().changed ).toBe( 'true' );
			expect( JSON.parse( panel().reset ) ).toEqual( { zoom: 9, scale: 'contain' } );

			fireEvent.click( screen.getByText( 'Reset Scale' ) );
			expect( saved.scale ).toBe( 'contain' );
			expect( panel().changed ).toBe( 'false' );
		} );

		it( "uses the site's choice for a block without its own", () => {
			renderStatic( { scale: undefined } );

			expect( screen.getByTestId( 'Scale' ).dataset.changed ).toBe( 'false' );
			expect( screen.getByLabelText( 'Scale' ).value ).toBe( 'cover' );
		} );

		it( "links to the site's map service, without saving where one venue is", () => {
			renderStatic( { linkDestination: 'custom', href: 'https://example.test/' } );
			const button = () => screen.getByText( 'Link' ).getAttribute( 'aria-pressed' );

			expect( button() ).toBe( 'true' );
			expect( Array.from( screen.getByLabelText( 'Link to' ).options, ( { value } ) => value ) ).toEqual( [ 'none', 'openstreetmap', 'custom' ] );

			change( 'Link to', 'openstreetmap' );
			expect( saved ).toMatchObject( { linkDestination: 'openstreetmap', href: '' } );
			expect( button() ).toBe( 'true' );
			expect( screen.queryByLabelText( 'Link URL' ) ).toBeNull();

			change( 'Link to', 'none' );
			expect( button() ).toBe( 'false' );
			expect( screen.queryByLabelText( 'Link rel' ) ).toBeNull();
		} );

		it( 'offers Google Maps on a site that uses it', () => {
			mockSettings.mapPlatform = 'google';
			renderStatic();

			expect( Array.from( screen.getByLabelText( 'Link to' ).options, ( { value } ) => value ) ).toEqual( [ 'none', 'google', 'custom' ] );
		} );

		it( 'links to a custom URL', () => {
			renderStatic( { linkDestination: 'custom' } );
			expect( screen.getByText( 'Link' ).getAttribute( 'aria-pressed' ) ).toBe( 'false' );

			change( 'Link URL', 'https://example.test/' );
			change( 'Link rel', 'nofollow' );
			fireEvent.click( screen.getByLabelText( 'Open in new tab' ) );
			expect( saved ).toMatchObject( { href: 'https://example.test/', rel: 'nofollow', linkTarget: '_blank' } );

			fireEvent.click( screen.getByLabelText( 'Open in new tab' ) );
			expect( saved.linkTarget ).toBe( '' );
		} );

		it( 'offers to make the image while there is none, and waits for it', () => {
			mockVenue.meta.gatherpress_static_map = undefined;
			renderStatic( { type: '' } );

			expect( screen.getByText( 'Generate map' ) ).toBeTruthy();
			expect( mockPolling.mock.lastCall[ 0 ] ).toMatchObject( {
				active: true,
				venuePostId: 7,
				combo: { key: '16x600x300xroadmap', mapType: 'roadmap' },
			} );
		} );

		it( 'asks for an address, or shows a pin in a template, where there is no venue', () => {
			const { unmount } = renderStatic( {}, {} );
			expect( map().textContent ).toBe( 'Add an address to generate the map.' );
			unmount();

			mockTemplate = true;
			renderStatic( {}, {} );
			expect( screen.getByTestId( 'icon' ) ).toBeTruthy();
			expect( map().textContent ).toBe( '' );
		} );
	} );

	describe( "in the venue's own editor", () => {
		const editVenue = ( meta, saves ) => {
			mockEditsVenue = true;
			mockEditor = {
				...mockEditor,
				getCurrentPostId: () => 7,
				getCurrentPostType: () => 'gatherpress_venue',
				getCurrentPost: () => ( { meta: saves } ),
				getEditedPostAttribute: ( name ) => ( { meta, title: 'Hall' } )[ name ],
			};
		};

		it( 'asks to save a changed address or place first', () => {
			[
				{ gatherpress_address: '2 Main Street' },
				{ gatherpress_latitude: '1' },
				{ gatherpress_longitude: '1' },
			].forEach( ( edit ) => {
				editVenue( { ...hall, ...edit }, hall );
				const { unmount } = renderMap( { renderMode: 'static' }, {} );

				expect( map().textContent ).toBe( 'Save the venue first.' );
				unmount();
			} );

			editVenue( hall, {} );
			renderMap( { renderMode: 'static' }, {} );
			expect( map().textContent ).toBe( 'Save the venue first.' );
		} );

		it( 'asks to save a venue whose place was removed first', () => {
			editVenue( { gatherpress_address: '1 Main Street' }, hall );
			renderMap( { renderMode: 'static' }, {} );

			expect( map().textContent ).toBe( 'Save the venue first.' );
		} );

		it( 'shows the saved image while nothing changed', () => {
			mockVenue = undefined;
			editVenue( { ...hall, gatherpress_static_map: image }, hall );
			renderMap( { renderMode: 'static' }, {} );

			expect( document.querySelector( 'img' ).src ).toBe( 'https://example.test/map.png' );
		} );

		it( 'follows the place as it is looked up', () => {
			editVenue( hall, hall );
			Object.assign( mockEditor, { latitude: 48.8, longitude: 2.3 } );
			renderMap( {}, {} );

			expect( map().textContent ).toBe( 'Map|48.8|2.3|1 Main Street' );
		} );
	} );
} );
