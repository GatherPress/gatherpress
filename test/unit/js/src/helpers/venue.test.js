/**
 * External dependencies
 */
import { describe, expect, jest, it, beforeEach } from '@jest/globals';
import { renderHook } from '@testing-library/react';

/**
 * Mock WordPress modules before imports.
 */
jest.mock( '@wordpress/data', () => ( {
	select: jest.fn(),
	useDispatch: jest.fn( () => ( { invalidateResolution: jest.fn() } ) ),
	useSelect: jest.fn(),
} ) );

jest.mock( '@wordpress/core-data', () => ( {
	store: 'core',
} ) );

jest.mock( '@wordpress/element', () => ( {
	useEffect: jest.requireActual( 'react' ).useEffect,
	useMemo: jest.fn( ( fn ) => fn() ),
	useRef: jest.requireActual( 'react' ).useRef,
} ) );

/**
 * Default `select` impl used by `getOnlineEventTermId` when an individual
 * test wants the editor settings without a known online-event sentinel id.
 * Individual `it()` blocks override when they need a specific id.
 */
select.mockImplementation( () => ( {
	getEditorSettings: () => ( {
		gatherpress: { config: { onlineEventTermIds: {} } },
	} ),
} ) );

jest.mock( '@wordpress/html-entities', () => ( {
	decodeEntities: jest.fn( ( str ) => str ),
} ) );

/**
 * Import mocked modules to access mock functions.
 */
import { select, useDispatch, useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import {
	isVenuePostType,
	getVenuePostType,
	getVenueTaxonomy,
	getOnlineEventTermId,
	useVenuePostFromTermId,
	useVenueTermFromPostId,
	GetVenuePostFromEventId,
	useVenueOptions,
	usePopularVenues,
	useRefreshPopularVenues,
	useVenueTaxonomyIds,
	useVenueTermBySlug,
	findVenuePostById,
} from '@src/helpers/venue';

/**
 * Coverage for getVenuePostType.
 */
describe( 'getVenuePostType', () => {
	beforeEach( () => {
		jest.clearAllMocks();
	} );

	it( 'returns the mapped venue post type when the editor config provides one', () => {
		select.mockReturnValue( {
			getEditorSettings: () => ( {
				gatherpress: {
					config: {
						venuePostTypes: { gatherpress_event: 'gatherpress_venue' },
					},
				},
			} ),
		} );
		expect( getVenuePostType( 'gatherpress_event' ) ).toBe(
			'gatherpress_venue',
		);
	} );

	it( 'falls back to the default when the resolved post type has no mapping', () => {
		// Drives the `venuePostTypeMap[ key ] ?? DEFAULT_VENUE_POST_TYPE` branch:
		// the map exists but doesn't contain the requested post type.
		select.mockReturnValue( {
			getEditorSettings: () => ( {
				gatherpress: {
					config: {
						venuePostTypes: { gatherpress_event: 'gatherpress_venue' },
					},
				},
			} ),
		} );
		expect( getVenuePostType( 'unknown_event_type' ) ).toBe(
			'gatherpress_venue',
		);
	} );

	it( 'falls back to an empty map when editor config is missing', () => {
		// Drives the `?? {}` branch: optional chain bottoms out when there is no
		// gatherpress config, then the lookup falls through to the default.
		select.mockReturnValue( {
			getEditorSettings: () => ( {} ),
		} );
		expect( getVenuePostType( 'gatherpress_event' ) ).toBe(
			'gatherpress_venue',
		);
	} );

	it( 'returns the default when called without an event post type argument', () => {
		// Exercises the `eventPostType = ''` default parameter path.
		select.mockReturnValue( {
			getEditorSettings: () => ( {
				gatherpress: {
					config: {
						venuePostTypes: { gatherpress_event: 'gatherpress_venue' },
					},
				},
			} ),
		} );
		expect( getVenuePostType() ).toBe( 'gatherpress_venue' );
	} );
} );

/**
 * Coverage for getVenueTaxonomy.
 */
describe( 'getVenueTaxonomy', () => {
	it( 'returns _gatherpress_venue for default venue post type', () => {
		expect( getVenueTaxonomy() ).toBe( '_gatherpress_venue' );
	} );

	it( 'returns _gatherpress_venue when passed gatherpress_venue', () => {
		expect( getVenueTaxonomy( 'gatherpress_venue' ) ).toBe( '_gatherpress_venue' );
	} );

	it( 'returns _my_custom_venue for a custom venue post type', () => {
		expect( getVenueTaxonomy( 'my_custom_venue' ) ).toBe( '_my_custom_venue' );
	} );

	it( 'prepends underscore to any given post type slug', () => {
		expect( getVenueTaxonomy( 'gatherpress_location' ) ).toBe( '_gatherpress_location' );
	} );
} );

/**
 * Coverage for isVenuePostType.
 */
describe( 'isVenuePostType', () => {
	beforeEach( () => {
		jest.clearAllMocks();
	} );

	it( 'returns false when select returns undefined', () => {
		select.mockReturnValue( undefined );
		expect( isVenuePostType() ).toBe( false );
	} );

	it( 'returns false when post type does not have gatherpress-venue-information support', () => {
		select.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return { getCurrentPostType: () => 'gatherpress_event' };
			}
			if ( 'core' === store ) {
				return {
					getPostType: () => ( {
						supports: { 'gatherpress-event-date': true },
					} ),
				};
			}
			return {};
		} );
		expect( isVenuePostType() ).toBe( false );
	} );

	it( 'returns true when post type has gatherpress-venue-information support', () => {
		select.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return { getCurrentPostType: () => 'gatherpress_venue' };
			}
			if ( 'core' === store ) {
				return {
					getPostType: () => ( {
						supports: { 'gatherpress-venue-information': true },
					} ),
				};
			}
			return {};
		} );
		expect( isVenuePostType() ).toBe( true );
	} );

	it( 'returns true for a custom venue post type with gatherpress-venue-information support', () => {
		select.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return { getCurrentPostType: () => 'my_custom_venue' };
			}
			if ( 'core' === store ) {
				return {
					getPostType: () => ( {
						supports: { 'gatherpress-venue-information': true },
					} ),
				};
			}
			return {};
		} );
		expect( isVenuePostType() ).toBe( true );
	} );
} );

/**
 * Coverage for useVenuePostFromTermId.
 */
