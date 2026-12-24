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

/**
 * Picks a venue term for an event, or a venue post for any other block context.
 *
 * @since TBD In one occurrence's editor, picks the occurrence's venue term.
 *
 * @param {Object}   props           Properties of the 'gatherpress/venue'-block.
 * @param {string}   props.search    Current search string.
 * @param {Function} props.setSearch Sets the search string.
 *
 * @return {JSX.Element} The combobox.
 */
export const VenueComboboxProvider = ( { search, setSearch, ...props } ) => {
	// Without a block's context, that's the editor's event, which for one occurrence is its repeating event.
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
