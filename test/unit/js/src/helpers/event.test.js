/**
 * External dependencies
 */
import {
	describe,
	expect,
	jest,
	it,
	beforeEach,
	afterEach,
} from '@jest/globals';
import moment from 'moment';
import 'moment-timezone';
import { render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * WordPress dependencies
 */
import { dispatch } from '@wordpress/data';

// Mock WordPress modules before importing internal dependencies.
jest.mock( '@wordpress/data', () => ( {
	select: jest.fn(),
	subscribe: jest.fn(),
	useSelect: jest.fn( ( cb ) => cb( jest.requireMock( '@wordpress/data' ).select ) ),
	dispatch: jest.fn().mockReturnValue( {
		removeNotice: jest.fn(),
		createNotice: jest.fn(),
	} ),
} ) );
jest.mock( '@wordpress/core-data', () => ( {
	store: {},
} ) );

afterEach( () => {
	jest.clearAllMocks();
} );

/**
 * Internal dependencies
 */
import {
	hasEventPast,
	hasEventPastNotice,
	watchEventPast,
	isPostTypeSupporting,
	usePostTypeSupports,
	OVERRIDE_POST_TYPE,
	getOccurrenceSeries,
	getEventPostType,
	isEditedEvent,
	getEditedOccurrence,
	getShownOccurrence,
	getRsvpResponsesPath,
	useIsPostTypeLoaded,
	isEventPostType,
	isRsvpPostType,
	hasValidEventId,
	findEventPostById,
	getEventMeta,
	hasOnlineEventTerm,
	isPerEventRsvpMode,
	isRsvpEnabledForEvent,
	isOpenRsvpEnabled,
} from '@src/helpers/event';
import { dateTimeDatabaseFormat } from '@src/helpers/datetime';

/**
 * Helper to create a mock getPostType function.
 * Returns supports.event_date: true for gatherpress_event, false for others.
 *
 * @param {string} slug The post type slug.
 *
 * @return {Object|null} The post type object with supports.
 */
function mockGetPostType( slug ) {
	if ( 'gatherpress_event' === slug ) {
		return {
			supports: {
				'gatherpress-event-date': true,
				'gatherpress-rsvp': true,
			},
		};
	}
	return { supports: {} };
}

/**
 * Coverage for isPostTypeSupporting.
 */
describe( 'getOccurrenceSeries and getEventPostType', () => {
	const series = { id: 4, post_type: 'gatherpress_event', recurrence_id: '20990112T190000' };

	/**
	 * A `select` for an editor on a post of the given type.
	 *
	 * @param {string|null} postType The post type.
	 * @param {Object|null} field    The post's `gatherpress_series` field.
	 *
	 * @return {Function} The `select`.
	 */
	const editorOn = ( postType, field = null ) => ( store ) =>
		'core/editor' === store
			? { getCurrentPostType: () => postType, getCurrentPostAttribute: () => field }
			: {};

	it( "gives one occurrence's event and occurrence, and its event's post type", () => {
		expect( getOccurrenceSeries( editorOn( OVERRIDE_POST_TYPE, series ) ) ).toBe( series );
		expect( getEventPostType( editorOn( OVERRIDE_POST_TYPE, series ) ) ).toBe( 'gatherpress_event' );
	} );

	it( "gives no event for an occurrence whose event isn't known", () => {
		expect( getOccurrenceSeries( editorOn( OVERRIDE_POST_TYPE ) ) ).toBeNull();
		expect( getEventPostType( editorOn( OVERRIDE_POST_TYPE ) ) ).toBeNull();
	} );

	it( "gives an event's own post type, and no occurrence, outside an occurrence's editor", () => {
		expect( getOccurrenceSeries( editorOn( 'gatherpress_event', series ) ) ).toBeNull();
		expect( getEventPostType( editorOn( 'gatherpress_event' ) ) ).toBe( 'gatherpress_event' );
		expect( getEventPostType( editorOn( undefined ) ) ).toBeNull();
		expect( getEventPostType( () => undefined ) ).toBeNull();
	} );

	it( "reads the editor's own state by default", () => {
		require( '@wordpress/data' ).select.mockImplementation( editorOn( OVERRIDE_POST_TYPE, series ) );

		expect( getOccurrenceSeries() ).toBe( series );
		expect( getEventPostType() ).toBe( 'gatherpress_event' );
	} );
} );

describe( 'isPostTypeSupporting', () => {
	it( 'returns true when post type supports the given feature', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostType: () => 'gatherpress_event',
				};
			}
			if ( 'core' === store ) {
				return { getPostType: mockGetPostType };
			}
			return {};
		} );

		expect( isPostTypeSupporting( 'gatherpress-event-date' ) ).toBe( true );
		expect( isPostTypeSupporting( 'gatherpress-rsvp' ) ).toBe( true );
	} );

	it( 'returns false when post type does not support the given feature', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostType: () => 'post',
				};
			}
			if ( 'core' === store ) {
				return { getPostType: mockGetPostType };
			}
			return {};
		} );

		expect( isPostTypeSupporting( 'gatherpress-event-date' ) ).toBe( false );
		expect( isPostTypeSupporting( 'gatherpress-rsvp' ) ).toBe( false );
	} );

	it( 'returns true when postType argument supports the feature', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core' === store ) {
				return { getPostType: mockGetPostType };
			}
			return {};
		} );

		expect(
			isPostTypeSupporting( 'gatherpress-rsvp', 'gatherpress_event' ),
		).toBe( true );
		expect( isPostTypeSupporting( 'gatherpress-rsvp', 'post' ) ).toBe( false );
	} );

	it( 'returns false when select returns undefined', () => {
		require( '@wordpress/data' ).select.mockReturnValue( undefined );

		expect( isPostTypeSupporting( 'gatherpress-rsvp' ) ).toBe( false );
	} );
} );

/**
 * Coverage for usePostTypeSupports — the reactive variant of isPostTypeSupporting.
 */
describe( 'usePostTypeSupports', () => {
	it( 'returns true when the resolved post type has the support', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core' === store ) {
				return { getPostType: mockGetPostType };
			}
			return {};
		} );

		expect(
			usePostTypeSupports( 'gatherpress-event-date', 'gatherpress_event' ),
		).toBe( true );
	} );

	it( 'returns false when the resolved post type lacks the support', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core' === store ) {
				return { getPostType: mockGetPostType };
			}
			return {};
		} );

		expect(
			usePostTypeSupports( 'gatherpress-event-date', 'post' ),
		).toBe( false );
	} );

	it( 'falls back to the editor post type when no postType is given', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return { getCurrentPostType: () => 'gatherpress_event' };
			}
			if ( 'core' === store ) {
				return { getPostType: mockGetPostType };
			}
			return {};
		} );

		expect( usePostTypeSupports( 'gatherpress-rsvp' ) ).toBe( true );
	} );

	it( 'returns false when no post type can be resolved', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return { getCurrentPostType: () => undefined };
			}
			return {};
		} );

		expect( usePostTypeSupports( 'gatherpress-event-date' ) ).toBe( false );
	} );

	it( 'subscribes via useSelect so the support gate is reactive', () => {
		// Confirms the hook delegates to useSelect — the whole reason the hook
		// exists, since the non-reactive sibling leaves blocks dimmed when the
		// post-type definition isn't cached on first render.
		const { useSelect } = require( '@wordpress/data' );
		useSelect.mockClear();
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core' === store ) {
				return { getPostType: mockGetPostType };
			}
			return {};
		} );

		usePostTypeSupports( 'gatherpress-event-date', 'gatherpress_event' );

		expect( useSelect ).toHaveBeenCalledTimes( 1 );
	} );

	it( 're-evaluates when getPostType resolves later', () => {
		// Simulates the actual race the hook is fixing: on first render the
		// post-type definition isn't cached yet (returns undefined), then
		// resolves on a subsequent invocation. The hook must reflect the new
		// value rather than caching the false negative.
		const { select } = require( '@wordpress/data' );
		let resolved = false;
		select.mockImplementation( ( store ) => {
			if ( 'core' === store ) {
				return {
					getPostType: ( slug ) => {
						if ( ! resolved ) {
							return undefined;
						}
						return mockGetPostType( slug );
					},
				};
			}
			return {};
		} );

		expect(
			usePostTypeSupports( 'gatherpress-event-date', 'gatherpress_event' ),
		).toBe( false );

		resolved = true;

		expect(
			usePostTypeSupports( 'gatherpress-event-date', 'gatherpress_event' ),
		).toBe( true );
	} );
} );

/**
 * Mock a `core` data store that recognizes the venue as a shadow source and
 * lists the event post types supplied. Defaults to wiring `_gatherpress_venue`
 * onto the supplied event post types so the wiring branch is reachable.
 *
 * @param {string[]} eventSlugs Event-date post type slugs.
 *
 * @return {Object} Core-data selector mock.
 */
function mockShadowSourceCore( eventSlugs ) {
	return {
		getPostType: ( slug ) => {
			if ( 'gatherpress_venue' === slug ) {
				return {
					supports: { 'gatherpress-shadow-source': true },
				};
			}
			return { supports: {} };
		},
		getTaxonomy: ( slug ) => {
			if ( `_${ 'gatherpress_venue' }` === slug ) {
				return { types: [ ...eventSlugs, 'post' ] };
			}
			return undefined;
		},
		getPostTypes: () =>
			eventSlugs.map( ( slug ) => ( {
				slug,
				supports: { 'gatherpress-event-date': true },
			} ) ),
	};
}

/**
 * Coverage for useHasEventActivityFilterSupport — the reactive variant.
 */