describe( 'useVenuePostFromTermId', () => {
	beforeEach( () => {
		jest.clearAllMocks();
	} );

	it( 'returns undefined when termId is null and skips the entity lookup entirely', () => {
		const wpSelect = jest.fn( () => ( {
			getEntityRecord: jest.fn(),
			getEntityRecords: jest.fn(),
		} ) );

		useSelect.mockImplementation( ( callback ) => callback( wpSelect ) );

		const { result } = renderHook( () => useVenuePostFromTermId( null ) );

		// Both arms of the inner useSelect callback now return the same
		// `{ venuePost }` shape, so destructuring still yields undefined.
		// The early return also short-circuits before any store call —
		// `wpSelect` is never invoked when there is no term to resolve.
		expect( result.current ).toBeUndefined();
		expect( wpSelect ).not.toHaveBeenCalled();
	} );

	it( "doesn't query venues until the term's slug is known, so no unrelated venue shows", () => {
		const getEntityRecords = jest.fn( () => [ { id: 99, title: 'Any venue' } ] );

		useSelect.mockImplementation( ( callback ) =>
			callback( () => ( {
				getEntityRecord: jest.fn( () => undefined ),
				getEntityRecords,
				getPostType: jest.fn( () => ( { supports: {} } ) ),
			} ) ),
		);

		const { result } = renderHook( () => useVenuePostFromTermId( 7 ) );

		expect( result.current ).toBeUndefined();
		expect( getEntityRecords ).not.toHaveBeenCalled();
	} );

	it( 'does not throw when the venue term resolves without a slug', () => {
		// Guards the `venueTerm?.slug?.replace( /^_/, '' )` chain — without
		// the inner optional chain, a term object lacking a `slug` would
		// throw `TypeError: Cannot read properties of undefined (reading 'replace')`.
		const mockVenueTerm = { id: 1 };
		let capturedSlug;

		useSelect.mockImplementation( ( callback ) => {
			const wpSelect = jest.fn( () => ( {
				getEntityRecord: jest.fn( () => mockVenueTerm ),
				getEntityRecords: jest.fn( ( _t, _p, query ) => {
					capturedSlug = query.slug;
					return [];
				} ),
				getPostType: jest.fn( () => ( {
					supports: {},
				} ) ),
			} ) );
			return callback( wpSelect );
		} );

		expect( () =>
			renderHook( () => useVenuePostFromTermId( 1 ) ),
		).not.toThrow();
		expect( capturedSlug ).toBeUndefined();
	} );

	it( 'does not throw while the venue term entity is still loading', () => {
		// Pre-resolution `getEntityRecord` returns null/undefined; the outer
		// optional chain on `venueTerm` is what guards this case.
		let capturedSlug;

		useSelect.mockImplementation( ( callback ) => {
			const wpSelect = jest.fn( () => ( {
				getEntityRecord: jest.fn( () => null ),
				getEntityRecords: jest.fn( ( _t, _p, query ) => {
					capturedSlug = query.slug;
					return [];
				} ),
				getPostType: jest.fn( () => ( {
					supports: {},
				} ) ),
			} ) );
			return callback( wpSelect );
		} );

		expect( () =>
			renderHook( () => useVenuePostFromTermId( 1 ) ),
		).not.toThrow();
		expect( capturedSlug ).toBeUndefined();
	} );

	it( 'returns venue post when term is found', () => {
		const mockVenueTerm = { id: 1, slug: '_test-venue' };
		const mockVenuePost = [ { id: 10, title: 'Test Venue' } ];

		useSelect.mockImplementation( ( callback ) => {
			const wpSelect = jest.fn( () => ( {
				getEntityRecord: jest.fn( () => mockVenueTerm ),
				getEntityRecords: jest.fn( () => mockVenuePost ),
				getPostType: jest.fn( () => ( {
					supports: {},
				} ) ),
			} ) );
			return callback( wpSelect );
		} );

		const { result } = renderHook( () => useVenuePostFromTermId( 1 ) );
		expect( result.current ).toEqual( mockVenuePost );
	} );

	it( 'strips leading underscore from term slug', () => {
		const mockVenueTerm = { id: 1, slug: '_my-venue' };
		let capturedSlug = null;

		useSelect.mockImplementation( ( callback ) => {
			const wpSelect = jest.fn( () => ( {
				getEntityRecord: jest.fn( () => mockVenueTerm ),
				getEntityRecords: jest.fn( ( type, postType, query ) => {
					capturedSlug = query.slug;
					return [];
				} ),
				getPostType: jest.fn( () => ( {
					supports: {},
				} ) ),
			} ) );
			return callback( wpSelect );
		} );

		renderHook( () => useVenuePostFromTermId( 1 ) );
		expect( capturedSlug ).toBe( 'my-venue' );
	} );

	it( 'handles term without leading underscore', () => {
		const mockVenueTerm = { id: 1, slug: 'venue-no-underscore' };
		let capturedSlug = null;

		useSelect.mockImplementation( ( callback ) => {
			const wpSelect = jest.fn( () => ( {
				getEntityRecord: jest.fn( () => mockVenueTerm ),
				getEntityRecords: jest.fn( ( type, postType, query ) => {
					capturedSlug = query.slug;
					return [];
				} ),
				getPostType: jest.fn( () => ( {
					supports: {},
				} ) ),
			} ) );
			return callback( wpSelect );
		} );

		renderHook( () => useVenuePostFromTermId( 1 ) );
		expect( capturedSlug ).toBe( 'venue-no-underscore' );
	} );

	it( 'queries all posts when the post type supports gatherpress-event-date', () => {
		// An event-date-supporting source post type defaults to upcoming-only
		// filtering on its REST collection, which hides past posts from the
		// slug lookup — the hook must opt out by querying 'all'.
		const mockVenueTerm = { id: 1, slug: '_my-production' };
		let capturedQuery = null;

		useSelect.mockImplementation( ( callback ) => {
			const wpSelect = jest.fn( () => ( {
				getEntityRecord: jest.fn( () => mockVenueTerm ),
				getEntityRecords: jest.fn( ( type, postType, query ) => {
					capturedQuery = query;
					return [];
				} ),
				getPostType: jest.fn( () => ( {
					supports: { 'gatherpress-event-date': true },
				} ) ),
			} ) );
			return callback( wpSelect );
		} );

		renderHook( () => useVenuePostFromTermId( 1, 'production' ) );
		expect( capturedQuery.gatherpress_event_query ).toBe( 'all' );
	} );

	it( 'omits the event query param when the post type lacks event-date support', () => {
		// The param must be absent, not null: null serializes to an empty
		// string in the request URL instead of being dropped.
		const mockVenueTerm = { id: 1, slug: '_my-venue' };
		let capturedQuery = null;

		useSelect.mockImplementation( ( callback ) => {
			const wpSelect = jest.fn( () => ( {
				getEntityRecord: jest.fn( () => mockVenueTerm ),
				getEntityRecords: jest.fn( ( type, postType, query ) => {
					capturedQuery = query;
					return [];
				} ),
				getPostType: jest.fn( () => ( {
					supports: {},
				} ) ),
			} ) );
			return callback( wpSelect );
		} );

		renderHook( () => useVenuePostFromTermId( 1 ) );
		expect( capturedQuery ).not.toHaveProperty(
			'gatherpress_event_query',
		);
	} );

	it( 'omits the event query param while the post type is still resolving', () => {
		// Before getPostType resolves, supports are unknown — the hook must
		// not send a placeholder value that would fail REST enum validation.
		const mockVenueTerm = { id: 1, slug: '_my-production' };
		let capturedQuery = null;

		useSelect.mockImplementation( ( callback ) => {
			const wpSelect = jest.fn( () => ( {
				getEntityRecord: jest.fn( () => mockVenueTerm ),
				getEntityRecords: jest.fn( ( type, postType, query ) => {
					capturedQuery = query;
					return [];
				} ),
				getPostType: jest.fn( () => undefined ),
			} ) );
			return callback( wpSelect );
		} );

		renderHook( () => useVenuePostFromTermId( 1, 'production' ) );
		expect( capturedQuery ).not.toHaveProperty(
			'gatherpress_event_query',
		);
	} );
} );

