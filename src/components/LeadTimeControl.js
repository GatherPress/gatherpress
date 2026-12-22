/**
 * WordPress dependencies
 */
import { _n } from '@wordpress/i18n';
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
import { formatLeadTime, MAX_AMOUNT, parseLeadTime } from '../helpers/lead-time';

/**
 * LeadTimeControl component.
 *
 * How long before an event something happens: an amount, and hours, days or
 * weeks. The unit is part of the value, so it is only stored with an amount,
 * and kept here while there is none.
 *
 * @since TBD
 *
 * @param {Object}   props           Component props.
 * @param {string}   props.label     The amount's label.
 * @param {string}   props.unitLabel The unit's label, for assistive technology.
 * @param {string}   props.help      The help text.
 * @param {string}   props.value     The duration, such as `P2W`, or empty for none.
 * @param {Function} props.onChange  Called with the new duration.
 *
 * @return {JSX.Element} The amount and unit fields.
 */
const LeadTimeControl = ( { label, unitLabel, help, value, onChange } ) => {
	const id = useInstanceId( LeadTimeControl, 'gatherpress-lead-time' );
	const leadTime = parseLeadTime( value );
	const [ chosenUnit, setChosenUnit ] = useState( 'days' );
	const unit = leadTime?.unit ?? chosenUnit;
	const amount = leadTime?.amount ?? '';
	// Without an amount, the units read as plurals.
	const count = amount || 2;

	return (
		<BaseControl id={ id } help={ help }>
			<Flex align="flex-end">
				<FlexItem style={ { width: '80px' } }>
					<NumberControl
						__next40pxDefaultSize
						id={ id }
						aria-describedby={ `${ id }__help` }
						label={ label }
						value={ amount }
						min={ 1 }
						max={ MAX_AMOUNT }
						onChange={ ( next ) => {
							// Kept for when the amount is cleared, which clears the stored unit too.
							setChosenUnit( unit );
							onChange( formatLeadTime( next, unit ) );
						} }
					/>
				</FlexItem>
				<FlexBlock>
					<SelectControl
						__next40pxDefaultSize
						label={ unitLabel }
						hideLabelFromVision
						value={ unit }
						options={ [
							{ value: 'hours', label: _n( 'hour', 'hours', count, 'gatherpress' ) },
							{ value: 'days', label: _n( 'day', 'days', count, 'gatherpress' ) },
							{ value: 'weeks', label: _n( 'week', 'weeks', count, 'gatherpress' ) },
						] }
						onChange={ ( next ) => {
							setChosenUnit( next );
							onChange( formatLeadTime( amount, next ) );
						} }
					/>
				</FlexBlock>
			</Flex>
		</BaseControl>
	);
};

export default LeadTimeControl;
