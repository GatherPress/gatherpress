/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { useSelect } from '@wordpress/data';
import { useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { usePostTypeLabel } from '../../helpers/editor';
import { getEventPostType, usePostTypeSupports } from '../../helpers/event';
import { getVenuePostType, useVenueTermBySlug } from '../../helpers/venue';
import VenueCombobox from '../VenueCombobox';

/**
 * The venue of a new schedule, when it isn't the event's.
 *
 * @since TBD
 *
 * @param {Object}   props          Component props.
 * @param {string}   props.venue    The slug of the venue's term, or empty for the event's venue.
 * @param {Function} props.onChange Called with the chosen venue's slug, or empty for the event's venue.
 *
 * @return {JSX.Element|null} The control, or nothing for an event type without venues.
 */
const RuleVenue = ( { venue, onChange } ) => {
	const [ search, setSearch ] = useState( '' );
	const postType = useSelect( ( select ) => getEventPostType( select ), [] );
	const venuePostType = getVenuePostType( postType );
	const hasVenue = usePostTypeSupports( 'gatherpress-venue', postType );
	const label = usePostTypeLabel( 'singular_name', venuePostType, __( 'Venue', 'gatherpress' ) );
	const term = useVenueTermBySlug( venue, venuePostType );

	if ( ! hasVenue ) {
		return null;
	}

	return (
		<VenueCombobox
			label={ label }
			help={ null === term
				? __( 'The one chosen before was deleted, so these dates have none. Choose another, or clear this to follow the event\'s own.', 'gatherpress' )
				: __( 'Leave it empty to follow the event\'s own.', 'gatherpress' ) }
			venueId={ term?.id }
			venuePostType={ venuePostType }
			search={ search }
			setSearch={ setSearch }
			onChange={ ( id, slug ) => onChange( slug ?? '' ) }
		/>
	);
};

export default RuleVenue;
