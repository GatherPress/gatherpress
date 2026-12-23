/**
 * WordPress dependencies
 */
import { useInstanceId } from '@wordpress/compose';
import {
	BaseControl,
	Flex,
	FlexBlock,
	FlexItem,
	SelectControl,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalNumberControl as NumberControl,
} from '@wordpress/components';
import { useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { getFromConfig } from '../helpers/editor-settings';
import { formatWindowOffset, MAX_AMOUNT, parseWindowOffset } from '../helpers/window-offset';

/**
 * WindowOffsetControl component.
 *
 * How long before an event something happens: an amount, and a unit such as
 * days. The unit is part of the value, so it is only stored with an amount,
 * and kept here while there is none.
 *
 * @since TBD
 *
 * @param {Object}   props           Component props.
 * @param {string}   props.label     The amount's label.
 * @param {string}   props.unitLabel The unit's label, for assistive technology.
 * @param {string}   props.help      The help text.
 * @param {string}   props.value     The stored value, such as `2*168` for 2 weeks, or empty for none.
 * @param {number}   props.min       The smallest amount.
 * @param {Function} props.onChange  Called with the new value.
 *
 * @return {JSX.Element} The amount and unit fields.
 */
const WindowOffsetControl = ( { label, unitLabel, help, value, min = 1, onChange } ) => {
	const id = useInstanceId( WindowOffsetControl, 'gatherpress-window-offset' );
	const units = getFromConfig( 'rsvpWindowUnits' );
	const offset = parseWindowOffset( value, units.map( ( { hours } ) => hours ) );
	const [ chosenUnit, setChosenUnit ] = useState( getFromConfig( 'defaultRsvpWindowUnit' ) );
	const unit = offset?.unit ?? chosenUnit;
	const amount = offset?.amount ?? '';

	return (
		<BaseControl id={ id } help={ help }>
			<Flex align="flex-end">
				<FlexBlock>
					<NumberControl
						__next40pxDefaultSize
						id={ id }
						aria-describedby={ `${ id }__help` }
						label={ label }
						value={ amount }
						min={ min }
						max={ MAX_AMOUNT }
						onChange={ ( next ) => {
							// Kept for when the amount is cleared, which clears the stored unit too.
							setChosenUnit( unit );
							onChange( formatWindowOffset( next, unit, min ) );
						} }
					/>
				</FlexBlock>
				<FlexItem>
					<SelectControl
						__next40pxDefaultSize
						label={ unitLabel }
						hideLabelFromVision
						value={ unit }
						options={ units.map( ( { hours, name } ) => ( { value: hours, label: name } ) ) }
						onChange={ ( next ) => {
							setChosenUnit( Number( next ) );
							onChange( formatWindowOffset( amount, next, min ) );
						} }
					/>
				</FlexItem>
			</Flex>
		</BaseControl>
	);
};

export default WindowOffsetControl;
