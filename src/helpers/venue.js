/**
 * WordPress dependencies
 */
import { select, useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useMemo, useRef } from '@wordpress/element';
import { decodeEntities } from '@wordpress/html-entities';
import { store as coreStore } from '@wordpress/core-data';

/**
 * Internal dependencies
 */
import { getFromConfig } from './editor-settings';
import { findPublishedPostBySupport } from './post';

/**
 * Default venue post type slug used as a fallback when no override is configured.
 *
 * @since 0.27.0
 *
 * @type {string}
 */
const DEFAULT_VENUE_POST_TYPE = 'gatherpress_venue';

/**
 * Returns the venue taxonomy slug for a given venue post type.
 *
 * The taxonomy is derived by prepending an underscore to the venue post type slug,
 * following the convention established in PHP via Venue\Setup::get_taxonomy().
 * For example, 'gatherpress_venue' becomes '_gatherpress_venue'.
 *
 * @since 0.27.0
 *
 * @param {string} [venuePostType='gatherpress_venue'] The venue post type slug.
 *
 * @return {string} The taxonomy slug for the given venue post type.
 */
export function getVenueTaxonomy( venuePostType = DEFAULT_VENUE_POST_TYPE ) {
	return '_' + venuePostType;
}

/**
 * Retrieves the venue post type slug for a given event post type.
 *
 * Reads the venuePostTypes map from the block editor settings exposed by PHP
 * via the block_editor_settings_all filter. Falls back to 'gatherpress_venue'
 * if the map is unavailable or the event post type is not found.
 *
 * @since 0.27.0
 *
 * @param {string} [eventPostType=''] The event post type slug to look up.
 *
 * @return {string} The venue post type slug for the given event post type.
 */
export function getVenuePostType( eventPostType = '' ) {
	const map =
		select( 'core/editor' )?.getEditorSettings?.()?.gatherpress
			?.config?.venuePostTypes ?? {};
	return map[ eventPostType ] ?? DEFAULT_VENUE_POST_TYPE;
}

/**
 * Returns the pre-resolved term ID of the online-event sentinel.
 *
 * Reads the map exposed by PHP via the block_editor_settings_all filter
 * (Venue\Setup::add_editor_settings). Falls back to null when the map is
 * absent (view scripts, refresh path) or the venue post type hasn't seeded
 * the sentinel yet — callers handle null by treating "no term known" as
 * "not online", the same answer today's REST lookups produce when they
 * come back empty.
 *
 * @since 0.36.0
 *
 * @param {string} [venuePostType='gatherpress_venue'] The venue post type slug.
 *
 * @return {number|null} The pre-resolved term ID, or null when unavailable.
 */
export function getOnlineEventTermId( venuePostType = DEFAULT_VENUE_POST_TYPE ) {
	const map = getFromConfig( 'onlineEventTermIds' ) ?? {};
	return map[ venuePostType ] ?? null;
}

/**
 * Check if the current post type is a venue.
 *
 * Uses the WordPress data store to check whether the current editor post type
 * declares the 'gatherpress-venue-information' support, which is the identifier
 * for all venue post types.
 *
 * @since 0.27.0
 *
 * @return {boolean} True if the current post type is a venue; false otherwise.
 */
export function isVenuePostType() {
	const postType = select( 'core/editor' )?.getCurrentPostType();
	return !! select( 'core' )
		?.getPostType( postType )
		?.supports?.[ 'gatherpress-venue-information' ];
}

/**
 * Retrieves a venue post object from a given '_gatherpress_venue' term ID.
 *
 * Uses the taxonomy term ID to find the corresponding term object,
 * strips any leading underscore from the slug, and fetches the related
 * venue post whose slug matches the term. Returns the first matching post.
 *
 * @since 0.27.0
 *
 * @param {number|null} termId        The ID of the '_gatherpress_venue' term. If null, no post is retrieved.
 * @param {string}      venuePostType The post type to query for the venue post. Defaults to 'gatherpress_venue'.
 *
 * @return {Object[]|Array}           An array of matching venue post objects, or an empty array if none is found.
 */
