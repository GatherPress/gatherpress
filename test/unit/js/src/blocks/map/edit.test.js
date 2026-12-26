/**
 * External dependencies
 */
import {
	afterEach,
	beforeEach,
	describe,
	expect,
	it,
	jest,
} from '@jest/globals';
import { act, render } from '@testing-library/react';

/**
 * Mocks
 */

// Verify that the useSelect selector returns stable object references for
// venueMeta, savedVenueMeta, and staticMapDescriptors across repeated calls
// with the same state. Unstable references trigger Gutenberg's "Non-equal
// value keys" warning and cause unnecessary re-renders (issue #1735).

// Capture the venue-state selector from the Edit block's first useSelect call
// so we can invoke it directly in tests.
let capturedVenueStateSelector = null;

// Capture the latest props handed to the mocked ResizableBox so tests can
// drive its resize callbacks with crafted elements.
let capturedResizableProps = null;

// Capture every SelectControl render so tests can inspect the Map type
// control's option list under different render-mode / API-key combos.
let mockSelectControlProps = [];

// The props of the latest RangeControl render, so the zoom callback can be called.
let mockRangeControlProps = null;

// A minimal select mock that puts the block into the early-bail path:
// effectiveVenuePostId === 0 because both context.postId and
// core/editor.getCurrentPostId() return falsy values.
const noVenueMockSelect = ( storeName ) => {
	switch ( storeName ) {
		case 'core/editor':
			return {
				getCurrentPostId: () => 0,
				getCurrentPostType: () => '',
				getEditedPostAttribute: () => null,
				getCurrentPost: () => null,
			};
		case 'core':
			return { getEditedEntityRecord: () => null };
		case 'core/block-editor':
			return { getBlockParentsByBlockName: () => [] };
		case 'gatherpress/venue':
			return {
				getVenueLatitude: () => null,
				getVenueLongitude: () => null,
			};
		default:
			return {};
	}
};

// The select the mocked useSelect hands to selectors. Tests may swap it.
let mockSelect = noVenueMockSelect;

// The props of the latest MapEmbed render.
let mockMapEmbedProps = null;

jest.mock( '@wordpress/data', () => ( {
	useSelect: jest.fn( ( selector ) => {
		const result = selector( mockSelect );
		// Identify the venue-state selector by its return shape.
		if (
			null !== result &&
			'object' === typeof result &&
			'venueMeta' in result
		) {
			capturedVenueStateSelector = selector;
		}
		return result;
	} ),
	useDispatch: jest.fn( () => ( {} ) ),
} ) );

jest.mock( '@wordpress/i18n', () => ( {
	__: ( str ) => str,
} ) );

jest.mock( '@wordpress/element', () => ( {
	useEffect: jest.fn(),
	useRef: jest.requireActual( 'react' ).useRef,
	useState: jest.requireActual( 'react' ).useState,
} ) );

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

jest.mock( '@src/blocks/map/mount', () => ( { mountMap: jest.fn() } ) );

jest.mock( '@wordpress/block-editor', () => ( {
	BlockControls: ( { children } ) => <div>{ children }</div>,
	InspectorControls: ( { children } ) => <div>{ children }</div>,
	useBlockProps: jest.fn( () => ( {} ) ),
} ) );

jest.mock( '@wordpress/components', () => ( {
	Dropdown: ( { renderToggle, renderContent } ) => (
		<div>
			{ renderToggle( { isOpen: false, onToggle: () => {} } ) }
			{ renderContent() }
		</div>
	),
	Flex: ( { children } ) => <div>{ children }</div>,
	FlexItem: ( { children } ) => <div>{ children }</div>,
	PanelBody: ( { children } ) => <div>{ children }</div>,
	RangeControl: ( props ) => {
		mockRangeControlProps = props;
		return null;
	},
	ResizableBox: ( props ) => {
		capturedResizableProps = props;
		return (
			<div
				data-testid="resizable-box"
				data-max-width={ String( props.maxWidth ) }
				data-size-width={ String( props.size?.width ) }
				data-margin-left={ String( props.style?.marginLeft ) }
				data-margin-right={ String( props.style?.marginRight ) }
			>
				{ props.children }
			</div>
		);
	},
	SelectControl: ( props ) => {
		mockSelectControlProps.push( props );
		return null;
	},
	TextControl: () => null,
	ToggleControl: () => null,
	ToolbarButton: () => null,
	ToolbarGroup: ( { children } ) => <div>{ children }</div>,
	Icon: () => null,
	__experimentalToolsPanel: ( { children } ) => <div>{ children }</div>,
	__experimentalToolsPanelItem: ( { children } ) => <div>{ children }</div>,
} ) );

jest.mock( '@wordpress/icons', () => ( {
	Icon: () => null,
	link: null,
	mapMarker: null,
} ) );

