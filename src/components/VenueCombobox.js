/**
 * WordPress dependencies
 */
import { ComboboxControl } from '@wordpress/components';
import { useDebounce } from '@wordpress/compose';

/**
 * Internal dependencies
 */
import { getVenueTaxonomy, useVenueOptions } from '../helpers/venue';

/**
 * A searchable list to choose a venue from, for an event or for a repeat rule.
 *
 * @since TBD
 *
 * @param {Object}      props               Component props.
 * @param {string}      props.label         The label.
 * @param {string}      props.help          Help shown under the list, if any.
 * @param {number|null} props.venueId       The chosen venue's term ID, if any.
 * @param {string}      props.venuePostType The venue post type.
 * @param {string}      props.search        What is typed.
 * @param {Function}    props.setSearch     Called with what is typed, once typing pauses.
 * @param {Function}    props.onChange      Called with the chosen venue's term ID and its slug, or without either
 *                                          when the venue is cleared.
 *
 * @return {JSX.Element} The list.
 */
const VenueCombobox = ( { label, help, venueId, venuePostType, search, setSearch, onChange } ) => {
	const { venueOptions } = useVenueOptions( search, venueId, getVenueTaxonomy( venuePostType ), venuePostType );
	// Each search is a request.
	const setSearchDebounced = useDebounce( setSearch, 300 );

	return (
		<ComboboxControl
			label={ label }
			help={ help }
			__next40pxDefaultSize
			onChange={ ( id ) => onChange( id, venueOptions.find( ( { value } ) => value === id )?.slug ) }
			onFilterValueChange={ setSearchDebounced }
			options={ venueOptions }
			value={ venueId || 'loading' }
		/>
	);
};

export default VenueCombobox;
