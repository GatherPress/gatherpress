import { Fill } from '@wordpress/components';
import { useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import VenueNavigator from '../../components/VenueNavigator';
import { getEventPostType, usePostTypeSupports } from '../../helpers/event';
import { getVenuePostType, useRefreshPopularVenues } from '../../helpers/venue';

/**
 * Puts the venue picker in the Venue settings panel of an event's editor.
 *
 * @since TBD Also in one occurrence's editor, for its event's post type.
 *
 * @return {JSX.Element|false} The fill, or false where events have no venue.
 */
export default function VenueBlockPluginFill() {
	// In one occurrence's editor, its event's post type may load after the first render.
	const eventPostType = useSelect( ( select ) => getEventPostType( select ), [] );
	const supportsVenue = usePostTypeSupports( 'gatherpress-venue', eventPostType );

	useRefreshPopularVenues( getVenuePostType( eventPostType ) );

	return (
		supportsVenue && (
			<Fill name="VenuePluginDocumentSettings">
				<VenueNavigator />
			</Fill>
		)
	);
}