jest.mock( '@src/helpers/venue', () => ( {
	isVenuePostType: jest.fn( () => false ),
} ) );

jest.mock( '@src/helpers/editor', () => ( {
	isInFSETemplate: jest.fn( () => false ),
} ) );

jest.mock( '@src/helpers/editor-settings', () => ( {
	getFromConfig: jest.fn( () => '' ),
	getFromSettings: jest.fn( () => null ),
} ) );

jest.mock( '@src/components/MapEmbed', () => ( props ) => {
	mockMapEmbedProps = props;
	return null;
} );

jest.mock( '@src/components/GoogleMap', () => ( {
	GOOGLE_KEYLESS_UNSUPPORTED_MAP_TYPE_SLUGS: [ 'hybrid', 'terrain' ],
	GOOGLE_MAP_TYPE_DEFINITIONS: [
		{ slug: 'roadmap', label: 'Roadmap' },
		{ slug: 'satellite', label: 'Satellite' },
		{ slug: 'hybrid', label: 'Hybrid' },
		{ slug: 'terrain', label: 'Terrain' },
	],
	toMapsEmbedApiMapType: jest.fn( ( type ) => {
		if ( 'hybrid' === type || 'satellite' === type ) {
			return 'satellite';
		}
		return 'roadmap';
	} ),
} ) );

jest.mock( '@src/supports/block-guard', () => ( {
	useIsBlockSealed: jest.fn( () => false ),
} ) );

jest.mock( '@src/blocks/map/helpers', () => ( {
	RegenerateMapButton: () => null,
	buildComboKey: jest.fn(
		( zoom, width, height, mapType = 'roadmap' ) =>
			`${ zoom }x${ width }x${ height }x${ mapType || 'roadmap' }`,
	),
	parseAspectRatio: jest.fn( () => false ),
	pickDescriptorForCombo: jest.fn( () => undefined ),
	resolveDimensions: jest.fn( () => ( { width: 800, height: 400 } ) ),
	usePlaceholderPolling: jest.fn(),
	// Pure attribute readers — use the real implementations so the mocked
	// Edit derives dimensions exactly like production code.
	parsePxDimension: jest.requireActual( '@src/blocks/map/helpers' )
		.parsePxDimension,
	getDimensionValue: jest.requireActual( '@src/blocks/map/helpers' )
		.getDimensionValue,
} ) );

/**
 * Internal dependencies
 */
import { useEffect as mockedUseEffect } from '@wordpress/element';
import Edit from '@src/blocks/map/edit';
import { getFromSettings } from '@src/helpers/editor-settings';
import { useDispatch } from '@wordpress/data';
import apiFetch from '@wordpress/api-fetch';
import { mountMap } from '@src/blocks/map/mount';
import { isVenuePostType } from '@src/helpers/venue';

const DEFAULT_ATTRIBUTES = {
	zoom: 16,
	type: 'roadmap',
	width: 0,
	height: 300,
	aspectRatio: '2/1',
	scale: 'cover',
	renderMode: 'static',
	align: '',
	href: '',
	linkDestination: 'none',
	linkTarget: '',
	rel: '',
};