describe( 'useHasEventActivityFilterSupport', () => {
	let useHasEventActivityFilterSupport;

	beforeEach( async () => {
		( { useHasEventActivityFilterSupport } =
			await import( '@src/helpers/event' ) );
	} );

	it( 'returns false when sourcePostType is falsy', () => {
		expect( useHasEventActivityFilterSupport( '' ) ).toBe( false );
		expect( useHasEventActivityFilterSupport( null ) ).toBe( false );
		expect( useHasEventActivityFilterSupport() ).toBe( false );
	} );

	it( 'returns false when the source post type lacks shadow-source support', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core' === store ) {
				return {
					getPostType: () => ( {
						supports: { 'gatherpress-shadow-source': false },
					} ),
				};
			}
			return {};
		} );

		expect( useHasEventActivityFilterSupport( 'gatherpress_venue' ) ).toBe(
			false,
		);
	} );

	it( 'returns false when the shadow taxonomy is missing', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core' === store ) {
				return {
					getPostType: () => ( {
						supports: { 'gatherpress-shadow-source': true },
					} ),
					getTaxonomy: () => undefined,
				};
			}
			return {};
		} );

		expect( useHasEventActivityFilterSupport( 'gatherpress_venue' ) ).toBe(
			false,
		);
	} );

	it( 'returns false when the shadow taxonomy tags no post types', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core' === store ) {
				return {
					getPostType: () => ( {
						supports: { 'gatherpress-shadow-source': true },
					} ),
					getTaxonomy: () => ( { types: [] } ),
				};
			}
			return {};
		} );

		expect( useHasEventActivityFilterSupport( 'gatherpress_venue' ) ).toBe(
			false,
		);
	} );

	it( 'returns true when the shadow taxonomy types include an event-date post type', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core' === store ) {
				return mockShadowSourceCore( [ 'gatherpress_event' ] );
			}
			return {};
		} );

		expect( useHasEventActivityFilterSupport( 'gatherpress_venue' ) ).toBe(
			true,
		);
	} );

	it( 'returns false when no event-supporting post type is registered', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core' === store ) {
				return {
					getPostType: () => ( {
						supports: { 'gatherpress-shadow-source': true },
					} ),
					getTaxonomy: () => ( { types: [ 'post' ] } ),
					getPostTypes: () => [
						{
							slug: 'gatherpress_event',
							supports: {},
						},
					],
				};
			}
			return {};
		} );

		expect( useHasEventActivityFilterSupport( 'gatherpress_venue' ) ).toBe(
			false,
		);
	} );

	it( 'returns false when the shadow taxonomy is not on any event-date post type', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core' === store ) {
				return {
					getPostType: () => ( {
						supports: { 'gatherpress-shadow-source': true },
					} ),
					getTaxonomy: () => ( { types: [ 'post' ] } ),
					getPostTypes: () => [
						{
							slug: 'gatherpress_event',
							supports: { 'gatherpress-event-date': true },
						},
					],
				};
			}
			return {};
		} );

		expect( useHasEventActivityFilterSupport( 'gatherpress_venue' ) ).toBe(
			false,
		);
	} );

	it( 'returns false while the post type list has not loaded', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core' === store ) {
				return {
					getPostType: () => ( {
						supports: { 'gatherpress-shadow-source': true },
					} ),
					getTaxonomy: () => ( { types: [ 'gatherpress_event' ] } ),
					getPostTypes: () => undefined,
				};
			}
			return {};
		} );

		expect( useHasEventActivityFilterSupport( 'gatherpress_venue' ) ).toBe(
			false,
		);
	} );

	it( 're-evaluates when the registry data arrives', () => {
		// Behavioral check for the race the hook fixes: on the first render
		// the wiring data isn't cached yet (the core selectors return
		// nothing), then it resolves. The hook must flip from false to true
		// rather than cache the false negative.
		const { select } = require( '@wordpress/data' );
		let wiringResolved = false;
		select.mockImplementation( ( store ) => {
			if ( 'core' === store ) {
				if ( ! wiringResolved ) {
					return {
						getPostType: () => undefined,
						getTaxonomy: () => undefined,
						getPostTypes: () => undefined,
					};
				}
				return mockShadowSourceCore( [ 'gatherpress_event' ] );
			}
			return {};
		} );

		function Probe() {
			const supported =
				useHasEventActivityFilterSupport( 'gatherpress_venue' );
			return <span data-testid="probe">{ supported ? 'yes' : 'no' }</span>;
		}

		const { rerender } = render( <Probe /> );

		expect( screen.getByTestId( 'probe' ) ).toHaveTextContent( 'no' );

		wiringResolved = true;
		rerender( <Probe /> );

		expect( screen.getByTestId( 'probe' ) ).toHaveTextContent( 'yes' );
	} );
} );

/**
 * Coverage for useIsPostTypeLoaded — the load gate for effects that act on a
 * missing support (#2495).
 */
describe( 'useIsPostTypeLoaded', () => {
	/**
	 * Mocks the `core` store with a post type registry.
	 *
	 * @param {Object}   options
	 * @param {Object}   options.records  Post type records by slug.
	 * @param {string[]} options.resolved Slugs whose `getPostType()` resolution has finished.
	 *
	 * @return {Function} The mocked `hasFinishedResolution` selector.
	 */
	const mockCoreStore = ( { records = {}, resolved = [] } = {} ) => {
		const hasFinishedResolution = jest.fn(
			( selectorName, [ slug ] ) =>
				'getPostType' === selectorName && resolved.includes( slug ),
		);

		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return { getCurrentPostType: () => 'gatherpress_event' };
			}
			if ( 'core' === store ) {
				return {
					getPostType: ( slug ) => records[ slug ],
					hasFinishedResolution,
				};
			}
			return {};
		} );

		return hasFinishedResolution;
	};

	it( 'returns false while the post type is still loading', () => {
		mockCoreStore();

		expect( useIsPostTypeLoaded( 'gatherpress_event' ) ).toBe( false );
	} );

	it( 'returns true when the post type record is in the store', () => {
		mockCoreStore( {
			records: { post: mockGetPostType( 'post' ) },
		} );

		expect( useIsPostTypeLoaded( 'post' ) ).toBe( true );
	} );

	it( 'returns false when the request finished without a record', () => {
		// A failed request, such as a 403 for a user who cannot edit the post
		// type, finishes without a record. Its supports are unknown, so it
		// must not count as loaded.
		mockCoreStore( { resolved: [ 'gatherpress_event' ] } );

		expect( useIsPostTypeLoaded( 'gatherpress_event' ) ).toBe( false );
	} );

	it( 'falls back to the editor post type when no postType is given', () => {
		mockCoreStore( {
			records: { gatherpress_event: mockGetPostType( 'gatherpress_event' ) },
		} );

		expect( useIsPostTypeLoaded() ).toBe( true );
	} );

	it( 'returns false when no post type can be resolved', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return { getCurrentPostType: () => undefined };
			}
			return {};
		} );

		expect( useIsPostTypeLoaded() ).toBe( false );
	} );
} );

/**
 * Coverage for isEventPostType.
 */
describe( 'isEventPostType', () => {
	it( 'returns true when post type is gatherpress_event', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostType: () => 'gatherpress_event',
				};
			}
			if ( 'core' === store ) {
				return { getPostType: mockGetPostType };
			}
			return {};
		} );

		expect( isEventPostType() ).toBe( true );
	} );

	it( 'returns false when post type is post', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostType: () => 'post',
				};
			}
			if ( 'core' === store ) {
				return { getPostType: mockGetPostType };
			}
			return {};
		} );

		expect( isEventPostType() ).toBe( false );
	} );

	it( 'returns false when post type is page', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostType: () => 'page',
				};
			}
			if ( 'core' === store ) {
				return { getPostType: mockGetPostType };
			}
			return {};
		} );

		expect( isEventPostType() ).toBe( false );
	} );

	it( 'returns false when select returns undefined', () => {
		require( '@wordpress/data' ).select.mockReturnValue( undefined );

		expect( isEventPostType() ).toBe( false );
	} );

	it( 'returns false when getCurrentPostType returns undefined', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostType: () => undefined,
				};
			}
			if ( 'core' === store ) {
				return { getPostType: mockGetPostType };
			}
			return {};
		} );

		expect( isEventPostType() ).toBe( false );
	} );

	it( 'returns true when postType argument is gatherpress_event', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core' === store ) {
				return { getPostType: mockGetPostType };
			}
			return {};
		} );

		expect( isEventPostType( 'gatherpress_event' ) ).toBe( true );
	} );

	it( 'returns false when postType argument is post', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core' === store ) {
				return { getPostType: mockGetPostType };
			}
			return {};
		} );

		expect( isEventPostType( 'post' ) ).toBe( false );
	} );

	it( 'returns false when postType argument is page', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core' === store ) {
				return { getPostType: mockGetPostType };
			}
			return {};
		} );

		expect( isEventPostType( 'page' ) ).toBe( false );
	} );
} );

/**
 * Coverage for isRsvpPostType.
 *
 * Mirrors the bug from gatherpress#1591: a custom post type may declare
 * `gatherpress-event-date` support without `gatherpress-rsvp` support, and
 * the helper must return false for that case so RSVP-only UI does not leak.
 */
