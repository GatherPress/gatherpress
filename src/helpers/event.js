/**
 * External dependencies
 */
import moment from 'moment';

/**
 * WordPress dependencies
 */
import { dispatch, select, subscribe, useSelect } from '@wordpress/data';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { createMomentWithTimezone, getTimezone } from './datetime';
import { getPostTypeLabel } from './editor';
import { getVenueTaxonomy, getVenuePostType, getOnlineEventTermId } from './venue';
import { findPublishedPostBySupport } from './post';
import { repeatField } from './repeat';
import { EVENT_REST_API } from './namespace';

/**
 * Opacity value for disabled form fields and elements.
 *
 * This constant defines the opacity level applied to form fields and UI elements
 * when they are disabled due to event settings (e.g., when guest limits are 0
 * or anonymous RSVP is disabled).
 *
 * @since 0.27.0
 * @type {number}
 */
export const DISABLED_FIELD_OPACITY = 0.3;

/**
 * The post type of one occurrence's override, edited in place of its repeating event.
 *
 * @since TBD
 * @type {string}
 */
export const OVERRIDE_POST_TYPE = 'gatherpress_override';

/**
 * The repeating event and occurrence of the override being edited.
 *
 * @since TBD
 *
 * @param {Function} selectFn The `select` to read with, such as a `useSelect` callback's.
 *
 * @return {Object|null} The override's `gatherpress_series` field, or null when the editor isn't on an occurrence.
 */
export function getOccurrenceSeries( selectFn = select ) {
	const editor = selectFn( 'core/editor' );

	if ( OVERRIDE_POST_TYPE !== editor?.getCurrentPostType?.() ) {
		return null;
	}

	return editor.getCurrentPostAttribute( 'gatherpress_series' ) ?? null;
}

/**
 * Whether a block shows the event being edited, so it reads the editor's live values.
 *
 * In one occurrence's editor, that's the occurrence's repeating event, except in a Query
 * Loop's rows, which show that event's saved values.
 *
 * @since TBD
 *
 * @param {number|null} eventId     The event the block shows.
 * @param {boolean}     inQueryLoop Whether the block is in a Query Loop's row.
 * @param {Function}    selectFn    The `select` to read with, such as a `useSelect` callback's.
 *
 * @return {boolean} True when the block's event is the one being edited.
 */
export function isEditedEvent( eventId, inQueryLoop, selectFn = select ) {
	if ( ! eventId ) {
		return false;
	}

	return (
		selectFn( 'core/editor' )?.getCurrentPostId?.() === eventId ||
		( ! inQueryLoop && getOccurrenceSeries( selectFn )?.id === eventId )
	);
}

/**
 * The occurrence being edited, for a block showing the occurrence's repeating event.
 *
 * In one occurrence's editor, a block in the occurrence's content that shows the occurrence's
 * event shows that occurrence, as on its page.
 *
 * @since TBD
 *
 * @param {number|null} eventId  The event the block shows.
 * @param {Function}    selectFn The `select` to read with, such as a `useSelect` callback's.
 *
 * @return {string|null} The occurrence's recurrence ID, or null when the block shows the event's usual occurrence.
 */
export function getEditedOccurrence( eventId, selectFn = select ) {
	const series = getOccurrenceSeries( selectFn );

	return ( eventId && series?.id === eventId && series.recurrence_id ) || null;
}

/**
 * The occurrence of a repeating event a block shows: its Query Loop row's, or the one being edited.
 *
 * A row of an event that doesn't repeat has an occurrence too, but that event's
 * RSVPs aren't kept per occurrence, so it reads the event's.
 *
 * @since TBD
 *
 * @param {Object|undefined} context     The block's context.
 * @param {number|null}      eventId     The event the block shows.
 * @param {boolean}          inQueryLoop Whether the block is in a Query Loop's row.
 * @param {Function}         selectFn    The `select` to read with, such as a `useSelect` callback's.
 *
 * @return {string|null} The occurrence's recurrence ID, or null when the block shows the event's usual occurrence.
 */