describe( 'map Edit useSelect selector stability', () => {
	beforeEach( () => {
		capturedVenueStateSelector = null;
		jest.clearAllMocks();
		// clearAllMocks does not reset mockReturnValue; restore the default
		// so each test starts with isVenuePostType returning false.
		isVenuePostType.mockReturnValue( false );
	} );

	it( 'returns the same venueMeta reference on repeated calls when there is no venue post', () => {
		render(
			<Edit
				attributes={ DEFAULT_ATTRIBUTES }
				setAttributes={ jest.fn() }
				context={ {} }
				clientId=""
			/>,
		);

		expect( capturedVenueStateSelector ).not.toBeNull();

		const result1 = capturedVenueStateSelector( noVenueMockSelect );
		const result2 = capturedVenueStateSelector( noVenueMockSelect );

		expect( result1.venueMeta ).toBe( result2.venueMeta );
	} );

	it( 'returns the same savedVenueMeta reference on repeated calls when there is no venue post', () => {
		render(
			<Edit
				attributes={ DEFAULT_ATTRIBUTES }
				setAttributes={ jest.fn() }
				context={ {} }
				clientId=""
			/>,
		);

		expect( capturedVenueStateSelector ).not.toBeNull();

		const result1 = capturedVenueStateSelector( noVenueMockSelect );
		const result2 = capturedVenueStateSelector( noVenueMockSelect );

		expect( result1.savedVenueMeta ).toBe( result2.savedVenueMeta );
	} );

	it( 'returns the same staticMapDescriptors reference on repeated calls when there is no venue post', () => {
		render(
			<Edit
				attributes={ DEFAULT_ATTRIBUTES }
				setAttributes={ jest.fn() }
				context={ {} }
				clientId=""
			/>,
		);

		expect( capturedVenueStateSelector ).not.toBeNull();

		const result1 = capturedVenueStateSelector( noVenueMockSelect );
		const result2 = capturedVenueStateSelector( noVenueMockSelect );

		expect( result1.staticMapDescriptors ).toBe(
			result2.staticMapDescriptors,
		);
	} );

	it( 'returns the same venueMeta reference when the venue post has null meta', () => {
		const nullMetaSelect = ( storeName ) => {
			switch ( storeName ) {
				case 'core/editor':
					return {
						getCurrentPostId: () => 0,
						getCurrentPostType: () => '',
						getEditedPostAttribute: () => null,
						getCurrentPost: () => null,
					};
				case 'core':
					return {
						// Venue post exists but has no meta.
						getEditedEntityRecord: () => ( {
							id: 99,
							meta: null,
						} ),
					};
				case 'core/block-editor':
					return { getBlockParentsByBlockName: () => [] };
				case 'gatherpress/venue':
					return {
						getVenueLatitude: () => null,
						getVenueLongitude: () => null,
					};
				default:
					return {};
			}
		};

		// Render with a context.postId to bypass the early bail.
		render(
			<Edit
				attributes={ DEFAULT_ATTRIBUTES }
				setAttributes={ jest.fn() }
				context={ { postId: 99, postType: 'gatherpress_venue' } }
				clientId=""
			/>,
		);

		expect( capturedVenueStateSelector ).not.toBeNull();

		const result1 = capturedVenueStateSelector( nullMetaSelect );
		const result2 = capturedVenueStateSelector( nullMetaSelect );

		expect( result1.venueMeta ).toBe( result2.venueMeta );
	} );

	it( 'returns the same staticMapDescriptors reference when the venue post has no static map meta', () => {
		const noMapSelect = ( storeName ) => {
			switch ( storeName ) {
				case 'core/editor':
					return {
						getCurrentPostId: () => 0,
						getCurrentPostType: () => '',
						getEditedPostAttribute: () => null,
						getCurrentPost: () => null,
					};
				case 'core':
					return {
						// Venue post with meta but no gatherpress_static_map key.
						getEditedEntityRecord: () => ( {
							id: 99,
							meta: { gatherpress_address: '123 Main St' },
						} ),
					};
				case 'core/block-editor':
					return { getBlockParentsByBlockName: () => [] };
				case 'gatherpress/venue':
					return {
						getVenueLatitude: () => null,
						getVenueLongitude: () => null,
					};
				default:
					return {};
			}
		};

		render(
			<Edit
				attributes={ DEFAULT_ATTRIBUTES }
				setAttributes={ jest.fn() }
				context={ { postId: 99, postType: 'gatherpress_venue' } }
				clientId=""
			/>,
		);

		expect( capturedVenueStateSelector ).not.toBeNull();

		const result1 = capturedVenueStateSelector( noMapSelect );
		const result2 = capturedVenueStateSelector( noMapSelect );

		expect( result1.staticMapDescriptors ).toBe(
			result2.staticMapDescriptors,
		);
	} );

	it( 'returns stable savedVenueMeta and staticMapDescriptors references in the isEditing branch', () => {
		// Trigger the isEditing path: getCurrentPostId() matches context.postId
		// and isVenuePostType() returns true.
		isVenuePostType.mockReturnValue( true );

		const editingSelect = ( storeName ) => {
			switch ( storeName ) {
				case 'core/editor':
					return {
						getCurrentPostId: () => 42,
						getCurrentPostType: () => 'gatherpress_venue',
						// Null meta and null post ensure the || EMPTY_META and
						// || EMPTY_STATIC_MAP_DESCRIPTORS fallbacks are exercised.
						getEditedPostAttribute: () => null,
						getCurrentPost: () => null,
					};
				case 'core':
					return { getEditedEntityRecord: () => null };
				case 'core/block-editor':
					return { getBlockParentsByBlockName: () => [] };
				case 'gatherpress/venue':
					return {
						getVenueLatitude: () => null,
						getVenueLongitude: () => null,
					};
				default:
					return {};
			}
		};

		render(
			<Edit
				attributes={ DEFAULT_ATTRIBUTES }
				setAttributes={ jest.fn() }
				context={ { postId: 42, postType: 'gatherpress_venue' } }
				clientId=""
			/>,
		);

		expect( capturedVenueStateSelector ).not.toBeNull();

		const result1 = capturedVenueStateSelector( editingSelect );
		const result2 = capturedVenueStateSelector( editingSelect );

		expect( result1.savedVenueMeta ).toBe( result2.savedVenueMeta );
		expect( result1.staticMapDescriptors ).toBe(
			result2.staticMapDescriptors,
		);
	} );
} );