describe( 'isRsvpPostType', () => {
	/**
	 * Resolves a "production"-style post type that opts into event-date support
	 * only, alongside the standard event/post mocks.
	 *
	 * @param {string} slug The post type slug.
	 *
	 * @return {Object|null} The post type object with supports.
	 */
	function mockGetPostTypeWithProduction( slug ) {
		if ( 'production' === slug ) {
			return {
				supports: {
					'gatherpress-event-date': true,
				},
			};
		}
		return mockGetPostType( slug );
	}

	it( 'returns true when current post type supports gatherpress-rsvp', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return { getCurrentPostType: () => 'gatherpress_event' };
			}
			if ( 'core' === store ) {
				return { getPostType: mockGetPostTypeWithProduction };
			}
			return {};
		} );

		expect( isRsvpPostType() ).toBe( true );
	} );

	it( 'returns false for an event-date-only custom post type', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return { getCurrentPostType: () => 'production' };
			}
			if ( 'core' === store ) {
				return { getPostType: mockGetPostTypeWithProduction };
			}
			return {};
		} );

		expect( isRsvpPostType() ).toBe( false );
	} );

	it( 'returns false for a non-event post type', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return { getCurrentPostType: () => 'post' };
			}
			if ( 'core' === store ) {
				return { getPostType: mockGetPostTypeWithProduction };
			}
			return {};
		} );

		expect( isRsvpPostType() ).toBe( false );
	} );

	it( 'honors the explicit postType argument', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core' === store ) {
				return { getPostType: mockGetPostTypeWithProduction };
			}
			return {};
		} );

		expect( isRsvpPostType( 'gatherpress_event' ) ).toBe( true );
		expect( isRsvpPostType( 'production' ) ).toBe( false );
		expect( isRsvpPostType( 'post' ) ).toBe( false );
	} );
} );

/**
 * Coverage for hasValidEventId.
 */
describe( 'hasValidEventId', () => {
	it( 'returns true when no postId and current post is event', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostType: () => 'gatherpress_event',
				};
			}
			if ( 'core' === store ) {
				return { getPostType: mockGetPostType };
			}
			return {};
		} );

		expect( hasValidEventId() ).toBe( true );
	} );

	it( 'returns false when no postId and current post is not event', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostType: () => 'post',
				};
			}
			if ( 'core' === store ) {
				return { getPostType: mockGetPostType };
			}
			return {};
		} );

		expect( hasValidEventId() ).toBe( false );
	} );

	it( 'returns true when postId matches current post being edited', () => {
		const postId = 123;

		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostId: () => postId,
					getCurrentPostType: () => 'gatherpress_event',
				};
			}
			if ( 'core' === store ) {
				return {
					getPostType: mockGetPostType,
					getEntityRecord: ( postType, postTypeName, id ) => {
						if (
							'gatherpress_event' === postTypeName &&
							postId === id
						) {
							return {
								id: postId,
								status: 'draft', // Even draft is valid if it's the current post.
							};
						}
						return null;
					},
				};
			}
			return {};
		} );

		expect( hasValidEventId( postId ) ).toBe( true );
	} );

	it( 'returns true when postId points to published event', () => {
		const postId = 456;
		const currentPostId = 999; // Different from postId.

		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostId: () => currentPostId,
					getCurrentPostType: () => 'gatherpress_event',
				};
			}
			if ( 'core' === store ) {
				return {
					getPostType: mockGetPostType,
					getEntityRecord: ( postType, postTypeName, id ) => {
						if (
							'gatherpress_event' === postTypeName &&
							postId === id
						) {
							return {
								id: postId,
								status: 'publish',
							};
						}
						return null;
					},
				};
			}
			return {};
		} );

		expect( hasValidEventId( postId ) ).toBe( true );
	} );

	it( 'returns false when postId points to draft event (not current post)', () => {
		const postId = 789;
		const currentPostId = 999; // Different from postId.

		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostId: () => currentPostId,
					getCurrentPostType: () => 'gatherpress_event',
				};
			}
			if ( 'core' === store ) {
				return {
					getPostType: mockGetPostType,
					getEntityRecord: ( postType, postTypeName, id ) => {
						if (
							'gatherpress_event' === postTypeName &&
							postId === id
						) {
							return {
								id: postId,
								status: 'draft',
							};
						}
						return null;
					},
				};
			}
			return {};
		} );

		expect( hasValidEventId( postId ) ).toBe( false );
	} );

	it( 'returns false when postId points to non-existent post', () => {
		const postId = 111;

		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostId: () => 999,
					getCurrentPostType: () => 'gatherpress_event',
				};
			}
			if ( 'core' === store ) {
				return {
					getPostType: mockGetPostType,
					getEntityRecord: () => null,
				};
			}
			return {};
		} );

		expect( hasValidEventId( postId ) ).toBe( false );
	} );

	it( 'returns false when postId provided but post is undefined', () => {
		const postId = 222;

		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostId: () => 999,
					getCurrentPostType: () => 'gatherpress_event',
				};
			}
			if ( 'core' === store ) {
				return {
					getPostType: mockGetPostType,
					getEntityRecord: () => undefined,
				};
			}
			return {};
		} );

		expect( hasValidEventId( postId ) ).toBe( false );
	} );

	it( 'returns false when postId points to private event (not current post)', () => {
		const postId = 333;
		const currentPostId = 999; // Different from postId.

		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostId: () => currentPostId,
					getCurrentPostType: () => 'gatherpress_event',
				};
			}
			if ( 'core' === store ) {
				return {
					getPostType: mockGetPostType,
					getEntityRecord: ( postType, postTypeName, id ) => {
						if (
							'gatherpress_event' === postTypeName &&
							postId === id
						) {
							return {
								id: postId,
								status: 'private',
							};
						}
						return null;
					},
				};
			}
			return {};
		} );

		expect( hasValidEventId( postId ) ).toBe( false );
	} );

	it( 'returns true when postId is null and current post is event', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostType: () => 'gatherpress_event',
				};
			}
			if ( 'core' === store ) {
				return { getPostType: mockGetPostType };
			}
			return {};
		} );

		expect( hasValidEventId( null ) ).toBe( true );
	} );

	it( 'returns false when postId matches current post but current post is not an event', () => {
		const postId = 123;

		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostId: () => postId,
					getCurrentPostType: () => 'post', // Not an event.
				};
			}
			if ( 'core' === store ) {
				return { getPostType: mockGetPostType };
			}
			return {};
		} );

		expect( hasValidEventId( postId ) ).toBe( false );
	} );

	it( 'returns false when non-event postType hint is given but the editor host is event-supporting and the override target does not exist', () => {
		const postId = 456;

		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostId: () => 999, // Different from postId.
					getCurrentPostType: () => 'gatherpress_event',
				};
			}
			if ( 'core' === store ) {
				return {
					getPostType: mockGetPostType,
					// Editor host is event-supporting, so the lookup falls
					// back to that type. Return null to simulate a missing
					// post for the override ID.
					getEntityRecord: () => null,
				};
			}
			return {};
		} );

		expect( hasValidEventId( postId, 'post' ) ).toBe( false );
	} );

	it( 'returns false when postType hint is page and the editor host event lookup returns nothing', () => {
		const postId = 789;

		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostId: () => 999, // Different from postId.
					getCurrentPostType: () => 'gatherpress_event',
				};
			}
			if ( 'core' === store ) {
				return {
					getPostType: mockGetPostType,
					getEntityRecord: () => null,
				};
			}
			return {};
		} );

		expect( hasValidEventId( postId, 'page' ) ).toBe( false );
	} );

	it( 'returns false when both postType hint and editor host are non-event and registry scan finds nothing', () => {
		const postId = 458;

		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostId: () => 999,
					getCurrentPostType: () => 'page',
				};
			}
			if ( 'core' === store ) {
				return {
					getPostType: mockGetPostType,
					// No getPostTypes — registry not loaded.
				};
			}
			return {};
		} );

		expect( hasValidEventId( postId, 'page' ) ).toBe( false );
	} );

	it( 'uses the postType hint when it is event-supporting (Query Loop fast path)', () => {
		const postId = 460;

		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostId: () => 999, // Different from postId.
					// Editor host is non-event — only the hint is event-supporting.
					getCurrentPostType: () => 'page',
				};
			}
			if ( 'core' === store ) {
				return {
					getPostType: mockGetPostType,
					getEntityRecord: ( kind, postTypeName, id ) => {
						if (
							'gatherpress_event' === postTypeName &&
							postId === id
						) {
							return { id: postId, status: 'publish' };
						}
						return null;
					},
				};
			}
			return {};
		} );

		expect( hasValidEventId( postId, 'gatherpress_event' ) ).toBe( true );
	} );

	it( 'returns true when host postType is non-event but override resolves to a published event', () => {
		const postId = 456;

		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostId: () => 999, // Different from postId.
					getCurrentPostType: () => 'page',
				};
			}
			if ( 'core' === store ) {
				return {
					getPostType: mockGetPostType,
					// Registry includes one event-supporting post type.
					getPostTypes: () => [
						{
							slug: 'gatherpress_event',
							supports: { 'gatherpress-event-date': true },
						},
						{ slug: 'page', supports: {} },
					],
					getEntityRecords: ( kind, postTypeName, query ) => {
						if (
							'gatherpress_event' === postTypeName &&
							query?.include?.[ 0 ] === postId
						) {
							return [ { id: postId, status: 'publish' } ];
						}
						return [];
					},
				};
			}
			return {};
		} );

		// postType hint is 'page', but the override target is a real event.
		expect( hasValidEventId( postId, 'page' ) ).toBe( true );
	} );

	it( 'returns false when override target is found but not published', () => {
		const postId = 457;

		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostId: () => 999,
					getCurrentPostType: () => 'page',
				};
			}
			if ( 'core' === store ) {
				return {
					getPostType: mockGetPostType,
					getPostTypes: () => [
						{
							slug: 'gatherpress_event',
							supports: { 'gatherpress-event-date': true },
						},
					],
					getEntityRecords: () => [ { id: postId, status: 'draft' } ],
				};
			}
			return {};
		} );

		expect( hasValidEventId( postId, 'page' ) ).toBe( false );
	} );

	it( 'accepts a useSelect-style select callback as the first argument and uses it for reactive reads', () => {
		const postId = 460;
		// Custom select function that doesn't touch the global @wordpress/data
		// mock — proves the back-compat shim picks up `selectFunc` from the
		// first argument when it's callable.
		const selectFunc = ( store ) => {
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostId: () => 999, // Not the override.
					getCurrentPostType: () => 'gatherpress_event',
				};
			}
			if ( 'core' === store ) {
				return {
					getPostType: mockGetPostType,
					getEntityRecord: ( kind, postTypeName, id ) =>
						'gatherpress_event' === postTypeName && postId === id
							? { id: postId, status: 'publish' }
							: null,
				};
			}
			return {};
		};

		expect( hasValidEventId( selectFunc, postId, 'gatherpress_event' ) ).toBe(
			true,
		);
	} );

	it( 'returns event-supporting status of the editor host when called with a select callback and no postId', () => {
		const selectFunc = ( store ) => {
			if ( 'core/editor' === store ) {
				return { getCurrentPostType: () => 'gatherpress_event' };
			}
			if ( 'core' === store ) {
				return { getPostType: mockGetPostType };
			}
			return {};
		};

		expect( hasValidEventId( selectFunc ) ).toBe( true );
	} );
} );

