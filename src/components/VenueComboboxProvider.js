/**
 * WordPress dependencies
 */
import { useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { VenueTermsCombobox } from './VenueTermsCombobox';
import { VenuePostsCombobox } from './VenuePostsCombobox';
import { getEventPostType, usePostTypeSupports } from '../helpers/event';

export const VenueComboboxProvider = ( { search, setSearch, ...props } ) => {
	// Without a block's context, that's the editor's event, which for one date is its repeating event.
	const postType = useSelect(
		( select ) => props?.context?.postType || getEventPostType( select ),
		[ props?.context?.postType ],
	);
	const isEventContext = usePostTypeSupports( 'gatherpress-venue', postType );
	return (
		<>
			{ isEventContext && (
				<VenueTermsCombobox
					{ ...props }
					search={ search }
					setSearch={ setSearch }
				/>
			) }
			{ ! isEventContext && (
				<VenuePostsCombobox
					{ ...props }
					search={ search }
					setSearch={ setSearch }
				/>
			) }
		</>
	);
};