describe( 'map Edit venue name for the map marker', () => {
	/**
	 * Builds a select mock for a venue with the given title.
	 *
	 * @param {number}      currentPostId The post open in the editor.
	 * @param {string|null} title         The venue title both stores report.
	 *
	 * @return {Function} The select mock.
	 */
	const titleSelect = ( currentPostId, title ) => ( storeName ) => {
		switch ( storeName ) {
			case 'core/editor':
				return {
					getCurrentPostId: () => currentPostId,
					getCurrentPostType: () => 'gatherpress_venue',
					getEditedPostAttribute: ( key ) =>
						'title' === key ? title : null,
					getCurrentPost: () => null,
				};
			case 'core':
				return {
					getEditedEntityRecord: () => ( { id: 99, meta: {}, title } ),
				};
			default:
				return noVenueMockSelect( storeName );
		}
	};

	/**
	 * Renders the interactive map for a venue and returns the marker label
	 * handed to the map.
	 *
	 * @param {boolean}     isEditing     Whether the venue itself is open in the editor.
	 * @param {number}      currentPostId The post open in the editor.
	 * @param {string|null} title         The venue title.
	 *
	 * @return {string} The marker label.
	 */
	const markerLabelFor = ( isEditing, currentPostId, title ) => {
		isVenuePostType.mockReturnValue( isEditing );
		mockSelect = titleSelect( currentPostId, title );
		render(
			<Edit
				attributes={ { ...DEFAULT_ATTRIBUTES, renderMode: 'interactive' } }
				setAttributes={ jest.fn() }
				context={ { postId: 99, postType: 'gatherpress_venue' } }
				clientId=""
			/>,
		);

		return mockMapEmbedProps.markerLabel;
	};

	beforeEach( () => {
		mockMapEmbedProps = null;
		jest.clearAllMocks();
		isVenuePostType.mockReturnValue( false );
	} );

	afterEach( () => {
		mockSelect = noVenueMockSelect;
	} );

	it( 'names the marker after the edited title when the venue itself is open', () => {
		expect( markerLabelFor( true, 99, 'QA Venue Hall' ) ).toBe(
			'QA Venue Hall',
		);
		expect( markerLabelFor( true, 99, null ) ).toBe( '' );
	} );

	it( 'names the marker after the venue record title in a Query Loop or an event', () => {
		expect( markerLabelFor( false, 0, 'QA Venue Hall' ) ).toBe(
			'QA Venue Hall',
		);
		expect( markerLabelFor( false, 0, undefined ) ).toBe( '' );
	} );

	it( 'passes the title as plain text, like the front end', () => {
		expect(
			markerLabelFor( true, 99, '  <em>Hall</em> &amp; Gardens ' ),
		).toBe( 'Hall & Gardens' );
		expect(
			markerLabelFor( false, 0, '<strong>Hall</strong> &amp; Gardens' ),
		).toBe( 'Hall & Gardens' );
	} );

	it( 'passes no name when there is no venue', () => {
		render(
			<Edit
				attributes={ { ...DEFAULT_ATTRIBUTES, renderMode: 'interactive' } }
				setAttributes={ jest.fn() }
				context={ {} }
				clientId=""
			/>,
		);

		expect( mockMapEmbedProps.markerLabel ).toBe( '' );
	} );
} );