/**
 * Coverage for findEventPostById.
 */
describe( 'findEventPostById', () => {
	it( 'returns null when postId is falsy', () => {
		const selectFunc = jest.fn();
		expect( findEventPostById( selectFunc, null ) ).toBeNull();
		expect( findEventPostById( selectFunc, 0 ) ).toBeNull();
		expect( selectFunc ).not.toHaveBeenCalled();
	} );

	it( 'returns null when getPostTypes is not loaded yet', () => {
		const selectFunc = ( store ) => {
			if ( 'core' === store ) {
				return { getPostTypes: () => undefined };
			}
			return {};
		};

		expect( findEventPostById( selectFunc, 123 ) ).toBeNull();
	} );

	it( 'returns null when getPostTypes selector is missing entirely', () => {
		const selectFunc = ( store ) => {
			if ( 'core' === store ) {
				return {};
			}
			return {};
		};

		expect( findEventPostById( selectFunc, 123 ) ).toBeNull();
	} );

	it( 'returns the published event from the first event-supporting type that owns the ID', () => {
		const postId = 200;
		const selectFunc = ( store ) => {
			if ( 'core' === store ) {
				return {
					getPostTypes: () => [
						{ slug: 'page', supports: {} },
						{
							slug: 'gatherpress_event',
							supports: { 'gatherpress-event-date': true },
						},
					],
					getEntityRecords: ( kind, postTypeName, query ) =>
						'gatherpress_event' === postTypeName &&
						query?.include?.[ 0 ] === postId
							? [ { id: postId, status: 'publish' } ]
							: [],
				};
			}
			return {};
		};

		const result = findEventPostById( selectFunc, postId );
		expect( result ).toEqual( { id: postId, status: 'publish' } );
	} );

	it( 'skips non-event-supporting post types when scanning', () => {
		const postId = 201;
		const calls = [];
		const selectFunc = ( store ) => {
			if ( 'core' === store ) {
				return {
					getPostTypes: () => [
						{ slug: 'page', supports: {} },
						{ slug: 'post', supports: {} },
						{
							slug: 'gatherpress_event',
							supports: { 'gatherpress-event-date': true },
						},
					],
					getEntityRecords: ( kind, postTypeName ) => {
						calls.push( postTypeName );
						return 'gatherpress_event' === postTypeName
							? [ { id: postId, status: 'publish' } ]
							: [];
					},
				};
			}
			return {};
		};

		findEventPostById( selectFunc, postId );
		expect( calls ).toEqual( [ 'gatherpress_event' ] );
	} );

	it( 'returns null when no event-supporting type owns the ID', () => {
		const selectFunc = ( store ) => {
			if ( 'core' === store ) {
				return {
					getPostTypes: () => [
						{
							slug: 'gatherpress_event',
							supports: { 'gatherpress-event-date': true },
						},
					],
					getEntityRecords: () => [],
				};
			}
			return {};
		};

		expect( findEventPostById( selectFunc, 999 ) ).toBeNull();
	} );

	it( 'returns null when the found post is not published', () => {
		const postId = 202;
		const selectFunc = ( store ) => {
			if ( 'core' === store ) {
				return {
					getPostTypes: () => [
						{
							slug: 'gatherpress_event',
							supports: { 'gatherpress-event-date': true },
						},
					],
					getEntityRecords: () => [ { id: postId, status: 'draft' } ],
				};
			}
			return {};
		};

		expect( findEventPostById( selectFunc, postId ) ).toBeNull();
	} );

	it( 'returns null when getEntityRecords is still loading (returns non-array)', () => {
		const selectFunc = ( store ) => {
			if ( 'core' === store ) {
				return {
					getPostTypes: () => [
						{
							slug: 'gatherpress_event',
							supports: { 'gatherpress-event-date': true },
						},
					],
					getEntityRecords: () => null,
				};
			}
			return {};
		};

		expect( findEventPostById( selectFunc, 123 ) ).toBeNull();
	} );
} );

describe( 'hasEventPast for a recurring event', () => {
	const pastEnd = moment().subtract( 1, 'days' ).format( dateTimeDatabaseFormat );

	/**
	 * Mock an event whose first occurrence ended yesterday, with a saved repeat schedule.
	 *
	 * @since TBD
	 *
	 * @param {Object|undefined} repeat The saved `gatherpress_repeat` value.
	 */
	const mockSeries = ( repeat ) => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'gatherpress/datetime' === store ) {
				return {
					getDateTimeEnd: () => pastEnd,
					getTimezone: () => 'America/New_York',
				};
			}
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostType: () => 'gatherpress_event',
					getCurrentPostAttribute: ( key ) =>
						'gatherpress_repeat' === key ? repeat : undefined,
				};
			}
			if ( 'core' === store ) {
				return { getPostType: mockGetPostType };
			}
			return {};
		} );
	};

	it( 'has not passed while its schedule has occurrences to come', () => {
		mockSeries( { pattern: { frequency: 'weekly' }, ended: false } );

		expect( hasEventPast() ).toBe( false );
	} );

	it( 'has passed once its schedule ended', () => {
		mockSeries( { pattern: { frequency: 'weekly' }, ended: true } );

		expect( hasEventPast() ).toBe( true );
	} );

	it( 'goes by its occurrence when it does not repeat', () => {
		mockSeries( { pattern: null, ended: false } );

		expect( hasEventPast() ).toBe( true );
	} );

	it( 'goes by its occurrence when the schedule is hidden', () => {
		mockSeries( null );

		expect( hasEventPast() ).toBe( true );
	} );

	it( 'has not passed until its last occurrence ends, even when the saved schedule says it ended', () => {
		mockSeries( {
			pattern: { frequency: 'weekly' },
			ended: true,
			last_end: moment().add( 2, 'hours' ).toISOString(),
		} );

		expect( hasEventPast() ).toBe( false );
	} );

	it( 'has passed once its last occurrence ended, even while the saved schedule says it has not', () => {
		mockSeries( {
			pattern: { frequency: 'weekly' },
			ended: false,
			last_end: '2020-01-07T00:00:00+00:00',
		} );

		expect( hasEventPast() ).toBe( true );
	} );

	it( 'has passed once its last occurrence ended', () => {
		mockSeries( {
			pattern: { frequency: 'weekly' },
			ended: true,
			last_end: '2020-01-07T00:00:00+00:00',
		} );

		expect( hasEventPast() ).toBe( true );
	} );

	it( 'goes by its occurrence without the editor store', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'gatherpress/datetime' === store ) {
				return {
					getDateTimeEnd: () => pastEnd,
					getTimezone: () => 'America/New_York',
				};
			}
			return undefined;
		} );

		expect( hasEventPast() ).toBe( false );
	} );
} );

describe( 'watchEventPast', () => {
	it( 'refreshes the notice only when the event starts or stops counting as past', () => {
		const data = require( '@wordpress/data' );
		let repeat = { pattern: { frequency: 'weekly' }, ended: false };

		data.select.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostType: () => 'gatherpress_event',
					getCurrentPostAttribute: () => repeat,
				};
			}
			if ( 'gatherpress/datetime' === store ) {
				return {
					getDateTimeEnd: () => moment().subtract( 1, 'days' ).format( dateTimeDatabaseFormat ),
					getTimezone: () => 'America/New_York',
				};
			}
			if ( 'core' === store ) {
				return { getPostType: mockGetPostType };
			}
			return {};
		} );

		const unsubscribe = jest.fn();
		data.subscribe.mockReturnValue( unsubscribe );

		expect( watchEventPast() ).toBe( unsubscribe );

		const listener = data.subscribe.mock.calls[ 0 ][ 0 ];
		const { removeNotice } = data.dispatch( 'core/notices' );

		removeNotice.mockClear();
		listener();
		expect( removeNotice ).not.toHaveBeenCalled();

		// A save that returns the schedule again, with the same answer.
		repeat = { pattern: { frequency: 'weekly' }, ended: false };
		listener();
		expect( removeNotice ).not.toHaveBeenCalled();

		repeat = { pattern: { frequency: 'weekly' }, ended: true };
		listener();
		expect( removeNotice ).toHaveBeenCalledWith( 'gatherpress_event_past' );
	} );
} );

/**
 * Coverage for hasEventPast.
 */