export function useVenuePostFromTermId( termId, venuePostType = DEFAULT_VENUE_POST_TYPE ) {
	const { venuePost } = useSelect(
		( wpSelect ) => {
			if ( null === termId ) {
				return { venuePost: undefined };
			}
			// Get the term object from the venue taxonomy derived from the venue post type.
			const venueTerm = wpSelect( 'core' ).getEntityRecord(
				'taxonomy',
				getVenueTaxonomy( venuePostType ),
				termId,
			);
			// If term object exists, strip any leading underscore from its slug.
			const venueSlug = venueTerm?.slug?.replace( /^_/, '' );

			// Until the term loads, a query without a slug would find any venue.
			if ( ! venueSlug ) {
				return { venuePost: undefined };
			}
			// In case the Venue post (source post type) does also support gatherpress-event-date,
			// we need to ensure that all posts of that type are queried,
			// not only upcoming ones, which would be the default.
			const supportsEventDate = !! wpSelect( 'core' )
				.getPostType( venuePostType )?.supports?.[
					'gatherpress-event-date'
				];
			// Query for one venue post with the matching slug. The param is
			// spread conditionally rather than passed as null: buildQueryString
			// serializes null as an empty string, which fails the REST enum
			// validation on event-date post types before getPostType resolves.
			return {
				venuePost: wpSelect( 'core' ).getEntityRecords(
					'postType',
					venuePostType,
					{
						per_page: 1,
						slug: venueSlug,
						...( supportsEventDate && {
							gatherpress_event_query: 'all',
						} ),
					},
				),
			};
		},
		[ termId, venuePostType ],
	);

	return venuePost;
}

/**
 * Retrieves the venue taxonomy term object associated with a given venue post ID.
 *
 * Looks up the venue post by ID from the `core` data store, prefixes its slug with an underscore
 * (to match the related taxonomy term format), and retrieves the term object from the derived
 * venue taxonomy.
 *
 * @since 0.27.0
 *
 * @param {number|null} postId        The ID of the venue post. Defaults to null, in which case no term is retrieved.
 * @param {string}      venuePostType The venue post type slug. Defaults to 'gatherpress_venue'.
 *
 * @return {Object[]|Array}           An array of matching term objects, or an empty array if no matching term is found.
 */
export function useVenueTermFromPostId( postId = null, venuePostType = DEFAULT_VENUE_POST_TYPE ) {
	const { venueTerm } = useSelect(
		( wpSelect ) => {
			if ( null === postId ) {
				return { venueTerm: undefined };
			}
			// Retrieve the venue post entity from the WordPress data store.
			const venuePost = wpSelect( 'core' ).getEntityRecord(
				'postType',
				venuePostType,
				postId,
			);
			// Bail when the post hasn't resolved yet (or arrived without a
			// slug) so the underscore-prefix doesn't produce `_undefined`.
			if ( ! venuePost?.slug ) {
				return { venueTerm: undefined };
			}
			// Prefix the slug with an underscore to match taxonomy term format.
			const venueSlug = '_' + venuePost.slug;
			// Fetch the venue taxonomy term matching this slug.
			return {
				venueTerm: wpSelect( 'core' ).getEntityRecords(
					'taxonomy',
					getVenueTaxonomy( venuePostType ),
					{
						per_page: 1,
						slug: venueSlug,
					},
				),
			};
		},
		[ postId, venuePostType ],
	);

	return venueTerm;
}

/**
 * Retrieves a venue post object from a given event post ID.
 *
 * Queries the venue taxonomy terms associated with the event post directly
 * via the REST API (using the `post` parameter on the terms endpoint), avoiding
 * a separate context=edit fetch of the event post itself. Falls back to the
 * first non-online-event term and fetches the corresponding venue post.
 *
 * @since 0.27.0
 * @since TBD Takes the terms an occurrence sets for itself, for a row of a list of each occurrence.
 *
 * @param {number}      eventId  The ID of the event post.
 * @param {string}      postType The post type of the event (defaults to the current editor post type).
 * @param {Object|null} ownTerms The occurrence's own term IDs by taxonomy, from its override. Its venue terms
 *                               replace the event's.
 *
 * @return {Object|null} The related venue post object, or null if none is found.
 */