/**
 * Coverage for useVenueTermFromPostId.
 */
describe( 'useVenueTermFromPostId', () => {
	beforeEach( () => {
		jest.clearAllMocks();
	} );

	it( 'returns undefined when postId is null and skips the entity lookup entirely', () => {
		const wpSelect = jest.fn( () => ( {
			getEntityRecord: jest.fn(),
			getEntityRecords: jest.fn(),
		} ) );

		useSelect.mockImplementation( ( callback ) => callback( wpSelect ) );

		const { result } = renderHook( () => useVenueTermFromPostId( null ) );

		// Both arms of the inner useSelect callback now return the same
		// `{ venueTerm }` shape, so destructuring still yields undefined and
		// no entity-store lookups fire when there is no post to resolve.
		expect( result.current ).toBeUndefined();
		expect( wpSelect ).not.toHaveBeenCalled();
	} );

	it( 'returns undefined when postId defaults to null', () => {
		useSelect.mockImplementation( ( callback ) => {
			const result = callback( () => ( {} ) );
			return result;
		} );

		const { result } = renderHook( () => useVenueTermFromPostId() );
		expect( result.current ).toBeUndefined();
	} );

	it( 'returns undefined while the venue post entity is still loading', () => {
		// Pre-resolution `getEntityRecord` returns null; the `! venuePost?.slug`
		// guard short-circuits before the slug-prefix and term query so we
		// never dispatch an `_undefined` lookup or throw on `null.slug`.
		const getEntityRecords = jest.fn();

		useSelect.mockImplementation( ( callback ) => {
			const wpSelect = jest.fn( () => ( {
				getEntityRecord: jest.fn( () => null ),
				getEntityRecords,
			} ) );
			return callback( wpSelect );
		} );

		const { result } = renderHook( () => useVenueTermFromPostId( 10 ) );

		expect( result.current ).toBeUndefined();
		expect( getEntityRecords ).not.toHaveBeenCalled();
	} );

	it( 'returns undefined when the venue post resolves without a slug', () => {
		// Same guard exercised by a hydrated-but-malformed record (no `slug`).
		const getEntityRecords = jest.fn();

		useSelect.mockImplementation( ( callback ) => {
			const wpSelect = jest.fn( () => ( {
				getEntityRecord: jest.fn( () => ( { id: 10 } ) ),
				getEntityRecords,
			} ) );
			return callback( wpSelect );
		} );

		const { result } = renderHook( () => useVenueTermFromPostId( 10 ) );

		expect( result.current ).toBeUndefined();
		expect( getEntityRecords ).not.toHaveBeenCalled();
	} );

	it( 'returns venue term when post is found', () => {
		const mockVenuePost = { id: 10, slug: 'test-venue' };
		const mockVenueTerm = [ { id: 1, name: 'Test Venue' } ];

		useSelect.mockImplementation( ( callback ) => {
			const wpSelect = jest.fn( () => ( {
				getEntityRecord: jest.fn( () => mockVenuePost ),
				getEntityRecords: jest.fn( () => mockVenueTerm ),
			} ) );
			return callback( wpSelect );
		} );

		const { result } = renderHook( () => useVenueTermFromPostId( 10 ) );
		expect( result.current ).toEqual( mockVenueTerm );
	} );

	it( 'prefixes slug with underscore for term query', () => {
		const mockVenuePost = { id: 10, slug: 'my-venue' };
		let capturedSlug = null;

		useSelect.mockImplementation( ( callback ) => {
			const wpSelect = jest.fn( () => ( {
				getEntityRecord: jest.fn( () => mockVenuePost ),
				getEntityRecords: jest.fn( ( type, taxonomy, query ) => {
					capturedSlug = query.slug;
					return [];
				} ),
			} ) );
			return callback( wpSelect );
		} );

		renderHook( () => useVenueTermFromPostId( 10 ) );
		expect( capturedSlug ).toBe( '_my-venue' );
	} );
} );

/**
 * Coverage for GetVenuePostFromEventId.
 */