describe( 'hasEventPast', () => {
	it( 'returns true', () => {
		const pastEnd = moment()
			.subtract( 1, 'days' )
			.format( dateTimeDatabaseFormat );

		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'gatherpress/datetime' === store ) {
				return {
					getDateTimeEnd: () => pastEnd,
					getTimezone: () => 'America/New_York',
				};
			}
			if ( 'core/editor' === store ) {
				return { getCurrentPostType: () => 'gatherpress_event' };
			}
			if ( 'core' === store ) {
				return { getPostType: mockGetPostType };
			}
			return {};
		} );

		expect( hasEventPast() ).toBe( true );
	} );

	it( 'returns false', () => {
		const futureEnd = moment()
			.add( 1, 'days' )
			.format( dateTimeDatabaseFormat );

		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'gatherpress/datetime' === store ) {
				return {
					getDateTimeEnd: () => futureEnd,
					getTimezone: () => 'America/New_York',
				};
			}
			if ( 'core/editor' === store ) {
				return { getCurrentPostType: () => 'gatherpress_event' };
			}
			if ( 'core' === store ) {
				return { getPostType: mockGetPostType };
			}
			return {};
		} );

		expect( hasEventPast() ).toBe( false );
	} );

	it( 'returns false when the stored end is undefined (?? fallback)', () => {
		// Drives the `?? ''` fallback on the optional-chained store call. With
		// getDateTimeEnd returning undefined, the helper falls back to '' which
		// moment() treats as Invalid Date — `now > NaN` is false, so the past
		// check resolves to false rather than throwing.
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'gatherpress/datetime' === store ) {
				return {
					getDateTimeEnd: () => undefined,
					getTimezone: () => 'America/New_York',
				};
			}
			if ( 'core/editor' === store ) {
				return { getCurrentPostType: () => 'gatherpress_event' };
			}
			if ( 'core' === store ) {
				return { getPostType: mockGetPostType };
			}
			return {};
		} );

		expect( hasEventPast() ).toBe( false );
	} );
} );

/**
 * Coverage for hasEventPastNotice.
 */
describe( 'hasEventPastNotice', () => {
	it( 'no notice if not set', () => {
		hasEventPastNotice();

		expect( dispatch( 'core/notices' ).createNotice ).not.toHaveBeenCalled();
	} );

	it( 'notice is set', () => {
		const pastEnd = moment()
			.subtract( 1, 'days' )
			.format( dateTimeDatabaseFormat );

		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'gatherpress/datetime' === store ) {
				return {
					getDateTimeEnd: () => pastEnd,
					getTimezone: () => 'America/New_York',
				};
			}
			if ( 'core/editor' === store ) {
				return { getCurrentPostType: () => 'gatherpress_event' };
			}
			if ( 'core' === store ) {
				return { getPostType: mockGetPostType };
			}
			return {};
		} );

		hasEventPastNotice();

		expect( dispatch( 'core/notices' ).createNotice ).toHaveBeenCalledWith(
			'warning',
			'Event has already passed.',
			{
				id: 'gatherpress_event_past',
				isDismissible: false,
			},
		);
	} );

	it( 'notice uses the post type singular label', () => {
		const pastEnd = moment()
			.subtract( 1, 'days' )
			.format( dateTimeDatabaseFormat );

		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'gatherpress/datetime' === store ) {
				return {
					getDateTimeEnd: () => pastEnd,
					getTimezone: () => 'America/New_York',
				};
			}
			if ( 'core/editor' === store ) {
				return { getCurrentPostType: () => 'production' };
			}
			if ( 'core' === store ) {
				return {
					getPostType: ( slug ) => {
						if ( 'production' === slug ) {
							return {
								supports: { 'gatherpress-event-date': true },
								labels: { singular_name: 'Production' },
							};
						}
						return mockGetPostType( slug );
					},
				};
			}
			return {};
		} );

		hasEventPastNotice();

		expect( dispatch( 'core/notices' ).createNotice ).toHaveBeenCalledWith(
			'warning',
			'Production has already passed.',
			{
				id: 'gatherpress_event_past',
				isDismissible: false,
			},
		);
	} );
} );

/**
 * Coverage for getEventMeta.
 */
