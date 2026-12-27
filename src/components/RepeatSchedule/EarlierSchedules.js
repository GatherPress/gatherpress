/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalText as Text,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalVStack as VStack,
} from '@wordpress/components';
import { useInstanceId } from '@wordpress/compose';
import { useState } from '@wordpress/element';
import { chevronDown, chevronUp } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import { atVenue, earlierTime, summarizeEarlier } from '../../helpers/repeat';

/**
 * The schedules a series had before its current one, to read, in a list that is closed at first.
 *
 * @since TBD
 *
 * @param {Object}   props           Component props.
 * @param {Object[]} props.schedules The schedules, the newest first, as the field's `earlier`.
 *
 * @return {JSX.Element|null} The list, or nothing without earlier schedules.
 */
const EarlierSchedules = ( { schedules } ) => {
	const [ isOpen, setIsOpen ] = useState( false );
	const listId = useInstanceId( EarlierSchedules, 'gatherpress-repeat-schedule-earlier' );

	if ( ! schedules?.length ) {
		return null;
	}

	return (
		<VStack spacing={ 2 }>
			<Button
				variant="tertiary"
				icon={ isOpen ? chevronUp : chevronDown }
				iconPosition="right"
				aria-expanded={ isOpen }
				aria-controls={ isOpen ? listId : undefined }
				onClick={ () => setIsOpen( ! isOpen ) }
				style={ { alignSelf: 'flex-start', paddingLeft: 0 } }
			>
				{ sprintf(
					/* translators: %d: How many earlier schedules there are. */
					__( 'Earlier schedules (%d)', 'gatherpress' ),
					schedules.length,
				) }
			</Button>
			{ isOpen && (
				// The role keeps it a list in Safari, which drops that from one without bullets.
				<VStack as="ul" role="list" id={ listId } spacing={ 3 } style={ { margin: 0 } }>
					{ schedules.map( ( schedule, index ) => (
						<li key={ index } style={ { margin: 0 } }>
							<Text as="p" style={ { margin: 0 } }>{ summarizeEarlier( schedule ) }</Text>
							<Text as="p" variant="muted" style={ { margin: 0 } }>{ earlierTime( schedule ) }</Text>
							{ schedule.venue_name && (
								<Text as="p" variant="muted" style={ { margin: 0 } }>{ atVenue( schedule ) }</Text>
							) }
						</li>
					) ) }
				</VStack>
			) }
		</VStack>
	);
};

export default EarlierSchedules;