export function getShownOccurrence( context, eventId, inQueryLoop, selectFn = select ) {
	if ( ! inQueryLoop ) {
		return getEditedOccurrence( eventId, selectFn );
	}

	const occurrence = context?.[ 'gatherpress/occurrence' ];

	if ( ! eventId || occurrence?.post_id !== eventId || ! occurrence.recurrence_id ) {
		return null;
	}

	const event = selectFn( 'core' )?.getEntityRecord( 'postType', context?.postType, eventId );

	return event?.[ repeatField() ]?.pattern ? occurrence.recurrence_id : null;
}

/**
 * The REST path of an event's RSVPs, for one of its occurrences when given.
 *
 * @since TBD
 *
 * @param {number}      postId       The event post ID.
 * @param {string|null} recurrenceId The occurrence's recurrence ID, or null for the event's usual occurrence.
 *
 * @return {string} The path.
 */
export function getRsvpResponsesPath( postId, recurrenceId = null ) {
	const path = `${ EVENT_REST_API }/rsvp-responses?post_id=${ postId }`;

	return recurrenceId ? `${ path }&recurrence_id=${ encodeURIComponent( recurrenceId ) }` : path;
}

/**
 * The post type of the event being edited, which for one occurrence is its repeating event's.
 *
 * @since TBD
 *
 * @param {Function} selectFn The `select` to read with, such as a `useSelect` callback's.
 *
 * @return {string|null} The post type, or null when it isn't known yet.
 */
export function getEventPostType( selectFn = select ) {
	const postType = selectFn( 'core/editor' )?.getCurrentPostType() ?? null;

	return OVERRIDE_POST_TYPE === postType ? getOccurrenceSeries( selectFn )?.post_type ?? null : postType;
}

/**
 * Checks if a post type has a given GatherPress post type support.
 *
 * If a postType argument is provided, checks against that value.
 * Otherwise, queries the current post type using the `select` function from the `core/editor` package.
 * Uses the WordPress data store to check post type supports.
 *
 * @since 0.27.0
 *
 * @param {string}      support  The post type support to check (e.g. 'gatherpress-event-date').
 * @param {string|null} postType Optional post type to check. If not provided, checks current editor post type.
 *
 * @return {boolean} True if the post type has the given support, false otherwise.
 */
export function isPostTypeSupporting( support, postType = null ) {
	const typeToCheck =
		postType ?? select( 'core/editor' )?.getCurrentPostType();

	if ( ! typeToCheck ) {
		return false;
	}

	const postTypeObject = select( 'core' ).getPostType( typeToCheck );

	return !! postTypeObject?.supports?.[ support ];
}

/**
 * Reactive variant of `isPostTypeSupporting` for use in React components.
 *
 * `isPostTypeSupporting` reads `getPostType()` non-reactively, so when the
 * post-type definition isn't yet cached at render time the support gate
 * resolves to `false` and the component never re-renders once it loads.
 * This hook subscribes via `useSelect` so the component re-renders the moment
 * the supports become known — which is the difference between a permanently
 * dimmed block in a Query Loop and one that lights up correctly.
 *
 * @since 0.27.0
 *
 * @param {string}      support  The post type support to check.
 * @param {string|null} postType Optional post type to check. Falls back to the editor post type.
 *
 * @return {boolean} True if the resolved post type has the given support, false otherwise.
 */
export function usePostTypeSupports( support, postType = null ) {
	return useSelect(
		( wpSelect ) => {
			const typeToCheck =
				postType ?? wpSelect( 'core/editor' )?.getCurrentPostType();

			if ( ! typeToCheck ) {
				return false;
			}

			return !! wpSelect( 'core' ).getPostType( typeToCheck )
				?.supports?.[ support ];
		},
		[ support, postType ],
	);
}