export function GetVenuePostFromEventId( eventId, postType = null, ownTerms = null ) {
	const { termId, venuePostType } = useSelect(
		( wpSelect ) => {
			// Resolve the post type: use provided value or fall back to the current editor post type.
			const resolvedPostType =
				postType || wpSelect( 'core/editor' )?.getCurrentPostType();

			if ( ! resolvedPostType || ! eventId ) {
				return { termId: null, venuePostType: DEFAULT_VENUE_POST_TYPE };
			}

			// Resolve the venue post type for this event post type from editor settings.
			const venuePostTypeMap =
				wpSelect( 'core/editor' )?.getEditorSettings?.()?.gatherpress
					?.config?.venuePostTypes ?? {};

			const resolvedVenuePostType =
				venuePostTypeMap[ resolvedPostType ] ?? DEFAULT_VENUE_POST_TYPE;

			const venueTax = getVenueTaxonomy( resolvedVenuePostType );

			// The sentinel ID is read from editor settings to avoid
			// string-matching the slug here.
			const onlineTermId =
				wpSelect( 'core/editor' )?.getEditorSettings?.()?.gatherpress
					?.config?.onlineEventTermIds?.[ resolvedVenuePostType ] ?? null;

			// An occurrence with its own venue terms has its own venue, or none when
			// its only term is the online one, or its schedule's venue was deleted.
			const ownTermIds = ownTerms?.[ venueTax ];

			if ( ownTermIds ) {
				return {
					termId:
						ownTermIds.find(
							( id ) => null === onlineTermId || Number( id ) !== Number( onlineTermId ),
						) ?? null,
					venuePostType: resolvedVenuePostType,
				};
			}

			// Query venue taxonomy terms associated with this event post directly.
			// This avoids fetching the event post with context=edit, which would fail
			// for custom post types in query loop contexts.
			const venueTerms = wpSelect( 'core' ).getEntityRecords(
				'taxonomy',
				venueTax,
				{ post: eventId, per_page: 10, context: 'view' },
			);

			// Find the first non-online-event term.

			const venueTerm = venueTerms?.find(
				( term ) =>
					null === onlineTermId ||
					Number( term.id ) !== Number( onlineTermId ),
			);

			return {
				termId: venueTerm?.id ?? null,
				venuePostType: resolvedVenuePostType,
			};
		},
		[ eventId, postType, ownTerms ],
	);

	// Fetch and return the related venue post using the term ID and resolved venue post type.
	return useVenuePostFromTermId( termId, venuePostType );
}

/**
 * Get a list of venue options from the venue taxonomy's terms.
 *
 * Adapted from useAuthorsQuery()
 * @see gutenberg/packages/editor/src/components/post-author/hook.js
 *
 * @param {string} search                              Current search string for venue filtering.
 * @param {number} venueId                             Term ID of the currently selected venue.
 * @param {string} venueTaxonomy                       Venue taxonomy slug.
 * @param {string} [venuePostType='gatherpress_venue'] Venue post type slug used to resolve
 *                                                     the online-event sentinel ID. Pass
 *                                                     it when calling with a non-default
 *                                                     venue post type so the sentinel
 *                                                     filter matches the right term.
 *
 * @return {Array} A list options prepared for a typical combobox, with ID and label.
 */
