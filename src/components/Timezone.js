/**
 * WordPress dependencies
 */
import { SelectControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { useDispatch, useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { getFromConfig } from '../helpers/editor-settings';
import { enableSave } from '../helpers/editor';
import {
	maybeConvertUtcOffsetForDatabase,
	maybeConvertUtcOffsetForSelect,
} from '../helpers/datetime';
import { useIsStartedSeries } from '../helpers/repeat';

/**
 * Timezone component for GatherPress.
 *
 * This component allows users to select their preferred time zone from a list of choices.
 * It includes a SelectControl with options grouped by regions. The selected time zone is
 * stored in the state and updated via the setTimezone function.
 *
 * @since 0.27.0
 *
 * @return {JSX.Element} The rendered React component.
 */
const Timezone = () => {
	// A started series keeps its first occurrence's timezone, so it can't change here.
	const frozen = useIsStartedSeries();
	const { timezone } = useSelect(
		( select ) => ( {
			timezone: select( 'gatherpress/datetime' ).getTimezone(),
		} ),
		[],
	);
	const { setTimezone } = useDispatch( 'gatherpress/datetime' );
	const choices = getFromConfig( 'timezoneChoices' );

	return (
		<SelectControl
			__next40pxDefaultSize
			label={ __( 'Time Zone', 'gatherpress' ) }
			// Not `disabled`, which takes it out of the tab order, so keyboard users still reach the reason.
			aria-disabled={ frozen || undefined }
			// SelectControl ties its own help to the field, so the reason goes there.
			help={ frozen ? __( 'The first date has passed, so this can\'t change.', 'gatherpress' ) : undefined }
			value={ maybeConvertUtcOffsetForSelect( timezone ) }
			onChange={ ( value ) => {
				if ( frozen ) {
					return;
				}

				value = maybeConvertUtcOffsetForDatabase( value );
				setTimezone( value );
				enableSave();
			} }
		>
			{ choices &&
			'object' === typeof choices &&
			0 < Object.keys( choices ).length ? (
					Object.keys( choices ).map( ( group ) => {
						return (
							<optgroup key={ group } label={ group }>
								{ Object.keys( choices[ group ] ).map( ( item ) => {
									return (
										<option key={ item } value={ item }>
											{ choices[ group ][ item ] }
										</option>
									);
								} ) }
							</optgroup>
						);
					} )
				) : (
					<option value="">
						{ __( 'Error, no choices available', 'gatherpress' ) }
					</option>
				) }
		</SelectControl>
	);
};

export default Timezone;