describe( 'GetVenuePostFromEventId', () => {
	beforeEach( () => {
		jest.clearAllMocks();
	} );

	it( 'returns null when event has no venue terms', () => {
		useSelect.mockImplementation( ( callback ) => {
			const wpSelect = jest.fn( ( store ) => {
				if ( 'core/editor' === store ) {
					return {
						getCurrentPostType: () => 'gatherpress_event',
						getEditorSettings: () => ( {
							gatherpress: {
								config: { venuePostTypes: { gatherpress_event: 'gatherpress_venue' } },
							},
						} ),
					};
				}
				return {
					getEntityRecords: jest.fn( () => [] ),
				};
			} );
			return callback( wpSelect );
		} );

		const { result } = renderHook( () => GetVenuePostFromEventId( 100, 'gatherpress_event' ) );
		// Returns undefined because termId is null.
		expect( result.current ).toEqual( undefined );
	} );

	it( 'returns venue post when event has a venue term', () => {
		const mockVenueTerm = { id: 5, slug: '_event-venue' };
		const mockVenuePost = [ { id: 20, title: 'Event Venue' } ];

		let callCount = 0;
		useSelect.mockImplementation( ( callback ) => {
			callCount++;
			if ( 1 === callCount ) {
				// First call: GetVenuePostFromEventId queries taxonomy terms directly.
				const wpSelect = jest.fn( ( store ) => {
					if ( 'core/editor' === store ) {
						return {
							getCurrentPostType: () => 'gatherpress_event',
							getEditorSettings: () => ( {
								gatherpress: {
									config: { venuePostTypes: { gatherpress_event: 'gatherpress_venue' } },
								},
							} ),
						};
					}
					return { getEntityRecords: jest.fn( () => [ mockVenueTerm ] ) };
				} );
				return callback( wpSelect );
			}
			// Second call: useVenuePostFromTermId fetches the venue post.
			const wpSelect = jest.fn( () => ( {
				getEntityRecord: jest.fn( () => mockVenueTerm ),
				getEntityRecords: jest.fn( () => mockVenuePost ),
				getPostType: jest.fn( () => ( {
					supports: {},
				} ) ),
			} ) );
			return callback( wpSelect );
		} );

		const { result } = renderHook( () => GetVenuePostFromEventId( 100, 'gatherpress_event' ) );
		expect( result.current ).toEqual( mockVenuePost );
	} );

	it( 'works with a custom event post type mapped to a custom venue post type', () => {
		const mockVenueTerm = { id: 9, slug: '_custom-venue' };
		const mockVenuePost = [ { id: 90, title: 'Custom Venue' } ];

		let callCount = 0;
		useSelect.mockImplementation( ( callback ) => {
			callCount++;
			if ( 1 === callCount ) {
				// First call: GetVenuePostFromEventId queries _gatherpress_location taxonomy.
				const wpSelect = jest.fn( ( store ) => {
					if ( 'core/editor' === store ) {
						return {
							getCurrentPostType: () => 'gatherpress_shindig',
							getEditorSettings: () => ( {
								gatherpress: {
									config: { venuePostTypes: { gatherpress_shindig: 'gatherpress_location' } },
								},
							} ),
						};
					}
					return { getEntityRecords: jest.fn( () => [ mockVenueTerm ] ) };
				} );
				return callback( wpSelect );
			}
			// Second call: useVenuePostFromTermId.
			const wpSelect = jest.fn( () => ( {
				getEntityRecord: jest.fn( () => mockVenueTerm ),
				getEntityRecords: jest.fn( () => mockVenuePost ),
				getPostType: jest.fn( () => ( {
					supports: {},
				} ) ),
			} ) );
			return callback( wpSelect );
		} );

		const { result } = renderHook( () => GetVenuePostFromEventId( 200, 'gatherpress_shindig' ) );
		expect( result.current ).toEqual( mockVenuePost );
	} );

	it( "uses an occurrence's own venue term, without querying the event's", () => {
		const eventTerms = jest.fn( () => [ { id: 5, slug: '_event-venue' } ] );
		const termIds = [];
		const mockVenuePost = [ { id: 30, title: 'Park' } ];

		let callCount = 0;
		useSelect.mockImplementation( ( callback ) => {
			callCount++;
			if ( 1 === callCount ) {
				const wpSelect = jest.fn( ( store ) => {
					if ( 'core/editor' === store ) {
						return {
							getEditorSettings: () => ( {
								gatherpress: {
									config: {
										venuePostTypes: { gatherpress_event: 'gatherpress_venue' },
										onlineEventTermIds: { gatherpress_venue: 3 },
									},
								},
							} ),
						};
					}
					return { getEntityRecords: eventTerms };
				} );
				return callback( wpSelect );
			}
			const wpSelect = jest.fn( () => ( {
				getEntityRecord: jest.fn( ( kind, taxonomy, id ) => {
					termIds.push( id );
					return { id, slug: '_park' };
				} ),
				getEntityRecords: jest.fn( () => mockVenuePost ),
				getPostType: jest.fn( () => ( { supports: {} } ) ),
			} ) );
			return callback( wpSelect );
		} );

		const { result } = renderHook( () =>
			GetVenuePostFromEventId( 100, 'gatherpress_event', { _gatherpress_venue: [ 3, 7 ] } ),
		);

		expect( result.current ).toEqual( mockVenuePost );
		expect( termIds ).toEqual( [ 7 ] );
		expect( eventTerms ).not.toHaveBeenCalled();
	} );

	it( "uses an occurrence's own venue term when no online term is configured", () => {
		const eventTerms = jest.fn( () => [ { id: 5, slug: '_event-venue' } ] );
		const termIds = [];
		const mockVenuePost = [ { id: 30, title: 'Park' } ];

		let callCount = 0;
		useSelect.mockImplementation( ( callback ) => {
			callCount++;
			if ( 1 === callCount ) {
				return callback(
					jest.fn( ( store ) =>
						'core/editor' === store
							? { getEditorSettings: () => ( { gatherpress: { config: {} } } ) }
							: { getEntityRecords: eventTerms },
					),
				);
			}
			return callback(
				jest.fn( () => ( {
					getEntityRecord: jest.fn( ( kind, taxonomy, id ) => {
						termIds.push( id );
						return { id, slug: '_park' };
					} ),
					getEntityRecords: jest.fn( () => mockVenuePost ),
					getPostType: jest.fn( () => ( { supports: {} } ) ),
				} ) ),
			);
		} );

		const { result } = renderHook( () =>
			GetVenuePostFromEventId( 100, 'gatherpress_event', { _gatherpress_venue: [ 7 ] } ),
		);

		expect( result.current ).toEqual( mockVenuePost );
		expect( termIds ).toEqual( [ 7 ] );
		expect( eventTerms ).not.toHaveBeenCalled();
	} );

	it.each( [
		[ 'whose only own venue term is the online one', [ 3 ] ],
		[ "whose schedule's venue was deleted", [] ],
	] )( 'gives no venue for an occurrence %s', ( name, terms ) => {
		useSelect.mockImplementation( ( callback ) =>
			callback(
				jest.fn( ( store ) =>
					'core/editor' === store
						? {
							getEditorSettings: () => ( {
								gatherpress: {
									config: {
										venuePostTypes: { gatherpress_event: 'gatherpress_venue' },
										onlineEventTermIds: { gatherpress_venue: 3 },
									},
								},
							} ),
						}
						: { getEntityRecords: jest.fn( () => [ { id: 5, slug: '_event-venue' } ] ) },
				),
			),
		);

		const { result } = renderHook( () =>
			GetVenuePostFromEventId( 100, 'gatherpress_event', { _gatherpress_venue: terms } ),
		);

		expect( result.current ).toBeUndefined();
	} );

	it( 'skips the online-event sentinel and uses the physical venue term', () => {
		const onlineTerm = { id: 1, slug: 'online-event' };
		const venueTerm = { id: 7, slug: '_venue-seven' };
		const mockVenuePost = [ { id: 70, title: 'Venue Seven' } ];

		let callCount = 0;
		useSelect.mockImplementation( ( callback ) => {
			callCount++;
			if ( 1 === callCount ) {
				// First call: returns both online-event and a physical venue term.
				const wpSelect = jest.fn( ( store ) => {
					if ( 'core/editor' === store ) {
						return {
							getCurrentPostType: () => 'gatherpress_event',
							getEditorSettings: () => ( {
								gatherpress: {
									config: {
										venuePostTypes: {
											gatherpress_event: 'gatherpress_venue',
										},
										onlineEventTermIds: {
											gatherpress_venue: onlineTerm.id,
										},
									},
								},
							} ),
						};
					}
					return { getEntityRecords: jest.fn( () => [ onlineTerm, venueTerm ] ) };
				} );
				return callback( wpSelect );
			}
			// Second call: useVenuePostFromTermId uses term ID 7 (skipping online-event).
			const wpSelect = jest.fn( () => ( {
				getEntityRecord: jest.fn( () => venueTerm ),
				getEntityRecords: jest.fn( () => mockVenuePost ),
				getPostType: jest.fn( () => ( {
					supports: {},
				} ) ),
			} ) );
			return callback( wpSelect );
		} );

		const { result } = renderHook( () => GetVenuePostFromEventId( 100, 'gatherpress_event' ) );
		// Should return venue post for the physical venue term (7), not online-event (1).
		expect( result.current ).toEqual( mockVenuePost );
	} );

	it( 'skips API call and returns undefined when eventId is zero', () => {
		useSelect.mockImplementation( ( callback ) => {
			const wpSelect = jest.fn( ( store ) => {
				if ( 'core/editor' === store ) {
					return {
						getCurrentPostType: () => 'gatherpress_event',
						getEditorSettings: () => ( {
							gatherpress: {
								config: { venuePostTypes: { gatherpress_event: 'gatherpress_venue' } },
							},
						} ),
					};
				}
				return { getEntityRecords: jest.fn( () => [] ) };
			} );
			return callback( wpSelect );
		} );

		const { result } = renderHook( () => GetVenuePostFromEventId( 0 ) );
		expect( result.current ).toEqual( undefined );
	} );

	it( 'returns null when venue terms are null', () => {
		useSelect.mockImplementation( ( callback ) => {
			const wpSelect = jest.fn( ( store ) => {
				if ( 'core/editor' === store ) {
					return {
						getCurrentPostType: () => 'gatherpress_event',
						getEditorSettings: () => ( {
							gatherpress: {
								config: { venuePostTypes: { gatherpress_event: 'gatherpress_venue' } },
							},
						} ),
					};
				}
				return {
					getEntityRecords: jest.fn( () => null ),
				};
			} );
			return callback( wpSelect );
		} );

		const { result } = renderHook( () => GetVenuePostFromEventId( 999, 'gatherpress_event' ) );
		expect( result.current ).toEqual( undefined );
	} );

	it( 'returns null when no postType and no editor post type available', () => {
		useSelect.mockImplementation( ( callback ) => {
			const wpSelect = jest.fn( ( store ) => {
				if ( 'core/editor' === store ) {
					return {
						getCurrentPostType: () => null,
						getEditorSettings: () => ( {} ),
					};
				}
				return { getEntityRecords: jest.fn( () => [] ) };
			} );
			return callback( wpSelect );
		} );

		const { result } = renderHook( () => GetVenuePostFromEventId( 100 ) );
		// Returns undefined because resolvedPostType is null — early return.
		expect( result.current ).toEqual( undefined );
	} );

	it( 'returns null when eventId is null', () => {
		useSelect.mockImplementation( ( callback ) => {
			const wpSelect = jest.fn( ( store ) => {
				if ( 'core/editor' === store ) {
					return {
						getCurrentPostType: () => 'gatherpress_event',
						getEditorSettings: () => ( {
							gatherpress: {
								config: { venuePostTypes: { gatherpress_event: 'gatherpress_venue' } },
							},
						} ),
					};
				}
				return { getEntityRecords: jest.fn( () => [] ) };
			} );
			return callback( wpSelect );
		} );

		const { result } = renderHook( () => GetVenuePostFromEventId( null, 'gatherpress_event' ) );
		// Returns undefined because eventId is null — early return.
		expect( result.current ).toEqual( undefined );
	} );

	it( 'falls back to an empty venue-post-type map when editor config is missing', () => {
		// Drives the `?? {}` fallback on venuePostTypes. With no gatherpress config
		// at all, the lookup `venuePostTypeMap[ resolvedPostType ]` becomes undefined
		// and `?? DEFAULT_VENUE_POST_TYPE` then resolves to the default — both
		// fallback branches are exercised in one pass.
		useSelect.mockImplementation( ( callback ) => {
			const wpSelect = jest.fn( ( store ) => {
				if ( 'core/editor' === store ) {
					return {
						getCurrentPostType: () => 'gatherpress_event',
						// No `gatherpress.config.venuePostTypes` at all.
						getEditorSettings: () => ( {} ),
					};
				}
				return { getEntityRecords: jest.fn( () => [] ) };
			} );
			return callback( wpSelect );
		} );

		const { result } = renderHook( () =>
			GetVenuePostFromEventId( 100, 'gatherpress_event' ),
		);
		// No venue terms returned, so result is undefined; the value we care
		// about is that the helper traversed the fallback paths without throwing.
		expect( result.current ).toEqual( undefined );
	} );

	it( 'uses the default venue post type when the map has no entry for the resolved post type', () => {
		// Drives just the `venuePostTypeMap[ key ] ?? DEFAULT_VENUE_POST_TYPE`
		// fallback: a non-empty map that doesn't include the current post type.
		useSelect.mockImplementation( ( callback ) => {
			const wpSelect = jest.fn( ( store ) => {
				if ( 'core/editor' === store ) {
					return {
						getCurrentPostType: () => 'unknown_event_type',
						getEditorSettings: () => ( {
							gatherpress: {
								config: {
									venuePostTypes: {
										// Map present but does not contain `unknown_event_type`.
										gatherpress_event: 'gatherpress_venue',
									},
								},
							},
						} ),
					};
				}
				return { getEntityRecords: jest.fn( () => [] ) };
			} );
			return callback( wpSelect );
		} );

		const { result } = renderHook( () =>
			GetVenuePostFromEventId( 100, 'unknown_event_type' ),
		);
		expect( result.current ).toEqual( undefined );
	} );
} );