export function useVenueOptions(
	search,
	venueId,
	venueTaxonomy,
	venuePostType = DEFAULT_VENUE_POST_TYPE,
) {
	const { venue, venues } = useSelect(
		( wpSelect ) => {
			const { getEntityRecord, getEntityRecords } = wpSelect( coreStore );
			const query = {
				context: 'view',
				per_page: 10,
				search,
				orderby: 'id',
				order: 'desc',
			};

			return {
				venue: getEntityRecord( 'taxonomy', venueTaxonomy, venueId ),
				venues: getEntityRecords( 'taxonomy', venueTaxonomy, query ),
			};
		},
		[ venueTaxonomy, search, venueId ],
	);

	// Use the pre-resolved sentinel term ID from editor settings so the filter
	// compares against a single int instead of string-matching the slug. When
	// the settings have no entry for this venue post type (term not seeded yet),
	// fall back to slug matching — real venue terms always carry a leading
	// underscore, so the un-prefixed sentinel slug can never be a physical venue.
	const onlineTermId = getOnlineEventTermId( venuePostType );

	// Using useMemo will cause a re-render only when the raw venues really change.
	const venueOptions = useMemo(
		() => {
			const isOnline = ( obj ) =>
				( null !== onlineTermId && Number( obj.id ) === Number( onlineTermId ) ) ||
				'online-event' === obj.slug;

			// Create a combobox-friendly list as dropdown from the array of venues.
			// Filter out the online-event term since it's controlled by a separate toggle.
			const fetchedVenues = ( venues ?? [] )
				.filter( ( venueObj ) => ! isOnline( venueObj ) )
				.map( ( venueObj ) => {
					return {
						value: venueObj.id,
						label: decodeEntities( venueObj.name ),
					};
				} );

			// Check if the current venue is already included in the list.
			// Will be -1 if not found.
			const foundVenue = fetchedVenues.findIndex(
				( { value } ) => venue?.id === value,
			);

			// Ensure the current venue is included in the list (but not online-event).
			if ( 0 > foundVenue && venue && ! isOnline( venue ) ) {
				return [
					{
						value: venue.id,
						label: decodeEntities( venue.name ),
					},
					...fetchedVenues,
				];
			}

			return fetchedVenues;
		},
		// Dependency array, every time venue or venues is updated,
		//  the useMemo callback will be called.
		[ venue, venues, onlineTermId ],
	);

	return { venueOptions };
}

/**
 * A venue term, which may have been deleted.
 *
 * @since TBD
 *
 * @param {number} termId        The term's ID, or 0 for none.
 * @param {string} venuePostType The venue post type.
 *
 * @return {Object|null|undefined} The term, null when there is none, or undefined without an ID or while it loads.
 */
export function useVenueTerm( termId, venuePostType ) {
	return useSelect(
		( wpSelect ) => {
			// A list, since asking for one that was deleted is an error.
			const terms = termId
				? wpSelect( coreStore ).getEntityRecords(
					'taxonomy',
					getVenueTaxonomy( venuePostType ),
					{ include: [ termId ], per_page: 1, context: 'view' },
				)
				: null;

			return terms ? terms[ 0 ] ?? null : undefined;
		},
		[ termId, venuePostType ],
	);
}

/**
 * Reads the venue taxonomy term IDs for a given post.
 *
 * Tries the editor in-memory state first (PHP preload data + pending edits via
 * getEditedPostAttribute), then falls back to a REST context=view query when
 * the in-memory state is not yet an array. This avoids triggering context=edit
 * REST requests that would fail for custom post types without edit permissions.
 *
 * Returns undefined when skipped or when postId is absent and the editor
 * attribute has not yet loaded.
 *
 * @since 0.27.0
 *
 * @param {string}      venueTaxonomy Taxonomy slug (e.g. '_gatherpress_venue').
 * @param {number|null} postId        The event post whose terms should be fetched.
 * @param {boolean}     skip          When true, skip all lookups and return undefined.
 *
 * @return {number[]|undefined} Array of term IDs, or undefined when not yet resolved.
 */
export function useVenueTaxonomyIds( venueTaxonomy, postId, skip = false ) {
	return useSelect(
		( wpSelect ) => {
			if ( skip ) {
				return undefined;
			}

			// Try editor in-memory state first (PHP preload data + pending edits).
			const editorAttr =
				wpSelect( 'core/editor' )?.getEditedPostAttribute( venueTaxonomy );
			if ( Array.isArray( editorAttr ) ) {
				return editorAttr;
			}

			if ( ! postId ) {
				return undefined;
			}

			// Fallback: query taxonomy terms with context=view (no edit permissions needed).
			const terms = wpSelect( 'core' ).getEntityRecords(
				'taxonomy',
				venueTaxonomy,
				{ post: postId, per_page: 100, context: 'view' },
			);
			return terms?.map( ( t ) => t.id );
		},
		[ skip, venueTaxonomy, postId ],
	);
}

/**
 * How many popular venues an event's settings offer.
 *
 * @since TBD
 *
 * @type {number}
 */
const POPULAR_VENUES_LIMIT = 3;