/**
 * Reports whether a post type's definition has loaded.
 *
 * `usePostTypeSupports` returns `false` both for a post type without the
 * support and for one whose definition `getPostType()` has not resolved yet.
 * Code that changes block attributes when a support is missing must check
 * this hook first, or it acts on the first render, before the post type
 * loads (#2495).
 *
 * The post type counts as loaded only once its record is in the store. A
 * request that fails leaves no record, for example a 403 for a user who
 * cannot edit that post type, or a post type not shown in REST. Its supports
 * are unknown then, so code must not act as if they were missing.
 *
 * @since 0.36.1
 *
 * @param {string|null} postType Optional post type to check. Falls back to the editor post type.
 *
 * @return {boolean} True when the post type's definition has loaded, false otherwise.
 */
export function useIsPostTypeLoaded( postType = null ) {
	return useSelect(
		( wpSelect ) => {
			const typeToCheck =
				postType ?? wpSelect( 'core/editor' )?.getCurrentPostType();

			if ( ! typeToCheck ) {
				return false;
			}

			return !! wpSelect( 'core' ).getPostType( typeToCheck );
		},
		[ postType ],
	);
}

/**
 * Checks if a post type supports event_date in the GatherPress application.
 *
 * @since 0.27.0
 *
 * @param {string|null} postType Optional post type to check. If not provided, checks current editor post type.
 *
 * @return {boolean} True if the post type supports event_date, false otherwise.
 */
export function isEventPostType( postType = null ) {
	return isPostTypeSupporting( 'gatherpress-event-date', postType );
}

/**
 * Whether a shadow-source post type's event activity filter can apply.
 *
 * It applies when the post type declares `gatherpress-shadow-source` and its
 * shadow taxonomy is on at least one post type declaring
 * `gatherpress-event-date`.
 *
 * @since 0.37.0
 *
 * @param {Function} selectFn       Data store selector.
 * @param {string}   sourcePostType Shadow-source post type to check.
 *
 * @return {boolean} True if the filter can apply.
 */
function resolveEventActivityFilterSupport( selectFn, sourcePostType ) {
	const isShadowSource =
		!! sourcePostType &&
		!! selectFn( 'core' ).getPostType( sourcePostType )?.supports?.[
			'gatherpress-shadow-source'
		];
	const taxonomy = isShadowSource
		? selectFn( 'core' ).getTaxonomy( `_${ sourcePostType }` )
		: undefined;

	if ( ! taxonomy?.types?.length ) {
		return false;
	}

	const eventPostTypes = (
		selectFn( 'core' ).getPostTypes( { per_page: -1, context: 'edit' } ) ??
		[]
	)
		.filter( ( type ) => type?.supports?.[ 'gatherpress-event-date' ] )
		.map( ( type ) => type.slug );

	return eventPostTypes.some( ( slug ) => taxonomy.types.includes( slug ) );
}

/**
 * Hook for whether a shadow-source post type's event activity filter can apply.
 *
 * Re-renders once the post type and taxonomy data load, since the first
 * render often runs before they have.
 *
 * @since 0.37.0
 *
 * @param {string} sourcePostType Shadow-source post type to check.
 *
 * @return {boolean} True if the filter can apply.
 */
export function useHasEventActivityFilterSupport( sourcePostType ) {
	return useSelect(
		( wpSelect ) =>
			resolveEventActivityFilterSupport( wpSelect, sourcePostType ),
		[ sourcePostType ],
	);
}

/**
 * Checks if a post type declares `gatherpress-rsvp` support.
 *
 * Sibling to `isEventPostType()` — used to gate RSVP-only UI (sidebar
 * settings panel, post-publish email-update notice) so it does not appear on
 * post types that only declare `gatherpress-event-date` support.
 *
 * @since 0.27.0
 *
 * @param {string|null} postType Optional post type to check. If not provided, checks current editor post type.
 *
 * @return {boolean} True if the post type supports RSVP, false otherwise.
 */
export function isRsvpPostType( postType = null ) {
	return isPostTypeSupporting( 'gatherpress-rsvp', postType );
}

/**
 * Look up a post by ID across all event-supporting post types.
 *
 * Used for postIdOverride scenarios where the editor host is not itself an
 * event-supporting post type (e.g. a regular page or template part) but the
 * user has pointed an event block at a specific event post via the advanced
 * Post ID Override control. Without this cross-type lookup, callers would
 * pass the host post type to `getEntityRecord`, get back `null`, and the
 * block would stay dimmed even though the override target is a real event.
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
 * @return {Object|null} The post entity if found in any event-supporting post
 *                       type; null when the registry isn't loaded yet, when
 *                       no event-supporting type owns the ID, or when the
 *                       found post isn't published.
 */