describe( 'getEventMeta', () => {
	let mockSelect;

	/**
	 * Builds a `core` store mock whose registry declares event-date support on
	 * both the standard event type and a "production" companion type, and whose
	 * `include` lookup answers from `recordsByType`.
	 *
	 * @param {Object} recordsByType Post records keyed by post type slug.
	 *
	 * @return {Object} The `core` store mock.
	 */
	function mockCoreWithEventTypes( recordsByType ) {
		return {
			getPostType: mockGetPostType,
			getPostTypes: () => [
				{ slug: 'page', supports: {} },
				{
					slug: 'gatherpress_event',
					supports: { 'gatherpress-event-date': true },
				},
				{
					slug: 'production',
					supports: { 'gatherpress-event-date': true },
				},
			],
			getEntityRecords: ( kind, slug, query ) =>
				( recordsByType[ slug ] ?? [] ).filter( ( record ) =>
					query?.include?.includes( record.id ),
				),
		};
	}

	beforeEach( () => {
		// Create mock select function.
		mockSelect = jest.fn( ( store ) => {
			if ( 'core' === store ) {
				return mockCoreWithEventTypes( {} );
			}
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostType: jest.fn(),
					getEditedPostAttribute: jest.fn(),
				};
			}
			return {};
		} );
	} );

	it( 'should return defaults when no post is an event', () => {
		mockSelect.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostType: jest.fn( () => 'post' ),
					getEditedPostAttribute: jest.fn(),
				};
			}
			if ( 'core' === store ) {
				return { getPostType: mockGetPostType };
			}
			return {};
		} );

		const result = getEventMeta( mockSelect, null, {} );

		expect( result ).toEqual( {
			guestLimit: 0,
			enableRsvp: true,
			enableAnonymousRsvp: false,
		} );
	} );

	it( "should get the occurrence's live RSVP settings in one occurrence's editor", () => {
		mockSelect.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostType: jest.fn( () => 'gatherpress_override' ),
					getCurrentPostId: jest.fn( () => 99 ),
					getCurrentPostAttribute: jest.fn( () => ( { id: 7, post_type: 'gatherpress_event' } ) ),
					getEditedPostAttribute: jest.fn( ( attr ) =>
						'meta' === attr
							? { gatherpress_guest_limit: 3, gatherpress_enable_rsvp: 0 }
							: null,
					),
				};
			}
			if ( 'core' === store ) {
				return { getPostType: mockGetPostType };
			}
			return {};
		} );

		expect( getEventMeta( mockSelect, 7, {} ) ).toEqual( {
			guestLimit: 3,
			enableRsvp: false,
			enableAnonymousRsvp: false,
		} );
	} );

	it( "in an occurrence's editor, reads another occurrence of the same event as saved, and its own row as edited", () => {
		mockSelect.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostType: jest.fn( () => 'gatherpress_override' ),
					getCurrentPostId: jest.fn( () => 99 ),
					getCurrentPostAttribute: jest.fn( () => ( {
						id: 7,
						post_type: 'gatherpress_event',
						recurrence_id: '20990105T190000',
					} ) ),
					getEditedPostAttribute: jest.fn( () => ( { gatherpress_guest_limit: 3, gatherpress_enable_rsvp: 0 } ) ),
				};
			}
			if ( 'core' === store ) {
				return mockCoreWithEventTypes( {
					gatherpress_event: [
						{ id: 7, status: 'publish', meta: { gatherpress_guest_limit: 8, gatherpress_enable_rsvp: 1 } },
					],
				} );
			}
			return {};
		} );

		const row = ( recurrenceId ) => ( { post_id: 7, recurrence_id: recurrenceId } );

		expect( getEventMeta( mockSelect, 7, {}, null, row( '20990112T190000' ) ) ).toEqual( {
			guestLimit: 8,
			enableRsvp: true,
			enableAnonymousRsvp: false,
		} );
		expect(
			getEventMeta( mockSelect, 7, {}, { gatherpress_guest_limit: 0 }, row( '20990112T190000' ) ),
		).toEqual( {
			guestLimit: 0,
			enableRsvp: true,
			enableAnonymousRsvp: false,
		} );
		expect( getEventMeta( mockSelect, 7, {}, null, row( '20990105T190000' ) ) ).toEqual( {
			guestLimit: 3,
			enableRsvp: false,
			enableAnonymousRsvp: false,
		} );
		expect( getEventMeta( mockSelect, 7, {}, null, { post_id: 12, recurrence_id: '20990112T190000' } ) ).toEqual( {
			guestLimit: 3,
			enableRsvp: false,
			enableAnonymousRsvp: false,
		} );
	} );

	it( "in the event's editor, gives a row of one of its occurrences that occurrence's own settings over the live ones", () => {
		const edited = { gatherpress_guest_limit: 8, gatherpress_enable_rsvp: 1 };
		const editorOf = ( postType, attribute ) => ( {
			getCurrentPostType: jest.fn( () => postType ),
			getCurrentPostId: jest.fn( () => ( 'gatherpress_override' === postType ? 99 : 7 ) ),
			getCurrentPostAttribute: jest.fn( () => attribute ),
			getEditedPostAttribute: jest.fn( () => edited ),
		} );
		const row = { post_id: 7, recurrence_id: '20990112T190000' };
		let editor = editorOf( 'gatherpress_event', null );

		mockSelect.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return editor;
			}
			if ( 'core' === store ) {
				return mockCoreWithEventTypes( { gatherpress_event: [ { id: 7, status: 'publish', meta: edited } ] } );
			}
			return {};
		} );

		expect( getEventMeta( mockSelect, 7, {}, { gatherpress_guest_limit: 0 }, row ).guestLimit ).toBe( 0 );
		expect( getEventMeta( mockSelect, 7, {}, null, row ).guestLimit ).toBe( 8 );

		// The edited occurrence's own row keeps the live settings.
		editor = editorOf( 'gatherpress_override', { id: 7, post_type: 'gatherpress_event', recurrence_id: row.recurrence_id } );

		expect( getEventMeta( mockSelect, 7, {}, { gatherpress_guest_limit: 0 }, row ).guestLimit ).toBe( 8 );
	} );

	it( 'should get live editor data when current post is an event (no override)', () => {
		mockSelect.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostType: jest.fn( () => 'gatherpress_event' ),
					getEditedPostAttribute: jest.fn( ( attr ) => {
						if ( 'meta' === attr ) {
							return {
								gatherpress_guest_limit: 5,
								gatherpress_enable_anonymous_rsvp: true,
							};
						}
						return null;
					} ),
				};
			}
			if ( 'core' === store ) {
				return { getPostType: mockGetPostType };
			}
			return {};
		} );

		const result = getEventMeta( mockSelect, null, {} );

		expect( result ).toEqual( {
			guestLimit: 5,
			enableRsvp: true,
			enableAnonymousRsvp: true,
		} );
	} );

	it( 'should get live editor data when postId from context matches current post', () => {
		mockSelect.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostType: jest.fn( () => 'gatherpress_event' ),
					getCurrentPostId: jest.fn( () => 123 ),
					getEditedPostAttribute: jest.fn( ( attr ) => {
						if ( 'meta' === attr ) {
							return {
								gatherpress_guest_limit: 10,
								gatherpress_enable_anonymous_rsvp: false,
							};
						}
						return null;
					} ),
				};
			}
			if ( 'core' === store ) {
				return { getPostType: mockGetPostType };
			}
			return {};
		} );

		// PostId from context, but no explicit override in attributes.
		const result = getEventMeta( mockSelect, 123, {} );

		expect( result ).toEqual( {
			guestLimit: 10,
			enableRsvp: true,
			enableAnonymousRsvp: false,
		} );
	} );

	it( "should get another event's saved settings for a block showing it, such as a Query Loop row", () => {
		mockSelect.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostType: jest.fn( () => 'gatherpress_event' ),
					getCurrentPostId: jest.fn( () => 123 ),
					getEditedPostAttribute: jest.fn( () => ( { gatherpress_guest_limit: 10 } ) ),
				};
			}
			if ( 'core' === store ) {
				return mockCoreWithEventTypes( {
					gatherpress_event: [
						{
							id: 456,
							status: 'publish',
							meta: { gatherpress_guest_limit: 2, gatherpress_enable_rsvp: 0 },
						},
					],
				} );
			}
			return {};
		} );

		expect( getEventMeta( mockSelect, 456, {} ) ).toEqual( {
			guestLimit: 2,
			enableRsvp: false,
			enableAnonymousRsvp: false,
		} );
	} );

	it( "should put an occurrence's own settings before its event's saved ones, in a row of a list of each occurrence", () => {
		mockSelect.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostType: jest.fn( () => 'page' ),
					getCurrentPostId: jest.fn( () => 123 ),
					getEditedPostAttribute: jest.fn(),
				};
			}
			if ( 'core' === store ) {
				return mockCoreWithEventTypes( {
					gatherpress_event: [
						{
							id: 456,
							status: 'publish',
							meta: { gatherpress_guest_limit: 2, gatherpress_enable_rsvp: 1, gatherpress_enable_anonymous_rsvp: true },
						},
					],
				} );
			}
			return {};
		} );

		expect( getEventMeta( mockSelect, 456, {}, { gatherpress_guest_limit: 5, gatherpress_enable_rsvp: 0 } ) ).toEqual( {
			guestLimit: 5,
			enableRsvp: false,
			enableAnonymousRsvp: true,
		} );
		expect( getEventMeta( mockSelect, 456, {}, undefined ) ).toEqual( {
			guestLimit: 2,
			enableRsvp: true,
			enableAnonymousRsvp: true,
		} );
	} );

	it( 'should get saved data when attributes.postId is explicitly set (override)', () => {
		mockSelect.mockImplementation( ( store ) => {
			if ( 'core' === store ) {
				return mockCoreWithEventTypes( {
					gatherpress_event: [
						{
							id: 456,
							status: 'publish',
							meta: {
								gatherpress_guest_limit: 20,
								gatherpress_enable_anonymous_rsvp: true,
							},
						},
					],
				} );
			}
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostType: jest.fn( () => 'gatherpress_event' ),
					getEditedPostAttribute: jest.fn(),
				};
			}
			return {};
		} );

		// Explicit override via attributes.postId.
		const result = getEventMeta( mockSelect, 456, { postId: 456 } );

		expect( result ).toEqual( {
			guestLimit: 20,
			enableRsvp: true,
			enableAnonymousRsvp: true,
		} );
	} );

	it( 'should read the override from a companion post type with event-date support', () => {
		mockSelect.mockImplementation( ( store ) => {
			if ( 'core' === store ) {
				return mockCoreWithEventTypes( {
					production: [
						{
							id: 456,
							status: 'publish',
							meta: {
								gatherpress_guest_limit: 7,
								gatherpress_enable_rsvp: 0,
								gatherpress_enable_anonymous_rsvp: false,
							},
						},
					],
				} );
			}
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostType: jest.fn( () => 'page' ),
					getEditedPostAttribute: jest.fn(),
				};
			}
			return {};
		} );

		const result = getEventMeta( mockSelect, 456, { postId: 456 } );

		expect( result ).toEqual( {
			guestLimit: 7,
			enableRsvp: false,
			enableAnonymousRsvp: false,
		} );
	} );

	it( 'should return defaults when the override points at an unpublished event', () => {
		mockSelect.mockImplementation( ( store ) => {
			if ( 'core' === store ) {
				return mockCoreWithEventTypes( {
					gatherpress_event: [
						{
							id: 456,
							status: 'draft',
							meta: {
								gatherpress_guest_limit: 20,
								gatherpress_enable_anonymous_rsvp: true,
							},
						},
					],
				} );
			}
			return {};
		} );

		const result = getEventMeta( mockSelect, 456, { postId: 456 } );

		expect( result ).toEqual( {
			guestLimit: 0,
			enableRsvp: true,
			enableAnonymousRsvp: false,
		} );
	} );

	it( 'should handle missing meta gracefully', () => {
		mockSelect.mockImplementation( ( store ) => {
			if ( 'core' === store ) {
				return mockCoreWithEventTypes( {
					gatherpress_event: [ { id: 789, status: 'publish', meta: {} } ],
				} );
			}
			return {};
		} );

		const result = getEventMeta( mockSelect, 789, { postId: 789 } );

		expect( result ).toEqual( {
			guestLimit: 0,
			enableRsvp: true,
			enableAnonymousRsvp: false,
		} );
	} );

	it( 'should handle null post gracefully', () => {
		mockSelect.mockImplementation( ( store ) => {
			if ( 'core' === store ) {
				return mockCoreWithEventTypes( {} );
			}
			return {};
		} );

		const result = getEventMeta( mockSelect, 999, { postId: 999 } );

		expect( result ).toEqual( {
			guestLimit: 0,
			enableRsvp: true,
			enableAnonymousRsvp: false,
		} );
	} );

	it( 'should convert truthy values to boolean for enableAnonymousRsvp', () => {
		mockSelect.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostType: jest.fn( () => 'gatherpress_event' ),
					getEditedPostAttribute: jest.fn( ( attr ) => {
						if ( 'meta' === attr ) {
							return {
								gatherpress_guest_limit: 3,
								gatherpress_enable_anonymous_rsvp: 1, // Truthy number.
							};
						}
						return null;
					} ),
				};
			}
			if ( 'core' === store ) {
				return { getPostType: mockGetPostType };
			}
			return {};
		} );

		const result = getEventMeta( mockSelect, null, {} );

		expect( result.enableAnonymousRsvp ).toBe( true );
	} );

	it( 'should convert falsy values to boolean for enableAnonymousRsvp', () => {
		mockSelect.mockImplementation( ( store ) => {
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostType: jest.fn( () => 'gatherpress_event' ),
					getEditedPostAttribute: jest.fn( ( attr ) => {
						if ( 'meta' === attr ) {
							return {
								gatherpress_guest_limit: 3,
								gatherpress_enable_anonymous_rsvp: 0, // Falsy number.
							};
						}
						return null;
					} ),
				};
			}
			if ( 'core' === store ) {
				return { getPostType: mockGetPostType };
			}
			return {};
		} );

		const result = getEventMeta( mockSelect, null, {} );

		expect( result.enableAnonymousRsvp ).toBe( false );
	} );
} );

/**
 * Coverage for hasOnlineEventTerm.
 *
 * Two sources feed the check: the post's venue terms (from the current editor
 * post, or from the post an override points at) and the pre-resolved
 * online-event term ID exposed as
 * `select('core/editor').getEditorSettings().gatherpress.config.onlineEventTermIds`.
 * hasOnlineEventTerm reads that field instead of issuing a taxonomy REST
 * lookup on every render (#2047).
 */
