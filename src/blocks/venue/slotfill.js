import { Fill } from '@wordpress/components';

/**
 * Internal dependencies
 */
import VenueNavigator from '../../components/VenueNavigator';
import { getEventPostType, isPostTypeSupporting } from '../../helpers/event';

export default function VenueBlockPluginFill() {
	return (
		isPostTypeSupporting( 'gatherpress-venue', getEventPostType() ) && (
			<Fill name="VenuePluginDocumentSettings">
				<VenueNavigator />
			</Fill>
		)
	);
}
