/**
 * WordPress dependencies
 */
import { ComboboxControl } from '@wordpress/components';
import { useSelect, useDispatch } from '@wordpress/data';
import { useCallback, useMemo } from '@wordpress/element';
import { useDebounce } from '@wordpress/compose';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { getCurrentContextualPostId, usePostTypeLabel } from '../helpers/editor';
import { getEventPostType } from '../helpers/event';
import { getOnlineEventTermId, getVenuePostType, getVenueTaxonomy, useVenueOptions, useVenueTaxonomyIds } from '../helpers/venue';

/**
 * VenueTermsCombobox component.
 *
 * Renders a searchable ComboboxControl
 * for selecting a venue (taxonomy term) for the current GatherPress event.
 *
 * It retrieves the current contextual event post ID,
 * reads and updates the `_gatherpress_venue` taxonomy term IDs
 * attached to that event, and fetches available venue options for selection.
 *
 * @since 0.34.0
 * @since TBD Without a block's context, uses the editor's event post type.
 *
 * @param {Object}   props           Properties of the 'gatherpress/venue'-block.
 * @param {string}   props.search    Current search string for venue filtering.
 * @param {Function} props.setSearch Function to update the search string.
 *
 * @return {JSX.Element} Venue term selection combobox control.
 */
export const VenueTermsCombobox = ( { search, setSearch, ...props } ) => {
	// Get the current contextual post ID, falling back to editor post ID if not passed.
	const cId = getCurrentContextualPostId( props?.context?.postId );

	// Use context post type if provided, otherwise fall back to the editor's event post type.
	const currentPostType = useSelect(
		( select ) =>
			props?.context?.postType ||
			getEventPostType( select ),
		[ props?.context?.postType ],
	);

	const venuePostType = getVenuePostType( currentPostType );

	// Read the singular label so the panel title reflects what the post type
	// is actually called — a custom venue post type with
	// `singular_name => 'Location'` shows "Add New Location" without any
	// extra wiring (#1612).
	const singularLabel = usePostTypeLabel(
		'singular_name',
		venuePostType,
		__( 'Venue', 'gatherpress' ),
	);
	const comboBoxLabel = sprintf(
		/* translators: %s: Singular post type label, e.g. "Venue". */
		__( 'Choose a %s', 'gatherpress' ),
		singularLabel,
	);

	// Derive the venue taxonomy from the event post type.
	const venueTaxonomy = getVenueTaxonomy( venuePostType );

	const { editPost } = useDispatch( 'core/editor' );

	// Read venue taxonomy IDs without triggering context=edit REST requests.
	const venueTaxonomyIds = useVenueTaxonomyIds( venueTaxonomy, cId );

	const updateVenueTaxonomyIds = useCallback(
		( newIds ) => editPost( { [ venueTaxonomy ]: newIds } ),
		[ editPost, venueTaxonomy ],
	);

	// Get the online-event term ID from pre-resolved editor settings so we
	// skip the taxonomy REST lookup the combobox used to issue on every
	// render. Returns null when settings haven't loaded yet — the filter
	// paths below short-circuit gracefully in that case.
	const onlineEventTermId = getOnlineEventTermId( venuePostType );

	// Filter out the online-event term to get only physical venue IDs.
	const physicalVenueIds = useMemo( () => {
		if ( ! venueTaxonomyIds || ! onlineEventTermId ) {
			return venueTaxonomyIds || [];
		}
		const onlineIdStr = String( onlineEventTermId );
		return venueTaxonomyIds.filter( ( id ) => String( id ) !== onlineIdStr );
	}, [ venueTaxonomyIds, onlineEventTermId ] );

	// The currently selected physical venue term ID (if any).
	const venueId = physicalVenueIds?.[ 0 ];
	const { venueOptions } = useVenueOptions( search, venueId, 'taxonomy', venueTaxonomy, venuePostType );

	/**
	 * Debounced setter for the search input to avoid excessive queries.
	 *
	 * @param {string} value The search term entered by the user.
	 */
	const setSearchDebounced = useDebounce( ( value ) => {
		setSearch( value );
	}, 300 );

	// Check if online-event term is currently assigned.
	const hasOnlineEventTerm = useMemo( () => {
		if ( ! venueTaxonomyIds || ! onlineEventTermId ) {
			return false;
		}
		const onlineIdStr = String( onlineEventTermId );
		return venueTaxonomyIds.some( ( id ) => String( id ) === onlineIdStr );
	}, [ venueTaxonomyIds, onlineEventTermId ] );

	/**
	 * Updates the event's '_gatherpress_venue' taxonomy term relationship.
	 * Preserves the online-event term if it's currently assigned.
	 *
	 * @param {number|*} value The selected venue term ID,
	 *                         or other value if "Choose a venue" was selected.
	 */
	const update = useCallback(
		( value ) => {
			let save = [];
			if ( Number.isFinite( value ) ) {
				save = [ value ];
			}
			// Preserve online-event term if it was set.
			if ( hasOnlineEventTerm && onlineEventTermId ) {
				save = [ ...save, onlineEventTermId ];
			}
			updateVenueTaxonomyIds( save );
		},
		[ updateVenueTaxonomyIds, hasOnlineEventTerm, onlineEventTermId ],
	);

	/**
	 * Determines the current value for the combobox.
	 *
	 * @return {number|string} The currently selected physical venue term ID or 'loading'.
	 */
	const setValue = () => {
		return physicalVenueIds?.[ 0 ] || 'loading';
	};

	return (
		<ComboboxControl
			label={ comboBoxLabel }
			__next40pxDefaultSize
			onChange={ update }
			onFilterValueChange={ setSearchDebounced }
			options={ venueOptions }
			value={ setValue() }
		/>
	);
};