describe( 'hasOnlineEventTerm', () => {
	/**
	 * Builds a `core/editor` store mock whose settings expose the sentinel ID.
	 *
	 * @param {number|null} onlineTermId Sentinel term ID, or null for "not seeded".
	 *
	 * @return {Object} The `core/editor` store mock.
	 */
	const mockEditorWithOnlineId = ( onlineTermId ) => ( {
		getCurrentPostType: () => 'gatherpress_event',
		getEditedPostAttribute: () => undefined,
		getEditorSettings: () => ( {
			gatherpress: {
				config: {
					onlineEventTermIds:
						null === onlineTermId
							? {}
							: { gatherpress_venue: onlineTermId },
				},
			},
		} ),
	} );

	/**
	 * Builds a `core` store mock for the override path: the registry declares
	 * event-date support on the standard event type and a "production"
	 * companion type, and the `include` lookup returns `post` only from the
	 * post type that owns it.
	 *
	 * `taxonomies` collects the taxonomy slug of every taxonomy-kind
	 * `getEntityRecords` call. The merged implementation reads the sentinel ID
	 * from editor settings, so the collection must stay empty: a non-empty
	 * array means a REST taxonomy lookup crept back in.
	 *
	 * @param {Object}      options            Mock options.
	 * @param {Object|null} options.post       The post the override resolves to, if any.
	 * @param {string[]}    options.taxonomies Collects the taxonomy slug of each term lookup.
	 *
	 * @return {Object} The `core` store mock.
	 */
	function mockCoreForOverride( { post = null, taxonomies = [] } = {} ) {
		return {
			getPostType: mockGetPostType,
			getPostTypes: () => [
				{
					slug: 'gatherpress_event',
					supports: { 'gatherpress-event-date': true },
				},
				{
					slug: 'production',
					supports: { 'gatherpress-event-date': true },
				},
			],
			getEntityRecords: ( kind, slug, query ) => {
				if ( 'taxonomy' === kind ) {
					taxonomies.push( slug );
					return [];
				}

				return post?.type === slug && query?.include?.includes( post.id )
					? [ post ]
					: [];
			},
		};
	}

	it( 'returns false when the editor settings have no sentinel id', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core' === store ) {
				return {
					getPostType: mockGetPostType,
				};
			}
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostType: () => 'gatherpress_event',
					getEditedPostAttribute: () => [ 42 ],
					getEditorSettings: () => ( {
						gatherpress: { config: { onlineEventTermIds: {} } },
					} ),
				};
			}
			return {};
		} );

		expect( hasOnlineEventTerm() ).toBe( false );
	} );

	it( 'returns false when the editor settings have no gatherpress config at all', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core' === store ) {
				return {
					getPostType: mockGetPostType,
				};
			}
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostType: () => 'gatherpress_event',
					getEditedPostAttribute: () => [ 42 ],
					getEditorSettings: () => ( {} ),
				};
			}
			return {};
		} );

		expect( hasOnlineEventTerm() ).toBe( false );
	} );

	it( 'returns false when the sentinel map has no entry for the venue post type', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core' === store ) {
				return {
					getPostType: mockGetPostType,
				};
			}
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostType: () => 'gatherpress_event',
					getEditedPostAttribute: () => [ 42 ],
					getEditorSettings: () => ( {
						gatherpress: {
							config: { onlineEventTermIds: { location: 42 } },
						},
					} ),
				};
			}
			return {};
		} );

		expect( hasOnlineEventTerm() ).toBe( false );
	} );

	it( 'returns false when postId provided but post not found', () => {
		const taxonomies = [];
		const getEditorSettings = jest.fn();

		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core' === store ) {
				return mockCoreForOverride( { taxonomies } );
			}
			if ( 'core/editor' === store ) {
				return { getEditorSettings };
			}
			return {};
		} );

		expect( hasOnlineEventTerm( 123 ) ).toBe( false );
		// Bails before reading settings or issuing a taxonomy lookup.
		expect( getEditorSettings ).not.toHaveBeenCalled();
		expect( taxonomies ).toEqual( [] );
	} );

	it( 'returns false when the override points at an unpublished event', () => {
		const taxonomies = [];

		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core' === store ) {
				return mockCoreForOverride( {
					post: {
						id: 123,
						type: 'gatherpress_event',
						status: 'draft',
						_gatherpress_venue: [ 42 ],
					},
					taxonomies,
				} );
			}
			if ( 'core/editor' === store ) {
				return mockEditorWithOnlineId( 42 );
			}
			return {};
		} );

		expect( hasOnlineEventTerm( 123 ) ).toBe( false );
		expect( taxonomies ).toEqual( [] );
	} );

	it( 'returns false when postId provided but post has no venue terms', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core' === store ) {
				return mockCoreForOverride( {
					post: {
						id: 123,
						type: 'gatherpress_event',
						status: 'publish',
						_gatherpress_venue: [],
					},
				} );
			}
			if ( 'core/editor' === store ) {
				return mockEditorWithOnlineId( 42 );
			}
			return {};
		} );

		expect( hasOnlineEventTerm( 123 ) ).toBe( false );
	} );

	it( 'returns false when postId provided but venue terms undefined', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core' === store ) {
				return mockCoreForOverride( {
					post: { id: 123, type: 'gatherpress_event', status: 'publish' },
				} );
			}
			if ( 'core/editor' === store ) {
				return mockEditorWithOnlineId( 42 );
			}
			return {};
		} );

		expect( hasOnlineEventTerm( 123 ) ).toBe( false );
	} );

	it( 'returns true when postId provided and has matching online-event term', () => {
		const onlineTermId = 42;
		const taxonomies = [];

		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core' === store ) {
				return mockCoreForOverride( {
					post: {
						id: 123,
						type: 'gatherpress_event',
						status: 'publish',
						_gatherpress_venue: [ onlineTermId ],
					},
					taxonomies,
				} );
			}
			if ( 'core/editor' === store ) {
				return mockEditorWithOnlineId( onlineTermId );
			}
			return {};
		} );

		expect( hasOnlineEventTerm( 123 ) ).toBe( true );
		expect( taxonomies ).toEqual( [] );
	} );

	it( 'derives the venue taxonomy from the post type that owns the override', () => {
		const onlineTermId = 42;
		const taxonomies = [];

		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core' === store ) {
				return mockCoreForOverride( {
					post: {
						id: 123,
						type: 'production',
						status: 'publish',
						_location: [ onlineTermId ],
					},
					taxonomies,
				} );
			}
			if ( 'core/editor' === store ) {
				return {
					// The editor has a page open; the override is what carries the event type.
					getCurrentPostType: () => 'page',
					getEditorSettings: () => ( {
						gatherpress: {
							config: {
								venuePostTypes: { production: 'location' },
								onlineEventTermIds: { location: onlineTermId },
							},
						},
					} ),
				};
			}
			return {};
		} );

		expect( hasOnlineEventTerm( 123 ) ).toBe( true );
		expect( taxonomies ).toEqual( [] );
	} );

	it( 'returns false when postId provided but term does not match', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core' === store ) {
				return mockCoreForOverride( {
					post: {
						id: 123,
						type: 'gatherpress_event',
						status: 'publish',
						_gatherpress_venue: [ 99 ], // Different term ID.
					},
				} );
			}
			if ( 'core/editor' === store ) {
				return mockEditorWithOnlineId( 42 );
			}
			return {};
		} );

		expect( hasOnlineEventTerm( 123 ) ).toBe( false );
	} );

	it( 'returns false when no postId and current post is not event', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core' === store ) {
				return {
					getPostType: mockGetPostType,
				};
			}
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostType: () => 'post',
					getEditorSettings: () => ( {
						gatherpress: {
							config: {
								onlineEventTermIds: { gatherpress_venue: 42 },
							},
						},
					} ),
				};
			}
			return {};
		} );

		expect( hasOnlineEventTerm() ).toBe( false );
	} );

	it( 'returns false when no postId, current post is event but no venue terms', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core' === store ) {
				return {
					getPostType: mockGetPostType,
				};
			}
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostType: () => 'gatherpress_event',
					getEditedPostAttribute: () => [],
					getEditorSettings: () => ( {
						gatherpress: {
							config: {
								onlineEventTermIds: { gatherpress_venue: 42 },
							},
						},
					} ),
				};
			}
			return {};
		} );

		expect( hasOnlineEventTerm() ).toBe( false );
	} );

	it( 'returns false when no postId, current post is event but venue terms undefined', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core' === store ) {
				return {
					getPostType: mockGetPostType,
				};
			}
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostType: () => 'gatherpress_event',
					getEditedPostAttribute: () => undefined,
					getEditorSettings: () => ( {
						gatherpress: {
							config: {
								onlineEventTermIds: { gatherpress_venue: 42 },
							},
						},
					} ),
				};
			}
			return {};
		} );

		expect( hasOnlineEventTerm() ).toBe( false );
	} );

	it( 'returns true when no postId, current post is event with online-event term', () => {
		const onlineTermId = 42;

		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core' === store ) {
				return {
					getPostType: mockGetPostType,
				};
			}
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostType: () => 'gatherpress_event',
					getEditedPostAttribute: () => [ onlineTermId ],
					getEditorSettings: () => ( {
						gatherpress: {
							config: {
								onlineEventTermIds: {
									gatherpress_venue: onlineTermId,
								},
							},
						},
					} ),
				};
			}
			return {};
		} );

		expect( hasOnlineEventTerm() ).toBe( true );
	} );

	it( 'returns false when no postId, current post is event but term does not match', () => {
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core' === store ) {
				return {
					getPostType: mockGetPostType,
				};
			}
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostType: () => 'gatherpress_event',
					getEditedPostAttribute: () => [ 99 ], // Different term ID.
					getEditorSettings: () => ( {
						gatherpress: {
							config: {
								onlineEventTermIds: { gatherpress_venue: 42 },
							},
						},
					} ),
				};
			}
			return {};
		} );

		expect( hasOnlineEventTerm() ).toBe( false );
	} );

	it( 'handles string comparison for term IDs correctly', () => {
		// Term IDs might be strings or numbers - verify comparison works.
		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core' === store ) {
				return {
					getPostType: mockGetPostType,
				};
			}
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostType: () => 'gatherpress_event',
					getEditedPostAttribute: () => [ '42' ], // String.
					getEditorSettings: () => ( {
						gatherpress: {
							config: {
								onlineEventTermIds: { gatherpress_venue: 42 },
							},
						},
					} ),
				};
			}
			return {};
		} );

		expect( hasOnlineEventTerm() ).toBe( true );
	} );

	it( 'handles multiple venue terms including online-event', () => {
		const onlineTermId = 42;

		require( '@wordpress/data' ).select.mockImplementation( ( store ) => {
			if ( 'core' === store ) {
				return mockCoreForOverride( {
					post: {
						id: 123,
						type: 'gatherpress_event',
						status: 'publish',
						_gatherpress_venue: [ 10, onlineTermId, 20 ], // Multiple terms.
					},
				} );
			}
			if ( 'core/editor' === store ) {
				return mockEditorWithOnlineId( onlineTermId );
			}
			return {};
		} );

		expect( hasOnlineEventTerm( 123 ) ).toBe( true );
	} );
} );