export function findEventPostById( selectFunc, postId ) {
	// The `Event_Query` REST filter detects the `include` param the lookup
	// uses and skips its upcoming/past date filter, so past events are found
	// too (see `Event_Query::rest_query`).
	return findPublishedPostBySupport( selectFunc, postId, 'gatherpress-event-date' );
}

/**
 * Lookup helper: does the given post type slug declare
 * `gatherpress-event-date` support?
 *
 * Hoisted to module scope so `resolveLookupType` and
 * `verifyPostIdIsValidEvent` share one implementation rather than each
 * defining its own inline arrow (caught by `javascript:S4144`).
 *
 * @param {Function} selectFunc WordPress data `select` callback.
 * @param {string}   slug       Post type slug to check.
 *
 * @return {boolean} True when the post type declares event-date support.
 */
const isEventSupportingType = ( selectFunc, slug ) =>
	!! selectFunc( 'core' ).getPostType( slug )?.supports?.[
		'gatherpress-event-date'
	];

/**
 * Resolve the post type to use when looking up an override target.
 *
 * Order of preference: explicit `postType` hint (when event-supporting),
 * then the current editor post type (when event-supporting). Returns
 * `null` when neither is event-supporting — callers fall back to the
 * cross-type registry scan.
 *
 * @param {Function} selectFunc      WordPress data `select` callback.
 * @param {string}   currentPostType Current editor post type.
 * @param {string}   postType        Optional hinted post type.
 *
 * @return {string|null} The post type slug to look up with, or null.
 */
const resolveLookupType = ( selectFunc, currentPostType, postType ) => {
	if ( postType && isEventSupportingType( selectFunc, postType ) ) {
		return postType;
	}

	if ( isEventSupportingType( selectFunc, currentPostType ) ) {
		return currentPostType;
	}

	return null;
};

/**
 * Verify a postId points to a valid event under one of three resolution
 * strategies (current post, post-type hint / editor host, cross-type scan).
 *
 * Extracted from `hasValidEventId` to keep that function under SonarCloud's
 * cognitive-complexity threshold. See `hasValidEventId` for the full
 * resolution rules.
 *
 * @param {Function}    selectFunc WordPress data `select` callback.
 * @param {number}      postId     Post ID to verify.
 * @param {string|null} postType   Optional explicit post type hint.
 *
 * @return {boolean} True when postId resolves to a valid event.
 */
const verifyPostIdIsValidEvent = ( selectFunc, postId, postType ) => {
	const currentPostId = selectFunc( 'core/editor' )?.getCurrentPostId();
	const currentPostType = selectFunc( 'core/editor' )?.getCurrentPostType();

	// If this is the current post, check if it supports event_date.
	if ( currentPostId && currentPostId === postId ) {
		if ( ! isEventSupportingType( selectFunc, currentPostType ) ) {
			return false;
		}
		const post = selectFunc( 'core' ).getEntityRecord(
			'postType',
			currentPostType,
			postId,
		);
		return !! post;
	}

	const lookupType = resolveLookupType( selectFunc, currentPostType, postType );

	if ( lookupType ) {
		const post = selectFunc( 'core' ).getEntityRecord(
			'postType',
			lookupType,
			postId,
		);
		return !! post && 'publish' === post.status;
	}

	// Neither the hint nor the host is event-supporting. This is a
	// postIdOverride flow on a non-event host (e.g. a regular page). Scan
	// event-supporting post types so the block can still light up.
	return null !== findEventPostById( selectFunc, postId );
};