describe( 'map Edit Google map type control', () => {
	/**
	 * Settings mock for a Google-platform site.
	 *
	 * @param {string} apiKey Google Maps API key setting value.
	 *
	 * @return {Function} getFromSettings implementation.
	 */
	const googleSettings =
		( apiKey ) =>
			( key ) => {
				if ( 'mapPlatform' === key ) {
					return 'google';
				}
				if ( 'googleMapsApiKey' === key ) {
					return apiKey;
				}
				return null;
			};

	/**
	 * Find the Map type SelectControl captured during the last render.
	 *
	 * @return {Object|undefined} Captured props.
	 */
	const getMapTypeControl = () =>
		mockSelectControlProps.find(
			( props ) => 'Map type' === props.label,
		);

	/**
	 * Invoke every effect registered with the mocked useEffect.
	 *
	 * @return {void}
	 */
	const runEffects = () => {
		const { useEffect } = jest.requireMock( '@wordpress/element' );
		act( () => {
			useEffect.mock.calls.forEach( ( [ callback ] ) => callback() );
		} );
	};

	beforeEach( () => {
		mockSelectControlProps = [];
		jest.clearAllMocks();
		isVenuePostType.mockReturnValue( false );
	} );

	it( 'offers only roadmap and satellite for keyless interactive maps', () => {
		getFromSettings.mockImplementation( googleSettings( null ) );

		render(
			<Edit
				attributes={ {
					...DEFAULT_ATTRIBUTES,
					renderMode: 'interactive',
				} }
				setAttributes={ jest.fn() }
				context={ {} }
				clientId=""
			/>,
		);

		expect(
			getMapTypeControl().options.map( ( opt ) => opt.value ),
		).toEqual( [ 'roadmap', 'satellite' ] );
	} );

	it( 'offers all four types for interactive maps with an API key', () => {
		getFromSettings.mockImplementation( googleSettings( 'unit-test-key' ) );

		render(
			<Edit
				attributes={ {
					...DEFAULT_ATTRIBUTES,
					renderMode: 'interactive',
				} }
				setAttributes={ jest.fn() }
				context={ {} }
				clientId=""
			/>,
		);

		expect(
			getMapTypeControl().options.map( ( opt ) => opt.value ),
		).toEqual( [ 'roadmap', 'satellite', 'hybrid', 'terrain' ] );
	} );

	it( 'offers all four types for static maps without an API key', () => {
		getFromSettings.mockImplementation( googleSettings( null ) );

		render(
			<Edit
				attributes={ DEFAULT_ATTRIBUTES }
				setAttributes={ jest.fn() }
				context={ {} }
				clientId=""
			/>,
		);

		expect(
			getMapTypeControl().options.map( ( opt ) => opt.value ),
		).toEqual( [ 'roadmap', 'satellite', 'hybrid', 'terrain' ] );
	} );

	it( 'coerces a stored hybrid type when the interactive map is keyless', () => {
		getFromSettings.mockImplementation( googleSettings( null ) );
		const setAttributes = jest.fn();

		render(
			<Edit
				attributes={ {
					...DEFAULT_ATTRIBUTES,
					renderMode: 'interactive',
					type: 'hybrid',
				} }
				setAttributes={ setAttributes }
				context={ {} }
				clientId=""
			/>,
		);

		runEffects();

		expect( setAttributes ).toHaveBeenCalledWith( {
			type: 'satellite',
		} );
	} );

	it( 'keeps a stored hybrid type when an API key is configured', () => {
		getFromSettings.mockImplementation( googleSettings( 'unit-test-key' ) );
		const setAttributes = jest.fn();

		render(
			<Edit
				attributes={ {
					...DEFAULT_ATTRIBUTES,
					renderMode: 'interactive',
					type: 'hybrid',
				} }
				setAttributes={ setAttributes }
				context={ {} }
				clientId=""
			/>,
		);

		runEffects();

		expect( setAttributes ).not.toHaveBeenCalledWith( {
			type: expect.anything(),
		} );
	} );

	it( 'keeps a roadmap type untouched on the keyless interactive path', () => {
		getFromSettings.mockImplementation( googleSettings( null ) );
		const setAttributes = jest.fn();

		render(
			<Edit
				attributes={ {
					...DEFAULT_ATTRIBUTES,
					renderMode: 'interactive',
					type: 'roadmap',
				} }
				setAttributes={ setAttributes }
				context={ {} }
				clientId=""
			/>,
		);

		runEffects();

		expect( setAttributes ).not.toHaveBeenCalledWith( {
			type: expect.anything(),
		} );
	} );

	it( 'never coerces when the map type control is hidden (OSM platform)', () => {
		getFromSettings.mockImplementation( ( key ) =>
			'mapPlatform' === key ? 'osm' : null,
		);
		const setAttributes = jest.fn();

		render(
			<Edit
				attributes={ {
					...DEFAULT_ATTRIBUTES,
					renderMode: 'interactive',
					type: 'hybrid',
				} }
				setAttributes={ setAttributes }
				context={ {} }
				clientId=""
			/>,
		);

		expect( getMapTypeControl() ).toBeUndefined();

		runEffects();

		expect( setAttributes ).not.toHaveBeenCalledWith( {
			type: expect.anything(),
		} );
	} );
} );