/**
 * Coverage for useVenueOptions.
 */
describe( 'useVenueOptions', () => {
	beforeEach( () => {
		jest.clearAllMocks();
	} );

	it( 'returns empty venueOptions when no venues found', () => {
		useSelect.mockImplementation( ( callback ) => {
			const wpSelect = jest.fn( () => ( {
				getEntityRecord: jest.fn( () => null ),
				getEntityRecords: jest.fn( () => null ),
			} ) );
			return callback( wpSelect );
		} );

		const { result } = renderHook( () =>
			useVenueOptions( '', null, '_gatherpress_venue' ),
		);
		expect( result.current.venueOptions ).toEqual( [] );
	} );

	it( 'returns venue options formatted for combobox', () => {
		const mockVenues = [
			{ id: 1, name: 'Venue One', slug: '_one' },
			{ id: 2, name: 'Venue Two', slug: '_two' },
		];

		useSelect.mockImplementation( ( callback ) => {
			const wpSelect = jest.fn( () => ( {
				getEntityRecord: jest.fn( () => null ),
				getEntityRecords: jest.fn( () => mockVenues ),
			} ) );
			return callback( wpSelect );
		} );

		const { result } = renderHook( () =>
			useVenueOptions( '', null, '_gatherpress_venue' ),
		);

		expect( result.current.venueOptions ).toEqual( [
			{ value: 1, label: 'Venue One', slug: '_one' },
			{ value: 2, label: 'Venue Two', slug: '_two' },
		] );
	} );

	it( 'prepends current venue if not in fetched list', () => {
		const mockVenue = { id: 99, name: 'Current Venue', slug: '_current' };
		const mockVenues = [
			{ id: 1, name: 'Venue One', slug: '_one' },
			{ id: 2, name: 'Venue Two', slug: '_two' },
		];

		useSelect.mockImplementation( ( callback ) => {
			const wpSelect = jest.fn( () => ( {
				getEntityRecord: jest.fn( () => mockVenue ),
				getEntityRecords: jest.fn( () => mockVenues ),
			} ) );
			return callback( wpSelect );
		} );

		const { result } = renderHook( () =>
			useVenueOptions( '', 99, '_gatherpress_venue' ),
		);

		expect( result.current.venueOptions ).toEqual( [
			{ value: 99, label: 'Current Venue', slug: '_current' },
			{ value: 1, label: 'Venue One', slug: '_one' },
			{ value: 2, label: 'Venue Two', slug: '_two' },
		] );
	} );

	it( 'does not duplicate current venue if already in list', () => {
		const mockVenue = { id: 1, name: 'Venue One', slug: '_one' };
		const mockVenues = [
			{ id: 1, name: 'Venue One', slug: '_one' },
			{ id: 2, name: 'Venue Two', slug: '_two' },
		];

		useSelect.mockImplementation( ( callback ) => {
			const wpSelect = jest.fn( () => ( {
				getEntityRecord: jest.fn( () => mockVenue ),
				getEntityRecords: jest.fn( () => mockVenues ),
			} ) );
			return callback( wpSelect );
		} );

		const { result } = renderHook( () =>
			useVenueOptions( '', 1, '_gatherpress_venue' ),
		);

		expect( result.current.venueOptions ).toEqual( [
			{ value: 1, label: 'Venue One', slug: '_one' },
			{ value: 2, label: 'Venue Two', slug: '_two' },
		] );
	} );

	it( 'filters the online-event term by slug when no term id is configured', () => {
		select.mockReturnValue( {
			getEditorSettings: () => ( {
				gatherpress: { config: { onlineEventTermIds: {} } },
			} ),
		} );
		const mockVenues = [
			{ id: 1, slug: 'online-event', name: 'Online Event' },
			{ id: 7, slug: '_my-venue', name: 'My Venue' },
		];

		useSelect.mockImplementation( ( callback ) => {
			const wpSelect = jest.fn( () => ( {
				getEntityRecord: jest.fn( () => null ),
				getEntityRecords: jest.fn( () => mockVenues ),
			} ) );
			return callback( wpSelect );
		} );

		const { result } = renderHook( () =>
			useVenueOptions( '', null, '_gatherpress_venue' ),
		);

		expect( result.current.venueOptions ).toEqual( [
			{ value: 7, label: 'My Venue', slug: '_my-venue' },
		] );
	} );

	it( 'filters the online-event term by resolved id when the term id is configured', () => {
		select.mockReturnValue( {
			getEditorSettings: () => ( {
				gatherpress: { config: { onlineEventTermIds: { gatherpress_venue: 42 } } },
			} ),
		} );
		const mockVenues = [
			// The sentinel carries a slug other than 'online-event' on purpose,
			// so only the resolved-id branch can filter it out here.
			{ id: 42, slug: '_renamed-sentinel', name: 'Online Event' },
			{ id: 7, slug: '_my-venue', name: 'My Venue' },
		];

		useSelect.mockImplementation( ( callback ) => {
			const wpSelect = jest.fn( () => ( {
				getEntityRecord: jest.fn( () => null ),
				getEntityRecords: jest.fn( () => mockVenues ),
			} ) );
			return callback( wpSelect );
		} );

		const { result } = renderHook( () =>
			useVenueOptions( '', null, '_gatherpress_venue' ),
		);

		expect( result.current.venueOptions ).toEqual( [
			{ value: 7, label: 'My Venue', slug: '_my-venue' },
		] );
	} );

	it( 'passes search parameter to query', () => {
		let capturedQuery = null;

		useSelect.mockImplementation( ( callback ) => {
			const wpSelect = jest.fn( () => ( {
				getEntityRecord: jest.fn( () => null ),
				getEntityRecords: jest.fn( ( kind, name, query ) => {
					capturedQuery = query;
					return [];
				} ),
			} ) );
			return callback( wpSelect );
		} );

		renderHook( () =>
			useVenueOptions(
				'search term',
				null,
				'_gatherpress_venue',
			),
		);

		expect( capturedQuery.search ).toBe( 'search term' );
		expect( capturedQuery.per_page ).toBe( 10 );
		expect( capturedQuery.orderby ).toBe( 'id' );
		expect( capturedQuery.order ).toBe( 'desc' );
	} );
} );