/**
 * Checks if a block has a valid event ID (either from current post or postId override).
 *
 * This function checks if the block is connected to a valid event, either by being
 * placed in an event post or having a postId attribute that points to a valid event.
 *
 * Pass `useSelect`'s `select` callback as the first argument to subscribe the
 * caller to the underlying entity-record reads — without this, the gate is
 * computed once with whatever data was cached at first render and never
 * re-evaluates when the override target loads, leaving the block dimmed even
 * after the data arrives. The non-`useSelect` global `select` import is used
 * as a default to keep older call sites working, but new callers should pass
 * their `useSelect` callback's `select`.
 *
 * @since 0.27.0
 *
 * @param {Function|number|null} selectFuncOrPostId Either a `useSelect` `select`
 *                                                  callback (preferred) or, for
 *                                                  back-compat, a postId number
 *                                                  / null. When a function is
 *                                                  provided, the next argument
 *                                                  is treated as `postId`.
 * @param {number|null}          maybePostId        Post ID override to check
 *                                                  (when `selectFuncOrPostId`
 *                                                  is a function).
 * @param {string|null}          maybePostType      Optional post type to verify
 *                                                  before making API calls.
 * @return {boolean} True if connected to a valid event, false otherwise.
 */
export function hasValidEventId( selectFuncOrPostId = null, maybePostId = null, maybePostType = null ) {
	// Back-compat shim: if the first argument isn't a function, assume the
	// older `hasValidEventId( postId, postType )` shape and fall back to the
	// non-reactive global `select`. Calls inside `useSelect` should pass that
	// hook's `select` callback as the first argument so subscriptions track.
	let selectFunc;
	let postId;
	let postType;
	if ( 'function' === typeof selectFuncOrPostId ) {
		selectFunc = selectFuncOrPostId;
		postId = maybePostId;
		postType = maybePostType;
	} else {
		selectFunc = select;
		postId = selectFuncOrPostId;
		postType = maybePostId;
	}

	// If postId is provided, verify it points to a valid, published event.
	if ( postId ) {
		return verifyPostIdIsValidEvent( selectFunc, postId, postType );
	}

	// Otherwise, check if current post supports event_date (no publish check needed).
	const editorPostType = selectFunc( 'core/editor' )?.getCurrentPostType();
	return !! selectFunc( 'core' ).getPostType( editorPostType )?.supports?.[
		'gatherpress-event-date'
	];
}

/**
 * Check if the event has already passed.
 *
 * This function compares the current time with the end time of the event
 * to determine if the event has already taken place. A recurring event
 * keeps its first occurrence's end once that occurrence passes, so it has passed only
 * once its saved schedule's last occurrence has ended, as the server works it out.
 *
 * @since 0.27.0
 * @since TBD A recurring event has passed only once its schedule's last occurrence has ended.
 *
 * @return {boolean} True if the event has passed; false otherwise.
 */
export function hasEventPast() {
	const repeat = select( 'core/editor' )?.getCurrentPostAttribute?.( repeatField() );

	if ( repeat?.pattern ) {
		// By when its last occurrence ends, a moment that stays right in an editor left
		// open, unlike `ended`, which was worked out when the schedule was read.
		if ( repeat.last_end ? moment( repeat.last_end ).isAfter( moment() ) : ! repeat.ended ) {
			return false;
		}
	}

	const timezone = getTimezone();
	const dateTimeEnd = createMomentWithTimezone(
		select( 'gatherpress/datetime' )?.getDateTimeEnd?.() ?? '',
		timezone,
	);

	// Get current time in the event timezone.
	const now = createMomentWithTimezone(
		moment().format( 'YYYY-MM-DD HH:mm:ss' ),
		timezone,
	);

	return (
		isEventPostType() && now.valueOf() > dateTimeEnd.valueOf()
	);
}

/**
 * Display a notice if the event has already passed.
 *
 * This function checks if the event has passed and displays a warning notice
 * if so. The notice is non-dismissible to ensure the user is informed about
 * the event status.
 *
 * @since 0.27.0
 *
 * @return {void}
 */