/**
 * The query for the most popular venues.
 *
 * @since TBD
 *
 * @param {number} limit Maximum number of popular venues.
 *
 * @return {Object} The query.
 */
const getPopularVenuesQuery = ( limit ) => ( {
	context: 'view',
	per_page: limit + 1, // One extra, as the online-event term is filtered out.
	orderby: 'count',
	order: 'desc',
	hide_empty: true, // Only show venues that are actually used.
} );

/**
 * Counts the popular venues again after the post is saved, since that can change which venues are used.
 *
 * For a component that stays while the list is closed, so the list is right when it's opened again.
 *
 * @since TBD
 *
 * @param {string} venuePostType Venue post type slug used to derive the taxonomy.
 */
export function useRefreshPopularVenues( venuePostType ) {
	const { invalidateResolution } = useDispatch( coreStore );
	const wasSaving = useRef( false );
	const isSaving = useSelect( ( wpSelect ) => {
		// Not every screen with blocks has a post editor.
		const editor = wpSelect( 'core/editor' );

		return !! editor?.isSavingPost() && ! editor.isAutosavingPost();
	}, [] );

	useEffect( () => {
		if ( wasSaving.current && ! isSaving ) {
			invalidateResolution( 'getEntityRecords', [
				'taxonomy',
				getVenueTaxonomy( venuePostType ),
				getPopularVenuesQuery( POPULAR_VENUES_LIMIT ),
			] );
		}

		wasSaving.current = isSaving;
	}, [ invalidateResolution, isSaving, venuePostType ] );
}

/**
 * Hook to fetch the most popular venues (based on usage count).
 *
 * Retrieves venue taxonomy terms ordered by count (number of events using that venue)
 * in descending order, limited to the specified number.
 *
 * @since 0.27.0
 *
 * @param {number} limit         Maximum number of popular venues to fetch (default: 3).
 * @param {string} venuePostType Venue post type slug used to derive the taxonomy (default: 'gatherpress_venue').
 *
 * @return {Array} Array of popular venue terms with id, name, and count properties.
 */
export function usePopularVenues( limit = POPULAR_VENUES_LIMIT, venuePostType = DEFAULT_VENUE_POST_TYPE ) {
	const venueTaxonomy = getVenueTaxonomy( venuePostType );
	const popularVenues = useSelect(
		( wpSelect ) => {
			const venues = wpSelect( coreStore ).getEntityRecords(
				'taxonomy',
				venueTaxonomy,
				getPopularVenuesQuery( limit ),
			);

			// Filter out the online-event term since it's controlled by a separate toggle.
			// Use the pre-resolved sentinel ID from editor settings so we don't
			// string-compare the slug here.
			const onlineTermId =
				wpSelect( 'core/editor' )?.getEditorSettings?.()?.gatherpress
					?.config?.onlineEventTermIds?.[ venuePostType ] ?? null;

			return venues
				?.filter( ( venue ) =>
					null === onlineTermId ||
					Number( venue.id ) !== Number( onlineTermId ),
				)
				.slice( 0, limit );
		},
		[ limit, venuePostType, venueTaxonomy ],
	);

	return popularVenues ?? [];
}

/**
 * Look up a post by ID across all venue-supporting post types.
 *
 * Mirrors `findEventPostById()` but scans for `gatherpress-venue-information`
 * support instead of `gatherpress-event-date`. Used by the venue block's
 * `postIdOverride` resolver to detect when the override target is a venue
 * post (so it can be used directly) vs. an event post (so the venue is
 * derived from the event's venue taxonomy).
 *
 * Returns `null` when the post type registry has not finished loading. The
 * caller's `useSelect` will re-run once it does, since `getPostTypes` is a
 * subscribed read.
 *
 * @since 0.27.0
 *
 * @param {Function} selectFunc WordPress data `select` function.
 * @param {number}   postId     Post ID to resolve.
 *
 * @return {Object|null} The post entity if found in any venue-supporting post
 *                       type; null when the registry isn't loaded yet, when
 *                       no venue-supporting type owns the ID, or when the
 *                       found post isn't published.
 */
export function findVenuePostById( selectFunc, postId ) {
	return findPublishedPostBySupport(
		selectFunc,
		postId,
		'gatherpress-venue-information',
	);
}