/**
 * Coverage for usePopularVenues.
 */
describe( 'usePopularVenues', () => {
	beforeEach( () => {
		jest.clearAllMocks();
	} );

	it( 'returns empty array when no venues found', () => {
		useSelect.mockImplementation( ( callback ) => {
			const wpSelect = jest.fn( ( store ) => {
				if ( 'core' === store ) {
					return { getEntityRecords: jest.fn( () => null ) };
				}
				if ( 'core/editor' === store ) {
					return {
						getEditorSettings: () => ( {
							gatherpress: { config: { onlineEventTermIds: {} } },
						} ),
					};
				}
				return {};
			} );
			return callback( wpSelect );
		} );

		const { result } = renderHook( () => usePopularVenues() );
		expect( result.current ).toEqual( [] );
	} );

	it( 'returns popular venues ordered by count', () => {
		const mockVenues = [
			{ id: 1, name: 'Popular Venue', count: 10 },
			{ id: 2, name: 'Less Popular', count: 5 },
			{ id: 3, name: 'Least Popular', count: 2 },
		];

		useSelect.mockImplementation( ( callback ) => {
			const wpSelect = jest.fn( ( store ) => {
				if ( 'core' === store ) {
					return { getEntityRecords: jest.fn( () => mockVenues ) };
				}
				if ( 'core/editor' === store ) {
					return {
						getEditorSettings: () => ( {
							gatherpress: { config: { onlineEventTermIds: {} } },
						} ),
					};
				}
				return {};
			} );
			return callback( wpSelect );
		} );

		const { result } = renderHook( () => usePopularVenues() );
		expect( result.current ).toEqual( mockVenues );
	} );

	it( 'uses default limit of 3', () => {
		let capturedQuery = null;

		useSelect.mockImplementation( ( callback ) => {
			const wpSelect = jest.fn( ( store ) => {
				if ( 'core' === store ) {
					return {
						getEntityRecords: jest.fn( ( type, taxonomy, query ) => {
							capturedQuery = query;
							return [];
						} ),
					};
				}
				if ( 'core/editor' === store ) {
					return {
						getEditorSettings: () => ( {
							gatherpress: { config: { onlineEventTermIds: {} } },
						} ),
					};
				}
				return {};
			} );
			return callback( wpSelect );
		} );

		renderHook( () => usePopularVenues() );

		// Fetches limit + 1 to account for filtering out online-event term.
		expect( capturedQuery.per_page ).toBe( 4 );
		expect( capturedQuery.orderby ).toBe( 'count' );
		expect( capturedQuery.order ).toBe( 'desc' );
		expect( capturedQuery.hide_empty ).toBe( true );
	} );

	it( 'respects custom limit parameter', () => {
		let capturedQuery = null;

		useSelect.mockImplementation( ( callback ) => {
			const wpSelect = jest.fn( ( store ) => {
				if ( 'core' === store ) {
					return {
						getEntityRecords: jest.fn( ( type, taxonomy, query ) => {
							capturedQuery = query;
							return [];
						} ),
					};
				}
				if ( 'core/editor' === store ) {
					return {
						getEditorSettings: () => ( {
							gatherpress: { config: { onlineEventTermIds: {} } },
						} ),
					};
				}
				return {};
			} );
			return callback( wpSelect );
		} );

		renderHook( () => usePopularVenues( 5 ) );

		// Fetches limit + 1 to account for filtering out online-event term.
		expect( capturedQuery.per_page ).toBe( 6 );
	} );

	it( 'queries the correct taxonomy', () => {
		let capturedTaxonomy = null;

		useSelect.mockImplementation( ( callback ) => {
			const wpSelect = jest.fn( ( store ) => {
				if ( 'core/editor' === store ) {
					return {
						getEditorSettings: () => ( {
							gatherpress: { config: { onlineEventTermIds: {} } },
						} ),
					};
				}
				return {
					getEntityRecords: jest.fn( ( kind, taxonomy ) => {
						capturedTaxonomy = taxonomy;
						return [];
					} ),
				};
			} );
			return callback( wpSelect );
		} );

		renderHook( () => usePopularVenues() );

		expect( capturedTaxonomy ).toBe( '_gatherpress_venue' );
	} );

	it( 'leaves out the online-event term and keeps the limit', () => {
		useSelect.mockImplementation( ( callback ) => {
			const wpSelect = jest.fn( ( store ) => {
				if ( 'core' === store ) {
					return {
						getEntityRecords: jest.fn( () => [
							{ id: 1, name: 'Main Hall', count: 9 },
							{ id: 7, name: 'Online event', count: 8 },
							{ id: 2, name: 'Annex', count: 4 },
							{ id: 3, name: 'Garden', count: 1 },
						] ),
					};
				}
				if ( 'core/editor' === store ) {
					return {
						getEditorSettings: () => ( {
							gatherpress: {
								config: { onlineEventTermIds: { gatherpress_venue: 7 } },
							},
						} ),
					};
				}
				return {};
			} );
			return callback( wpSelect );
		} );

		const { result } = renderHook( () => usePopularVenues( 2 ) );

		expect( result.current.map( ( venue ) => venue.id ) ).toEqual( [ 1, 2 ] );
	} );
} );