export function hasEventPastNotice() {
	const id = 'gatherpress_event_past';
	const notices = dispatch( 'core/notices' );

	notices.removeNotice( id );

	if ( hasEventPast() ) {
		// Reflect the post type's own label so a custom event-supporting post
		// type with `singular_name => 'Production'` reads "Production has
		// already passed." instead of the hardcoded "event" (#1722).
		const singularLabel = getPostTypeLabel(
			'singular_name',
			null,
			__( 'Event', 'gatherpress' ),
		);

		notices.createNotice(
			'warning',
			sprintf(
				/* translators: %s: Singular post type label, e.g. "Event". */
				__( '%s has already passed.', 'gatherpress' ),
				singularLabel,
			),
			{
				id,
				isDismissible: false,
			},
		);
	}
}

/**
 * Show or clear the past-event notice again whenever the event starts or stops counting as past.
 *
 * The date fields refresh the notice when the dates change, but a save that
 * only changes how the event repeats changes whether it has passed too. Only
 * a change of answer refreshes it, so the notice isn't announced again.
 *
 * @since TBD
 *
 * @return {Function} Stops watching.
 */
export function watchEventPast() {
	let past = hasEventPast();

	return subscribe( () => {
		const next = hasEventPast();

		if ( next !== past ) {
			past = next;
			hasEventPastNotice();
		}
	} );
}

/**
 * Checks if an event has the online-event term.
 *
 * This function checks if the event (either current post or specified by postId)
 * has the online-event venue term assigned.
 *
 * @since 0.27.0
 *
 * @param {number|null} postId Optional post ID override to check.
 *
 * @return {boolean} True if the event has the online-event term, false otherwise.
 */
export function hasOnlineEventTerm( postId = null ) {
	let post = null;
	let eventPostType = select( 'core/editor' )?.getCurrentPostType?.();

	// An override resolves the post across every event-supporting post
	// type, so the venue taxonomy has to come from the post that was
	// found rather than from whatever post type the editor has open.
	if ( postId ) {
		post = findEventPostById( select, postId );

		if ( ! post ) {
			return false;
		}

		eventPostType = post.type;
	} else if ( ! isEventPostType() ) {
		return false;
	}

	// Read the sentinel term ID from editor settings instead of issuing a
	// taxonomy REST lookup on every render.
	const venuePostType = getVenuePostType( eventPostType );
	const onlineEventTermId = getOnlineEventTermId( venuePostType );

	if ( ! onlineEventTermId ) {
		return false;
	}

	const venueTaxonomy = getVenueTaxonomy( venuePostType );
	const venueTaxonomyIds = post
		? post[ venueTaxonomy ]
		: select( 'core/editor' ).getEditedPostAttribute( venueTaxonomy );

	if ( ! venueTaxonomyIds?.length ) {
		return false;
	}

	return venueTaxonomyIds.some(
		( id ) => String( id ) === String( onlineEventTermId ),
	);
}

/**
 * Determines whether the current RSVP mode is a per-event mode.
 *
 * @param {string} rsvpMode The current RSVP mode setting.
 *
 * @return {boolean} True if the mode is per_event_enabled or per_event_disabled.
 */
export function isPerEventRsvpMode( rsvpMode ) {
	return 'per_event_enabled' === rsvpMode || 'per_event_disabled' === rsvpMode;
}

/**
 * Determines whether RSVP is enabled for a specific event.
 *
 * In per-event modes, RSVP is enabled only if the event's enableRsvp flag is true.
 * In enabled mode RSVP is always on. In disabled mode it is never on.
 *
 * @param {string}  rsvpMode   The current RSVP mode setting.
 * @param {boolean} enableRsvp Whether RSVP is enabled for this specific event.
 *
 * @return {boolean} True if RSVP is enabled for this event, false otherwise.
 */
export function isRsvpEnabledForEvent( rsvpMode, enableRsvp ) {
	return (
		'disabled' !== rsvpMode &&
		( ! isPerEventRsvpMode( rsvpMode ) || enableRsvp )
	);
}

/**
 * Determines whether Open RSVP (email/token, non-logged-in) is enabled sitewide.
 *
 * @param {boolean} enableOpenRsvp The sitewide Open RSVP setting value.
 *
 * @return {boolean} True if Open RSVP is enabled sitewide, false otherwise.
 */
export function isOpenRsvpEnabled( enableOpenRsvp ) {
	return true === enableOpenRsvp;
}