/**
 * Coverage for isPerEventRsvpMode.
 */
describe( 'isPerEventRsvpMode', () => {
	it( 'returns true for per_event_enabled', () => {
		expect( isPerEventRsvpMode( 'per_event_enabled' ) ).toBe( true );
	} );

	it( 'returns true for per_event_disabled', () => {
		expect( isPerEventRsvpMode( 'per_event_disabled' ) ).toBe( true );
	} );

	it( 'returns false for enabled', () => {
		expect( isPerEventRsvpMode( 'enabled' ) ).toBe( false );
	} );

	it( 'returns false for disabled', () => {
		expect( isPerEventRsvpMode( 'disabled' ) ).toBe( false );
	} );
} );

/**
 * Coverage for isOpenRsvpEnabled.
 */
describe( 'isOpenRsvpEnabled', () => {
	it( 'returns true when enableOpenRsvp is true', () => {
		expect( isOpenRsvpEnabled( true ) ).toBe( true );
	} );

	it( 'returns false when enableOpenRsvp is false', () => {
		expect( isOpenRsvpEnabled( false ) ).toBe( false );
	} );

	it( 'returns false when enableOpenRsvp is undefined', () => {
		expect( isOpenRsvpEnabled( undefined ) ).toBe( false );
	} );

	it( 'returns false for truthy non-boolean values', () => {
		expect( isOpenRsvpEnabled( 1 ) ).toBe( false );
		expect( isOpenRsvpEnabled( 'true' ) ).toBe( false );
	} );
} );

/**
 * Coverage for isRsvpEnabledForEvent.
 */
describe( 'isRsvpEnabledForEvent', () => {
	it( 'returns true for enabled mode regardless of enableRsvp', () => {
		expect( isRsvpEnabledForEvent( 'enabled', true ) ).toBe( true );
		expect( isRsvpEnabledForEvent( 'enabled', false ) ).toBe( true );
	} );

	it( 'returns true for per_event_enabled when enableRsvp is true', () => {
		expect( isRsvpEnabledForEvent( 'per_event_enabled', true ) ).toBe( true );
	} );

	it( 'returns false for per_event_enabled when enableRsvp is false', () => {
		expect( isRsvpEnabledForEvent( 'per_event_enabled', false ) ).toBe( false );
	} );

	it( 'returns true for per_event_disabled when enableRsvp is true', () => {
		expect( isRsvpEnabledForEvent( 'per_event_disabled', true ) ).toBe( true );
	} );

	it( 'returns false for per_event_disabled when enableRsvp is false', () => {
		expect( isRsvpEnabledForEvent( 'per_event_disabled', false ) ).toBe( false );
	} );

	it( 'returns false for disabled mode regardless of enableRsvp', () => {
		expect( isRsvpEnabledForEvent( 'disabled', true ) ).toBe( false );
		expect( isRsvpEnabledForEvent( 'disabled', false ) ).toBe( false );
	} );
} );

describe( 'isEditedEvent', () => {
	/**
	 * A `select` for an editor on a post, with an occurrence's event when it's an occurrence.
	 *
	 * @param {number}      postId   The edited post's ID.
	 * @param {string}      postType The edited post's type.
	 * @param {Object|null} series   The occurrence's event.
	 *
	 * @return {Function} The `select`.
	 */
	const editorOn = ( postId, postType, series = null ) => () => ( {
		getCurrentPostId: () => postId,
		getCurrentPostType: () => postType,
		getCurrentPostAttribute: () => series,
	} );

	it( 'is the post being edited, in or out of a Query Loop', () => {
		expect( isEditedEvent( 5, false, editorOn( 5, 'gatherpress_event' ) ) ).toBe( true );
		expect( isEditedEvent( 5, true, editorOn( 5, 'gatherpress_event' ) ) ).toBe( true );
		expect( isEditedEvent( 6, false, editorOn( 5, 'gatherpress_event' ) ) ).toBe( false );
		expect( isEditedEvent( null, false, editorOn( 5, 'gatherpress_event' ) ) ).toBe( false );
	} );

	it( "is an occurrence's event for a block in the occurrence's content, but not for a Query Loop row", () => {
		const select = editorOn( 99, 'gatherpress_override', { id: 7, post_type: 'gatherpress_event' } );

		expect( isEditedEvent( 7, false, select ) ).toBe( true );
		expect( isEditedEvent( 7, true, select ) ).toBe( false );
	} );

	it( 'reads the editor itself without a select', () => {
		jest.requireMock( '@wordpress/data' ).select.mockImplementation( editorOn( 5, 'gatherpress_event' ) );

		expect( isEditedEvent( 5, false ) ).toBe( true );
		expect( isEditedEvent( 6, false ) ).toBe( false );
	} );
} );

describe( 'getEditedOccurrence', () => {
	const series = { id: 7, post_type: 'gatherpress_event', recurrence_id: '20990112T190000' };

	/**
	 * A `select` for an editor on a post of the given type.
	 *
	 * @param {string}      postType The edited post's type.
	 * @param {Object|null} field    The post's `gatherpress_series` field.
	 *
	 * @return {Function} The `select`.
	 */
	const editorOn = ( postType, field = series ) => () => ( {
		getCurrentPostType: () => postType,
		getCurrentPostAttribute: () => field,
	} );

	it( "is the occurrence being edited for a block showing the occurrence's event", () => {
		expect( getEditedOccurrence( 7, editorOn( OVERRIDE_POST_TYPE ) ) ).toBe( '20990112T190000' );
	} );

	it( 'is no occurrence for another event, or without an event', () => {
		expect( getEditedOccurrence( 8, editorOn( OVERRIDE_POST_TYPE ) ) ).toBeNull();
		expect( getEditedOccurrence( null, editorOn( OVERRIDE_POST_TYPE ) ) ).toBeNull();
	} );

	it( "is no occurrence outside an occurrence's editor, or before the occurrence is known", () => {
		expect( getEditedOccurrence( 7, editorOn( 'gatherpress_event' ) ) ).toBeNull();
		expect( getEditedOccurrence( 7, editorOn( OVERRIDE_POST_TYPE, { id: 7 } ) ) ).toBeNull();
	} );

	it( "reads the editor's own state by default", () => {
		require( '@wordpress/data' ).select.mockImplementation( editorOn( OVERRIDE_POST_TYPE ) );

		expect( getEditedOccurrence( 7 ) ).toBe( '20990112T190000' );
	} );
} );

describe( 'getShownOccurrence', () => {
	const row = { postId: 7, postType: 'gatherpress_event', 'gatherpress/occurrence': { post_id: 7, recurrence_id: '20990119T190000' } };

	/**
	 * A `select` for an editor on an occurrence, with the event records `core` has.
	 *
	 * @param {Object} records Event records keyed by ID.
	 *
	 * @return {Function} The `select`.
	 */
	const selectWith = ( records = { 7: { gatherpress_repeat: { pattern: { frequency: 'weekly' } } } } ) => ( store ) =>
		'core' === store
			? { getEntityRecord: ( kind, name, id ) => ( 'gatherpress_event' === name ? records[ id ] : undefined ) }
			: {
				getCurrentPostType: () => OVERRIDE_POST_TYPE,
				getCurrentPostAttribute: () => ( { id: 7, recurrence_id: '20990112T190000' } ),
			};

	it( "is a repeating event's row's occurrence in a Query Loop", () => {
		expect( getShownOccurrence( row, 7, true, selectWith() ) ).toBe( '20990119T190000' );
	} );

	it( "is no occurrence for a row of an event that doesn't repeat, or before its event loads", () => {
		expect( getShownOccurrence( row, 7, true, selectWith( { 7: { gatherpress_repeat: null } } ) ) ).toBeNull();
		expect( getShownOccurrence( row, 7, true, selectWith( {} ) ) ).toBeNull();
		expect( getShownOccurrence( row, 7, true, () => undefined ) ).toBeNull();
	} );

	it( 'is no occurrence for a row without an occurrence, or for a block showing another post', () => {
		expect( getShownOccurrence( { postId: 7, postType: 'gatherpress_event' }, 7, true, selectWith() ) ).toBeNull();
		expect( getShownOccurrence( { ...row, 'gatherpress/occurrence': { post_id: 7 } }, 7, true, selectWith() ) ).toBeNull();
		expect( getShownOccurrence( row, 8, true, selectWith() ) ).toBeNull();
		expect( getShownOccurrence( row, null, true, selectWith() ) ).toBeNull();
		expect( getShownOccurrence( undefined, 7, true, selectWith() ) ).toBeNull();
	} );

	it( 'is the occurrence being edited outside a Query Loop', () => {
		expect( getShownOccurrence( row, 7, false, selectWith() ) ).toBe( '20990112T190000' );
	} );

	it( "reads the editor's own state by default", () => {
		require( '@wordpress/data' ).select.mockImplementation( selectWith() );

		expect( getShownOccurrence( row, 7, true ) ).toBe( '20990119T190000' );
	} );
} );

describe( 'getRsvpResponsesPath', () => {
	it( "is the event's RSVPs without an occurrence", () => {
		expect( getRsvpResponsesPath( 7 ) ).toBe( '/gatherpress/v1/event/rsvp-responses?post_id=7' );
		expect( getRsvpResponsesPath( 7, null ) ).toBe( '/gatherpress/v1/event/rsvp-responses?post_id=7' );
	} );

	it( "is one occurrence's RSVPs with an occurrence", () => {
		expect( getRsvpResponsesPath( 7, '20990112T190000' ) ).toBe(
			'/gatherpress/v1/event/rsvp-responses?post_id=7&recurrence_id=20990112T190000',
		);
	} );
} );