describe( 'map Edit sizing', () => {
	beforeEach( () => {
		capturedVenueStateSelector = null;
		capturedResizableProps = null;
		jest.clearAllMocks();
		isVenuePostType.mockReturnValue( false );
	} );

	it( 'only offers the bottom resize handle — width always fills the container', () => {
		render(
			<Edit
				attributes={ {
					...DEFAULT_ATTRIBUTES,
					style: { dimensions: { height: '250px' } },
				} }
				setAttributes={ jest.fn() }
				context={ {} }
				clientId=""
			/>,
		);

		expect( capturedResizableProps.enable ).toEqual( {
			top: false,
			right: false,
			bottom: true,
			left: false,
			topRight: false,
			bottomRight: false,
			bottomLeft: false,
			topLeft: false,
		} );
		expect( capturedResizableProps.size ).toEqual( {
			width: 'auto',
			height: 250,
		} );
	} );

	it( 'uses an auto box height when no height is stored', () => {
		render(
			<Edit
				attributes={ DEFAULT_ATTRIBUTES }
				setAttributes={ jest.fn() }
				context={ {} }
				clientId=""
			/>,
		);

		expect( capturedResizableProps.size ).toEqual( {
			width: 'auto',
			height: 'auto',
		} );
	} );

	it( 'commits an explicit height on resize', () => {
		const setAttributes = jest.fn();

		render(
			<Edit
				attributes={ {
					...DEFAULT_ATTRIBUTES,
					style: { dimensions: { height: '250px' } },
				} }
				setAttributes={ setAttributes }
				context={ {} }
				clientId=""
			/>,
		);

		// resolveDimensions is mocked to an effective height of 400; a
		// +50 drag commits 450px into style.dimensions.height.
		act( () =>
			capturedResizableProps.onResizeStop( null, 'bottom', null, {
				width: 0,
				height: 50,
			} ),
		);

		expect( setAttributes ).toHaveBeenCalledWith( {
			style: { dimensions: { height: '450px' } },
		} );
	} );

	it( 'passes the block wrapper through without custom styling', () => {
		const { useBlockProps } = jest.requireMock(
			'@wordpress/block-editor',
		);

		render(
			<Edit
				attributes={ {
					...DEFAULT_ATTRIBUTES,
					style: { dimensions: { height: '250px' } },
				} }
				setAttributes={ jest.fn() }
				context={ {} }
				clientId=""
			/>,
		);

		expect( useBlockProps ).toHaveBeenCalledWith();
	} );

	it( 'sizes the box from the site default height when no height is stored', () => {
		getFromSettings.mockImplementation( ( key ) =>
			'mapHeight' === key ? 320 : null,
		);

		render(
			<Edit
				attributes={ DEFAULT_ATTRIBUTES }
				setAttributes={ jest.fn() }
				context={ {} }
				clientId=""
			/>,
		);

		getFromSettings.mockImplementation( () => null );

		expect( capturedResizableProps.size ).toEqual( {
			width: 'auto',
			height: 320,
		} );
	} );

	it( 'shows the site default scale when the block has none', () => {
		mockSelectControlProps = [];
		getFromSettings.mockImplementation( ( key ) =>
			'mapScale' === key ? 'contain' : null,
		);

		render(
			<Edit
				attributes={ { ...DEFAULT_ATTRIBUTES, scale: undefined } }
				setAttributes={ jest.fn() }
				context={ {} }
				clientId=""
			/>,
		);

		getFromSettings.mockImplementation( () => null );

		const scaleControl = mockSelectControlProps.find(
			( props ) => 'Scale' === props.label,
		);

		expect( scaleControl.value ).toBe( 'contain' );
	} );
} );