/**
 * Gets event meta data (max guest limit, RSVP enabled flag, and anonymous RSVP setting).
 *
 * This function retrieves event meta data either from the current post being edited
 * (for live updates) or from a specific post (for overrides). It handles three scenarios:
 * 1. Explicit override - attributes.postId is set (uses saved data from that post)
 * 2. Context postId - postId from block context (uses live editor data)
 * 3. No postId - checks if current post is an event (uses live editor data)
 *
 * @since 0.27.0
 * @since TBD In one occurrence's editor, reads that occurrence's RSVP settings, and a block showing another
 *             event than the one edited reads that event's saved settings. Takes the meta a
 *             occurrence sets for itself, for a row of a list of each occurrence. In an occurrence's editor, a row
 *             of another occurrence of the same event reads the event's saved settings, not the occurrence's.
 *             In the event's editor, a row of one of its occurrences has that occurrence's own settings.
 *
 * @param {Object}      selectFunc WordPress data select function.
 * @param {number|null} postId     Post ID from context or null.
 * @param {Object}      attributes Block attributes (may contain explicit postId override).
 * @param {Object|null} ownMeta    The occurrence's own meta, from its override. It replaces the event's saved values.
 * @param {Object|null} occurrence The row's occurrence, from the `gatherpress/occurrence` context.
 *
 * @return {Object} Object containing guestLimit, enableRsvp, and enableAnonymousRsvp.
 */
export function getEventMeta( selectFunc, postId, attributes, ownMeta = null, occurrence = null ) {
	let maxLimit;
	let enableRsvp;
	let enableAnonymous;

	// Check if there's an explicit postId override in attributes.
	// If attributes.postId exists, it's an override - use entity record.
	// If postId only comes from context, use editor for live edits.
	const editor = selectFunc( 'core/editor' );
	const series = getOccurrenceSeries( selectFunc );
	// A row of another occurrence of the event whose occurrence is being edited.
	const isOtherOccurrence =
		!! series &&
		occurrence?.post_id === postId &&
		occurrence.recurrence_id !== series.recurrence_id;
	// A block showing another event than the one edited, such as a Query Loop row, reads its saved settings.
	const hasExplicitOverride =
		!! attributes?.postId ||
		isOtherOccurrence ||
		( !! postId && postId !== editor?.getCurrentPostId?.() && postId !== series?.id );

	if ( hasExplicitOverride && postId ) {
		// Explicit override - resolve the post across every event-supporting
		// post type rather than assuming the standard event slug.
		const post = findEventPostById( selectFunc, postId );
		// An occurrence's own settings come first, as on the site.
		const meta = { ...post?.meta, ...ownMeta };
		maxLimit = meta.gatherpress_guest_limit;
		// Stored as integer (0/1); undefined means not yet set, default to enabled.
		enableRsvp = 0 !== meta.gatherpress_enable_rsvp;
		enableAnonymous = Boolean( meta.gatherpress_enable_anonymous_rsvp );
	} else {
		// No override - check if current post is an event and use editor for live edits.
		// One occurrence's editor holds that occurrence's RSVP settings, starting from its event's.
		const currentPostType = editor?.getCurrentPostType();
		const isCurrentPostEvent =
			OVERRIDE_POST_TYPE === currentPostType || isEventSupportingType( selectFunc, currentPostType );

		if ( isCurrentPostEvent ) {
			// In the event's editor, a row of one of its occurrences has that occurrence's own settings over the live
			// ones.
			const meta = {
				...editor.getEditedPostAttribute( 'meta' ),
				...( series ? null : ownMeta ),
			};
			maxLimit = meta.gatherpress_guest_limit;
			// Stored as integer (0/1); undefined means not yet set, default to enabled.
			enableRsvp = 0 !== meta.gatherpress_enable_rsvp;
			enableAnonymous = Boolean( meta.gatherpress_enable_anonymous_rsvp );
		}
	}

	return {
		guestLimit: maxLimit ?? 0,
		enableRsvp: enableRsvp ?? true,
		enableAnonymousRsvp: enableAnonymous ?? false,
	};
}