/**
 * Coverage for useRefreshPopularVenues.
 */
describe( 'useRefreshPopularVenues', () => {
	it( 'does nothing on a screen without a post editor', () => {
		const invalidateResolution = jest.fn();

		useDispatch.mockReturnValue( { invalidateResolution } );
		useSelect.mockImplementation( ( callback ) => callback( () => undefined ) );

		renderHook( () => useRefreshPopularVenues( 'gatherpress_venue' ) ).rerender();

		expect( invalidateResolution ).not.toHaveBeenCalled();
	} );

	it.each( [
		[ 'after a save', false, 1 ],
		[ 'but not after an autosave', true, 0 ],
	] )( 'counts the venues again %s', ( _, isAutosave, times ) => {
		const invalidateResolution = jest.fn();
		let isSaving = false;

		useDispatch.mockReturnValue( { invalidateResolution } );
		useSelect.mockImplementation( ( callback ) =>
			callback( () => ( {
				isAutosavingPost: () => isAutosave && isSaving,
				isSavingPost: () => isSaving,
			} ) ),
		);

		const { rerender } = renderHook( () => useRefreshPopularVenues( 'gatherpress_place' ) );

		isSaving = true;
		rerender();
		expect( invalidateResolution ).not.toHaveBeenCalled();

		isSaving = false;
		rerender();
		expect( invalidateResolution ).toHaveBeenCalledTimes( times );

		if ( times ) {
			expect( invalidateResolution ).toHaveBeenCalledWith( 'getEntityRecords', [
				'taxonomy',
				'_gatherpress_place',
				expect.objectContaining( { orderby: 'count', per_page: 4 } ),
			] );
		}
	} );
} );

/**
 * Coverage for useVenueTaxonomyIds.
 */
describe( 'useVenueTaxonomyIds', () => {
	beforeEach( () => {
		jest.clearAllMocks();
	} );

	it( 'returns undefined when skip is true', () => {
		useSelect.mockImplementation( ( callback ) => {
			const wpSelect = jest.fn( () => ( {
				getEditedPostAttribute: jest.fn(),
				getEntityRecords: jest.fn(),
			} ) );
			return callback( wpSelect );
		} );

		const { result } = renderHook( () =>
			useVenueTaxonomyIds( '_gatherpress_venue', 42, true ),
		);
		expect( result.current ).toBeUndefined();
	} );

	it( 'returns editor attribute when it is an array', () => {
		useSelect.mockImplementation( ( callback ) => {
			const wpSelect = jest.fn( ( store ) => {
				if ( 'core/editor' === store ) {
					return { getEditedPostAttribute: jest.fn( () => [ 1, 2, 3 ] ) };
				}
				return { getEntityRecords: jest.fn() };
			} );
			return callback( wpSelect );
		} );

		const { result } = renderHook( () =>
			useVenueTaxonomyIds( '_gatherpress_venue', 42 ),
		);
		expect( result.current ).toEqual( [ 1, 2, 3 ] );
	} );

	it( 'returns undefined when editor attribute is not an array and postId is absent', () => {
		useSelect.mockImplementation( ( callback ) => {
			const wpSelect = jest.fn( ( store ) => {
				if ( 'core/editor' === store ) {
					return { getEditedPostAttribute: jest.fn( () => undefined ) };
				}
				return { getEntityRecords: jest.fn() };
			} );
			return callback( wpSelect );
		} );

		const { result } = renderHook( () =>
			useVenueTaxonomyIds( '_gatherpress_venue', null ),
		);
		expect( result.current ).toBeUndefined();
	} );

	it( 'falls back to getEntityRecords and maps term IDs when editor attribute is missing', () => {
		const mockTerms = [ { id: 10 }, { id: 20 } ];

		useSelect.mockImplementation( ( callback ) => {
			const wpSelect = jest.fn( ( store ) => {
				if ( 'core/editor' === store ) {
					return { getEditedPostAttribute: jest.fn( () => undefined ) };
				}
				return {
					getEntityRecords: jest.fn( () => mockTerms ),
				};
			} );
			return callback( wpSelect );
		} );

		const { result } = renderHook( () =>
			useVenueTaxonomyIds( '_gatherpress_venue', 42 ),
		);
		expect( result.current ).toEqual( [ 10, 20 ] );
	} );

	it( 'returns undefined when getEntityRecords has not resolved yet', () => {
		useSelect.mockImplementation( ( callback ) => {
			const wpSelect = jest.fn( ( store ) => {
				if ( 'core/editor' === store ) {
					return { getEditedPostAttribute: jest.fn( () => undefined ) };
				}
				return { getEntityRecords: jest.fn( () => null ) };
			} );
			return callback( wpSelect );
		} );

		const { result } = renderHook( () =>
			useVenueTaxonomyIds( '_gatherpress_venue', 42 ),
		);
		expect( result.current ).toBeUndefined();
	} );

	it( 'uses context=view in the fallback query', () => {
		let capturedQuery = null;

		useSelect.mockImplementation( ( callback ) => {
			const wpSelect = jest.fn( ( store ) => {
				if ( 'core/editor' === store ) {
					return { getEditedPostAttribute: jest.fn( () => undefined ) };
				}
				return {
					getEntityRecords: jest.fn( ( kind, taxonomy, query ) => {
						capturedQuery = query;
						return [];
					} ),
				};
			} );
			return callback( wpSelect );
		} );

		renderHook( () => useVenueTaxonomyIds( '_gatherpress_venue', 42 ) );

		expect( capturedQuery ).toMatchObject( { context: 'view', post: 42 } );
	} );
} );

