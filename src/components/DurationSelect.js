/**
 * WordPress dependencies
 */
import { SelectControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { durationOptions } from '../helpers/datetime';

/**
 * The Duration dropdown: the preset lengths, and a last option to set an end time instead.
 *
 * It holds no state, so an event and a repeat schedule's change share it.
 *
 * @since TBD
 *
 * @param {Object}         props          Component props.
 * @param {number|boolean} props.value    The preset chosen, in hours, or false for none of them.
 * @param {Function}       props.onChange Called with the preset chosen, in hours, or false to set an end time.
 * @param {string}         props.locked   Why it can't change, if it can't.
 *
 * @return {JSX.Element} The dropdown.
 */
const DurationSelect = ( { value, onChange, locked } ) => (
	<SelectControl
		__next40pxDefaultSize
		label={ __( 'Duration', 'gatherpress' ) }
		// Not `disabled`, which takes it out of the tab order, so keyboard users still reach the reason.
		aria-disabled={ Boolean( locked ) || undefined }
		// SelectControl ties its own help to the field, so the reason goes there.
		help={ locked }
		value={ value }
		options={ durationOptions() }
		onChange={ ( next ) => {
			if ( ! locked ) {
				onChange( 'false' === next ? false : parseFloat( next ) );
			}
		} }
	/>
);

export default DurationSelect;
