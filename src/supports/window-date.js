/**
 * WordPress dependencies
 */
import { createHigherOrderComponent } from '@wordpress/compose';
import { useSelect } from '@wordpress/data';
import { createContext, useContext, useEffect, useMemo } from '@wordpress/element';
import { addFilter } from '@wordpress/hooks';

/**
 * Internal dependencies
 */
import {
	isTimezoneAppended,
	resolveEventDateData,
	withOccurrence,
} from '../blocks/event-date/helpers';
import { OPENS_BEFORE_META } from '../components/RsvpWindow';
import { getFromSettings } from '../helpers/editor-settings';
import { findEventPostById } from '../helpers/event';
import { fillWindowDate, getOpening } from '../helpers/window-date';

/**
 * The blocks whose text shows the date in the editor.
 *
 * @since TBD
 *
 * @type {string[]}
 */
const TEXT_BLOCKS = [ 'core/paragraph', 'core/heading' ];

/**
 * When the event of the surrounding RSVP or RSVP Form block opens.
 *
 * `isNotOpenYet` says whether the blocks inside are what shows before it does,
 * and `isUnset` that the event is always open.
 *
 * @since TBD
 */
export const WindowDateContext = createContext( { opening: null, isNotOpenYet: false, isUnset: false } );

/**
 * Reads how long before its start a block's event opens for RSVPs.
 *
 * @since TBD
 *
 * @param {Object} attributes The RSVP or RSVP Form block's attributes.
 * @param {Object} context    The block's context.
 *
 * @return {string|undefined} The stored offset, empty when the event is always open, or undefined without an
 *                            event to ask, as in a template or while it loads.
 */
function useOpensBefore( attributes, context ) {
	const queryId = context?.queryId;
	const postId = attributes?.postId || context?.postId;

	return useSelect(
		( select ) => {
			const editor = select( 'core/editor' );
			const isEdited =
				!! postId && undefined === queryId && editor?.getCurrentPostId() === postId;
			const meta = isEdited
				? editor.getEditedPostAttribute( 'meta' )
				: postId && findEventPostById( select, postId )?.meta;

			return meta?.[ OPENS_BEFORE_META ];
		},
		[ postId, queryId ],
	);
}

/**
 * Whether what a block shows before RSVPs open has no use, since its event is always open.
 *
 * In a Query Loop every row shares the block, so one row's event doesn't decide.
 *
 * @since TBD
 *
 * @param {Object} attributes The RSVP or RSVP Form block's attributes.
 * @param {Object} context    The block's context.
 *
 * @return {boolean} True when it has no use.
 */
export function useIsAlwaysOpen( attributes, context ) {
	const opensBefore = useOpensBefore( attributes, context );

	return '' === opensBefore && ( !! attributes?.postId || undefined === context?.queryId );
}

/**
 * Leaves the not open yet status or preview once the event is always open.
 *
 * @since TBD
 *
 * @param {boolean}  isAlwaysOpen What `useIsAlwaysOpen()` gives.
 * @param {string}   current      The selected status or preview.
 * @param {Function} reset        Switches back to the default.
 */
export function useNotOpenYetReset( isAlwaysOpen, current, reset ) {
	useEffect( () => {
		if ( isAlwaysOpen && 'not_open_yet' === current ) {
			reset();
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps -- `reset` is new on every render.
	}, [ isAlwaysOpen, current ] );
}

/**
 * Gives the blocks inside an RSVP or RSVP Form block the date its event opens for RSVPs.
 *
 * @since TBD
 *
 * @param {Object}  props              Component props.
 * @param {Object}  props.attributes   The RSVP or RSVP Form block's attributes.
 * @param {Object}  props.context      The block's context.
 * @param {boolean} props.isNotOpenYet Whether every block inside is for before RSVPs open.
 * @param {Object}  props.children     The block's content.
 *
 * @return {JSX.Element} The content.
 */
export const WindowDateProvider = ( { attributes, context, isNotOpenYet = false, children } ) => {
	const { postId: ownPostId } = attributes;
	const { postType, queryId } = context;
	const postId = ownPostId || context.postId;
	const opensBefore = useOpensBefore( attributes, context );
	const isUnset = useIsAlwaysOpen( attributes, context );
	const selected = useSelect(
		( select ) => resolveEventDateData( select, postType, queryId, postId, !! ownPostId ),
		[ postId, ownPostId, postType, queryId ],
	);
	const { dateTimeStart, timezone, timezonePreference } = withOccurrence(
		selected,
		context[ 'gatherpress/occurrence' ],
		postId,
	);
	const showTimezone = isTimezoneAppended( timezonePreference, '', getFromSettings( 'showTimezone' ) );
	const value = useMemo(
		() => ( {
			opening: getOpening( opensBefore, dateTimeStart, timezone, showTimezone ),
			isNotOpenYet,
			isUnset,
		} ),
		[ opensBefore, dateTimeStart, timezone, showTimezone, isNotOpenYet, isUnset ],
	);

	return <WindowDateContext.Provider value={ value }>{ children }</WindowDateContext.Provider>;
};

/**
 * Shows when RSVPs open in place of a date format in brackets.
 *
 * The format shows while the block is selected, so it can be edited, as with
 * the count in the RSVP Response block's dropdown. Only the format is saved.
 *
 * @since TBD
 *
 * @param {Function} BlockEdit The block's edit component.
 *
 * @return {Function} The component showing the date.
 */
export const withWindowDate = createHigherOrderComponent(
	( BlockEdit ) => ( props ) => {
		const { attributes, isSelected, name } = props;
		const inherited = useContext( WindowDateContext );
		const { opening } = inherited;
		// In an RSVP Form, a block set to show before RSVPs open, and what's inside it.
		const startsNotice =
			! inherited.isNotOpenYet &&
			!! opening &&
			'show' === attributes?.metadata?.gatherpressRsvpFormVisibility?.whenNotOpenYet;
		const value = useMemo(
			() => ( { ...inherited, isNotOpenYet: inherited.isNotOpenYet || startsNotice } ),
			[ inherited, startsNotice ],
		);
		const isFilled = value.isNotOpenYet && ! isSelected && TEXT_BLOCKS.includes( name );
		const edit = (
			<BlockEdit
				{ ...props }
				attributes={
					isFilled
						? { ...attributes, content: fillWindowDate( String( attributes.content ?? '' ), opening ) }
						: attributes
				}
			/>
		);

		return startsNotice ? (
			<WindowDateContext.Provider value={ value }>{ edit }</WindowDateContext.Provider>
		) : (
			edit
		);
	},
	'withWindowDate',
);

addFilter( 'editor.BlockEdit', 'gatherpress/window-date', withWindowDate );