/**
 * Coverage for findVenuePostById.
 */
describe( 'findVenuePostById', () => {
	it( 'returns null when postId is falsy', () => {
		const selectFunc = jest.fn();
		expect( findVenuePostById( selectFunc, null ) ).toBeNull();
		expect( findVenuePostById( selectFunc, 0 ) ).toBeNull();
		expect( selectFunc ).not.toHaveBeenCalled();
	} );

	it( 'returns null when getPostTypes is not loaded yet', () => {
		const selectFunc = ( store ) => {
			if ( 'core' === store ) {
				return { getPostTypes: () => undefined };
			}
			return {};
		};

		expect( findVenuePostById( selectFunc, 123 ) ).toBeNull();
	} );

	it( 'returns null when getPostTypes selector is missing entirely', () => {
		const selectFunc = ( store ) => {
			if ( 'core' === store ) {
				return {};
			}
			return {};
		};

		expect( findVenuePostById( selectFunc, 123 ) ).toBeNull();
	} );

	it( 'returns the published venue from the first venue-supporting type that owns the ID', () => {
		const postId = 300;
		const selectFunc = ( store ) => {
			if ( 'core' === store ) {
				return {
					getPostTypes: () => [
						{ slug: 'page', supports: {} },
						{
							slug: 'gatherpress_venue',
							supports: { 'gatherpress-venue-information': true },
						},
					],
					getEntityRecords: ( kind, postTypeName, query ) =>
						'gatherpress_venue' === postTypeName &&
						query?.include?.[ 0 ] === postId
							? [ { id: postId, status: 'publish' } ]
							: [],
				};
			}
			return {};
		};

		expect( findVenuePostById( selectFunc, postId ) ).toEqual( {
			id: postId,
			status: 'publish',
		} );
	} );

	it( 'skips non-venue-supporting post types when scanning', () => {
		const postId = 301;
		const calls = [];
		const selectFunc = ( store ) => {
			if ( 'core' === store ) {
				return {
					getPostTypes: () => [
						{ slug: 'page', supports: {} },
						{
							slug: 'gatherpress_event',
							supports: { 'gatherpress-event-date': true },
						},
						{
							slug: 'gatherpress_venue',
							supports: { 'gatherpress-venue-information': true },
						},
					],
					getEntityRecords: ( kind, postTypeName ) => {
						calls.push( postTypeName );
						return 'gatherpress_venue' === postTypeName
							? [ { id: postId, status: 'publish' } ]
							: [];
					},
				};
			}
			return {};
		};

		findVenuePostById( selectFunc, postId );
		expect( calls ).toEqual( [ 'gatherpress_venue' ] );
	} );

	it( 'returns null when no venue-supporting type owns the ID', () => {
		const selectFunc = ( store ) => {
			if ( 'core' === store ) {
				return {
					getPostTypes: () => [
						{
							slug: 'gatherpress_venue',
							supports: { 'gatherpress-venue-information': true },
						},
					],
					getEntityRecords: () => [],
				};
			}
			return {};
		};

		expect( findVenuePostById( selectFunc, 999 ) ).toBeNull();
	} );

	it( 'returns null when the found post is not published', () => {
		const postId = 302;
		const selectFunc = ( store ) => {
			if ( 'core' === store ) {
				return {
					getPostTypes: () => [
						{
							slug: 'gatherpress_venue',
							supports: { 'gatherpress-venue-information': true },
						},
					],
					getEntityRecords: () => [
						{ id: postId, status: 'draft' },
					],
				};
			}
			return {};
		};

		expect( findVenuePostById( selectFunc, postId ) ).toBeNull();
	} );

	it( 'returns null when getEntityRecords is still loading (returns non-array)', () => {
		const selectFunc = ( store ) => {
			if ( 'core' === store ) {
				return {
					getPostTypes: () => [
						{
							slug: 'gatherpress_venue',
							supports: { 'gatherpress-venue-information': true },
						},
					],
					getEntityRecords: () => null,
				};
			}
			return {};
		};

		expect( findVenuePostById( selectFunc, 123 ) ).toBeNull();
	} );
} );

/**
 * Coverage for getOnlineEventTermId.
 */
describe( 'getOnlineEventTermId', () => {
	beforeEach( () => {
		jest.clearAllMocks();
		select.mockImplementation( () => ( {
			getEditorSettings: () => ( {
				gatherpress: { config: { onlineEventTermIds: {} } },
			} ),
		} ) );
	} );

	/*
	 * Drives both fallback branches:
	 *   `getFromConfig( 'onlineEventTermIds' ) ?? {}`
	 *   and `map[ venuePostType ] ?? null`
	 */
	it( 'returns null when gatherpress config is missing entirely', () => {
		select.mockImplementation( () => ( {
			getEditorSettings: () => ( {} ),
		} ) );
		expect( getOnlineEventTermId( 'gatherpress_venue' ) ).toBeNull();
	} );

	it( 'returns null when the venue post type is not in the resolved map', () => {
		expect( getOnlineEventTermId( 'gatherpress_venue' ) ).toBeNull();
	} );

	it( 'returns the pre-resolved id when the venue post type is in the map', () => {
		select.mockImplementation( () => ( {
			getEditorSettings: () => ( {
				gatherpress: {
					config: {
						onlineEventTermIds: { gatherpress_venue: 42 },
					},
				},
			} ),
		} ) );
		expect( getOnlineEventTermId( 'gatherpress_venue' ) ).toBe( 42 );
	} );

	it( 'reads the default venue post type when none is passed', () => {
		select.mockImplementation( () => ( {
			getEditorSettings: () => ( {
				gatherpress: {
					config: {
						onlineEventTermIds: { gatherpress_venue: 42 },
					},
				},
			} ),
		} ) );
		expect( getOnlineEventTermId() ).toBe( 42 );
	} );
} );

/**
 * Coverage for useVenueTermBySlug.
 */
describe( 'useVenueTermBySlug', () => {
	const read = ( slug, records ) => {
		const getEntityRecords = jest.fn( () => records );

		useSelect.mockImplementation( ( callback ) => callback( () => ( { getEntityRecords } ) ) );

		const { result } = renderHook( () => useVenueTermBySlug( slug, 'my_place' ) );

		return { term: result.current, getEntityRecords };
	};

	it( 'finds the term with the slug in the venue type\'s taxonomy', () => {
		const { term, getEntityRecords } = read( '_park', [ { id: 8, slug: '_park' } ] );

		expect( term ).toEqual( { id: 8, slug: '_park' } );
		expect( getEntityRecords ).toHaveBeenCalledWith(
			'taxonomy',
			'_my_place',
			{ slug: '_park', per_page: 1, context: 'view' },
		);
	} );

	it( 'tells a term that is loading from one that does not exist', () => {
		expect( read( '_park', null ).term ).toBeUndefined();
		expect( read( '_park', [] ).term ).toBeNull();
	} );

	it( 'asks for nothing without a slug', () => {
		const { term, getEntityRecords } = read( '', [ { id: 8 } ] );

		expect( term ).toBeUndefined();
		expect( getEntityRecords ).not.toHaveBeenCalled();
	} );
} );
