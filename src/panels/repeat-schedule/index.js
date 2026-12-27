/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { registerPlugin } from '@wordpress/plugins';
import { PluginDocumentSettingPanel } from '@wordpress/editor';
import {
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalVStack as VStack,
} from '@wordpress/components';

/**
 * Internal dependencies
 */
import { usePostTypeSupports } from '../../helpers/event';
import RepeatSchedule from '../../components/RepeatSchedule';
import OccurrenceSearch from '../../components/RepeatSchedule/OccurrenceSearch';
import UnfinishedRsvps from '../../components/RepeatSchedule/UnfinishedRsvps';

/**
 * The Repeat schedule panel.
 *
 * A collapsible sidebar panel of its own for how an event repeats, beside
 * Event settings, which keeps the first occurrence's fields, and below it a
 * search of the occurrences to come that opens one of them in the editor.
 * Outside the panel, so it shows with the panel closed, a notice says when
 * RSVPs to removed occurrences couldn't be changed.
 *
 * @since TBD
 *
 * @return {JSX.Element|null} The panel, on a post type with event dates.
 */
export const RepeatSchedulePanel = () => {
	const isEvent = usePostTypeSupports( 'gatherpress-event-date' );

	return (
		isEvent && (
			<>
				<UnfinishedRsvps />
				<PluginDocumentSettingPanel
					name="gatherpress-repeat-schedule"
					title={ __( 'Repeat schedule', 'gatherpress' ) }
					className="gatherpress-repeat-schedule-panel"
				>
					<VStack spacing={ 6 }>
						<RepeatSchedule />
						<OccurrenceSearch />
					</VStack>
				</PluginDocumentSettingPanel>
			</>
		)
	);
};

registerPlugin( 'gatherpress-repeat-schedule', {
	render: RepeatSchedulePanel,
} );