describe( 'map Edit inside a Query Loop', () => {
	const loop = {
		query: { postType: 'gatherpress_event', perPage: 5 },
		queryId: 3,
		namespace: 'gatherpress-event-query',
	};
	// The Site Editor, which has no core/edit-post store.
	const querySelect = ( storeName ) => {
		if ( 'core/edit-post' === storeName ) {
			return undefined;
		}

		return 'core/block-editor' === storeName
			? {
				getBlockRootClientId: () => 'parent',
				getBlockName: () => 'core/query',
				getBlockAttributes: () => loop,
				getBlockParentsByBlockName: () => [],
			}
			: noVenueMockSelect( storeName );
	};
	const markers = [ { latitude: 52.5, longitude: 13.4, label: 'One', events: [] } ];

	/**
	 * Render the map inside a Query Loop.
	 *
	 * @since TBD
	 *
	 * @param {Object}   attributes    Extra block attributes.
	 * @param {Function} setAttributes The attribute setter.
	 *
	 * @return {Object} The render result.
	 */
	const renderInLoop = ( attributes = {}, setAttributes = jest.fn() ) =>
		render(
			<Edit
				attributes={ { ...DEFAULT_ATTRIBUTES, showQueryLoop: true, ...attributes } }
				setAttributes={ setAttributes }
				context={ {} }
				clientId="map"
			/>,
		);

	/**
	 * Run the effect that fetches the loop's markers, as React would.
	 *
	 * @since TBD
	 *
	 * @return {Function} The effect's cleanup.
	 */
	const runFetch = () => {
		let cleanup;

		act( () => {
			cleanup = mockedUseEffect.mock.calls
				.filter( ( [ , deps ] ) => deps?.[ 0 ] === loop.query )
				.at( -1 )[ 0 ]();
		} );

		return cleanup;
	};

	beforeEach( () => {
		mockedUseEffect.mockClear();
		mockSelectControlProps = [];
		mockRangeControlProps = null;
		capturedResizableProps = null;
		mockSelect = querySelect;
		apiFetch.mockReset();
		mountMap.mockReset();
		jest.useFakeTimers();
	} );

	afterEach( () => {
		mockSelect = noVenueMockSelect;
		jest.useRealTimers();
	} );

	it( 'has the Venue Map controls, but no render mode, and turns the mode on', () => {
		const setAttributes = jest.fn();
		const { container } = renderInLoop(
			{
				showQueryLoop: false,
				renderMode: 'static',
				style: { dimensions: { height: '400px' }, color: { text: 'red' } },
			},
			setAttributes,
		);

		mockedUseEffect.mock.calls[ 0 ][ 0 ]();

		expect( setAttributes ).toHaveBeenCalledWith( { showQueryLoop: true } );

		// A saved static mode doesn't apply: the map of events is interactive.
		expect( container.querySelector( '.gatherpress-map--interactive' ) ).not.toBeNull();
		expect( container.querySelector( '.gatherpress-map--static' ) ).toBeNull();
		expect( container.textContent ).toContain( 'Map of what this Query Loop lists.' );
		expect( capturedResizableProps ).not.toBeNull();
		expect( mockSelectControlProps.map( ( { label } ) => label ) ).not.toContain(
			'Render mode',
		);

		mockRangeControlProps.onChange( 12 );

		expect( setAttributes ).toHaveBeenCalledWith( { zoom: 12 } );

		mockSelectControlProps
			.find( ( { label } ) => 'Aspect ratio' === label )
			.onChange( '16/9' );

		expect( setAttributes ).toHaveBeenCalledWith( {
			aspectRatio: '16/9',
			style: { dimensions: {}, color: { text: 'red' } },
		} );
	} );

	it( 'fetches the loop markers after a pause, and mounts the map with them', async () => {
		let resolve;
		apiFetch.mockReturnValue( new Promise( ( done ) => ( resolve = done ) ) );
		const dispose = jest.fn();
		mountMap.mockReturnValue( dispose );

		const { container } = renderInLoop( { zoom: 12, type: 'satellite' } );

		runFetch();
		jest.advanceTimersByTime( 299 );

		expect( apiFetch ).not.toHaveBeenCalled();

		jest.advanceTimersByTime( 1 );

		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( {
				path: '/gatherpress/v1/map/markers',
				method: 'POST',
				data: loop,
			} ),
		);

		await act( async () => resolve( markers ) );

		// The map's own effect mounts it into its container.
		const mount = mockedUseEffect.mock.calls
			.filter( ( [ , deps ] ) => deps?.[ 0 ] === markers )
			.at( -1 )[ 0 ];
		container.querySelector( '.gatherpress-map--interactive > div' ).hidden = true;

		const cleanup = mount();
		const [ wrapper, context ] = mountMap.mock.calls[ 0 ];

		expect( container.contains( wrapper ) ).toBe( true );
		// Shown, even after an earlier load failed and hid it.
		expect( wrapper.hidden ).toBe( false );
		// Outside the post editor (the Site Editor) the map takes clicks.
		expect( wrapper.hasAttribute( 'inert' ) ).toBe( false );
		expect( context ).toMatchObject( {
			markers,
			mapZoomLevel: 12,
			mapType: 'satellite',
			i18n: { mapLabel: 'Map of the listed posts' },
		} );

		wrapper.append( document.createElement( 'span' ) );
		cleanup();

		expect( dispose ).toHaveBeenCalled();
		expect( wrapper.childNodes ).toHaveLength( 0 );
	} );

	it( 'fetches for a plain Query Loop, which has no namespace', async () => {
		apiFetch.mockResolvedValue( [] );
		mockSelect = ( store ) =>
			'core/block-editor' === store
				? { ...querySelect( store ), getBlockAttributes: () => ( { query: loop.query } ) }
				: querySelect( store );
		renderInLoop();
		runFetch();
		await act( async () => jest.advanceTimersByTime( 300 ) );

		expect( apiFetch.mock.lastCall[ 0 ].data ).toEqual( { query: loop.query, queryId: 0, namespace: '' } );
	} );

	it( 'keeps the map from taking clicks in the post editor, so a click selects the block', async () => {
		const select = querySelect;
		mockSelect = ( storeName ) => ( 'core/edit-post' === storeName ? {} : select( storeName ) );
		apiFetch.mockResolvedValue( markers );

		const { container } = renderInLoop();

		runFetch();
		await act( async () => jest.advanceTimersByTime( 300 ) );

		expect( container.querySelector( '[inert]' ) ).not.toBeNull();
	} );

	it( 'offers the map type on Google with a key, but not without, where Leaflet shows the pins', () => {
		getFromSettings.mockImplementation( ( key ) => ( 'mapPlatform' === key ? 'google' : null ) );

		renderInLoop();

		expect( mockSelectControlProps.map( ( { label } ) => label ) ).not.toContain( 'Map type' );

		mockSelectControlProps = [];
		getFromSettings.mockImplementation( ( key ) => ( {
			mapPlatform: 'google',
			googleMapsApiKey: 'key',
		}[ key ] ?? null ) );

		renderInLoop( { renderMode: 'static', type: 'hybrid' } );

		const mapType = mockSelectControlProps.find( ( { label } ) => 'Map type' === label );

		// All four types, as the Query Loop Map is interactive whatever its saved render mode.
		expect( mapType.options ).toHaveLength( 4 );

		getFromSettings.mockImplementation( () => null );
	} );

	it( 'says when no event has a location, or the markers fail to load', async () => {
		apiFetch.mockResolvedValueOnce( [] );

		const { container } = renderInLoop();

		runFetch();
		await act( async () => jest.advanceTimersByTime( 300 ) );

		expect( container.textContent ).toContain(
			'Nothing this Query Loop lists has a location to map.',
		);

		apiFetch.mockRejectedValueOnce( new Error( 'Offline.' ) );
		runFetch();
		await act( async () => jest.advanceTimersByTime( 300 ) );

		expect( mountMap ).not.toHaveBeenCalled();
		expect( container.textContent ).toContain( 'The events could not be loaded.' );
	} );

	it( 'goes back to waiting when the loop changes, rather than keep the old pins', async () => {
		apiFetch.mockResolvedValueOnce( markers );

		const { container } = renderInLoop();

		runFetch();
		await act( async () => jest.advanceTimersByTime( 300 ) );

		expect( container.textContent ).not.toContain( 'Map of what this Query Loop lists.' );

		apiFetch.mockReturnValueOnce( new Promise( () => {} ) );
		runFetch();

		expect( container.textContent ).toContain( 'Map of what this Query Loop lists.' );
	} );

	it( 'drops a fetch the loop has moved on from', async () => {
		const aborted = new Error( 'Aborted.' );
		aborted.name = 'AbortError';
		apiFetch.mockImplementation( ( { signal } ) =>
			new Promise( ( done, fail ) => signal.addEventListener( 'abort', () => fail( aborted ) ) ),
		);

		const { container } = renderInLoop();

		// Changed before the pause ends: nothing is fetched.
		runFetch()();
		jest.advanceTimersByTime( 300 );

		expect( apiFetch ).not.toHaveBeenCalled();

		// Changed while fetching: the request is dropped, and the map keeps waiting.
		const cleanup = runFetch();
		jest.advanceTimersByTime( 300 );
		await act( async () => cleanup() );

		expect( apiFetch.mock.calls[ 0 ][ 0 ].signal.aborted ).toBe( true );
		expect( container.textContent ).toContain( 'Map of what this Query Loop lists.' );
	} );

	it( 'fetches nothing outside a Query Loop', () => {
		mockSelect = noVenueMockSelect;

		render(
			<Edit
				attributes={ DEFAULT_ATTRIBUTES }
				setAttributes={ jest.fn() }
				context={ {} }
				clientId="map"
			/>,
		);

		mockedUseEffect.mock.calls.forEach( ( [ effect, deps ] ) => {
			if ( deps && undefined === deps[ 0 ] && 3 === deps.length ) {
				effect();
			}
		} );
		jest.advanceTimersByTime( 300 );

		expect( apiFetch ).not.toHaveBeenCalled();
	} );

	it( 'turns the mode off once moved out of the Query Loop', () => {
		mockSelect = noVenueMockSelect;
		const setAttributes = jest.fn();

		render(
			<Edit
				attributes={ { showQueryLoop: true, zoom: 16 } }
				setAttributes={ setAttributes }
				context={ {} }
				clientId="map"
			/>,
		);

		mockedUseEffect.mock.calls[ 0 ][ 0 ]();

		expect( setAttributes ).toHaveBeenCalledWith( {
			showQueryLoop: false,
		} );
	} );

	it( 'leaves the mode alone when it already matches, and never marks the sync as an edit', () => {
		const markNotPersistent = jest.fn();
		useDispatch.mockImplementation( () => ( {
			__unstableMarkNextChangeAsNotPersistent: markNotPersistent,
		} ) );
		const setAttributes = jest.fn();

		renderInLoop( {}, setAttributes );
		mockedUseEffect.mock.calls[ 0 ][ 0 ]();

		expect( setAttributes ).not.toHaveBeenCalled();
		expect( markNotPersistent ).not.toHaveBeenCalled();

		// Out of the Query Loop the mode changes, as a change that isn't kept.
		mockSelect = noVenueMockSelect;
		mockedUseEffect.mockClear();
		renderInLoop( {}, setAttributes );
		mockedUseEffect.mock.calls[ 0 ][ 0 ]();

		expect( markNotPersistent ).toHaveBeenCalledTimes( 1 );
		expect( setAttributes ).toHaveBeenCalledWith( { showQueryLoop: false } );

		useDispatch.mockImplementation( () => ( {} ) );
	} );
} );
