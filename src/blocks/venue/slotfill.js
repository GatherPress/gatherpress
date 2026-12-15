import { Fill } from '@wordpress/components';
import { useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import VenueNavigator from '../../components/VenueNavigator';
import { getEventPostType, usePostTypeSupports } from '../../helpers/event';

export default function VenueBlockPluginFill() {
	// In one date's editor, its event's post type may load after the first render.
	const eventPostType = useSelect( ( select ) => getEventPostType( select ), [] );
	const supportsVenue = usePostTypeSupports( 'gatherpress-venue', eventPostType );

	return (
		supportsVenue && (
			<Fill name="VenuePluginDocumentSettings">
				<VenueNavigator />
			</Fill>
		)
	);
}
