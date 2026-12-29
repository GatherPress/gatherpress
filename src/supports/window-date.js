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
import { noRsvpRules } from '../blocks/rsvp-form/visibility';
import { CLOSES_BEFORE_META, OPENS_BEFORE_META } from '../components/RsvpWindow';
import { getFromSettings } from '../helpers/editor-settings';
import { findEventPostById } from '../helpers/event';
import { fillWindowDate, getClosing, getOpening } from '../helpers/window-date';

/**
 * The blocks whose text shows the date in the editor.
 *
 * @since TBD
 *
 * @type {string[]}
 */
const TEXT_BLOCKS = [ 'core/paragraph', 'core/heading' ];

/**
 * When the event of the surrounding RSVP or RSVP Form block opens and closes.
 *
 * `moments` holds both, keyed by the state each belongs to: `not_open_yet`
 * and `closed`. `state` is the one the blocks inside are shown in, if any.
 * `preview` is the state an RSVP Form is previewed in.
 * `unsetStates` says which the event never has, since nothing sets them.
 *
 * @since TBD
 */
export const WindowDateContext = createContext( { moments: {}, state: '', preview: '', unsetStates: {} } );

/**
 * Reads how long before its start a block's event opens or closes for RSVPs.
 *
 * @since TBD
 *
 * @param {Object} attributes The RSVP or RSVP Form block's attributes.
 * @param {Object} context    The block's context.
 * @param {string} metaKey    The event meta key.
 *
 * @return {string|undefined} The stored offset, empty when the event has none, or undefined without an
 *                            event to ask, as in a template or while it loads.
 */
function useWindowOffset( attributes, context, metaKey ) {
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

			return meta?.[ metaKey ];
		},
		[ postId, queryId, metaKey ],
	);
}

/**
 * Which states a block's event never has, since it sets no opening or no closing.
 *
 * In a Query Loop every row shares the block, so one row's event doesn't decide.
 *
 * @since TBD
 *
 * @param {Object} attributes The RSVP or RSVP Form block's attributes.
 * @param {Object} context    The block's context.
 *
 * @return {{not_open_yet: boolean, closed: boolean}} True for a state with no use.
 */
export function useUnsetStates( attributes, context ) {
	const opensBefore = useWindowOffset( attributes, context, OPENS_BEFORE_META );
	const closesBefore = useWindowOffset( attributes, context, CLOSES_BEFORE_META );
	const isOneEvent = !! attributes?.postId || undefined === context?.queryId;

	return useMemo(
		() => ( {
			not_open_yet: isOneEvent && '' === opensBefore,
			closed: isOneEvent && '' === closesBefore,
		} ),
		[ isOneEvent, opensBefore, closesBefore ],
	);
}

/**
 * Leaves a state's status or preview once the event no longer has that state.
 *
 * @since TBD
 *
 * @param {Object}   unsetStates What `useUnsetStates()` gives.
 * @param {string}   current     The selected status or preview.
 * @param {Function} reset       Switches back to the default.
 */
export function useUnsetStateReset( unsetStates, current, reset ) {
	const isUnset = !! unsetStates[ current ];

	useEffect( () => {
		if ( isUnset ) {
			reset();
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps -- `reset` is new on every render.
	}, [ isUnset ] );
}

/**
 * Gives the blocks inside an RSVP or RSVP Form block the dates its event opens and closes for RSVPs.
 *
 * @since TBD
 *
 * @param {Object} props            Component props.
 * @param {Object} props.attributes The RSVP or RSVP Form block's attributes.
 * @param {Object} props.context    The block's context.
 * @param {string} props.state      The status every block inside is shown in, if there is one.
 * @param {string} props.preview    The state a form is previewed in, which its blocks set to show in it use.
 * @param {Object} props.children   The block's content.
 *
 * @return {JSX.Element} The content.
 */
export const WindowDateProvider = ( { attributes, context, state = '', preview = '', children } ) => {
	const { postId: ownPostId } = attributes;
	const { postType, queryId } = context;
	const postId = ownPostId || context.postId;
	const opensBefore = useWindowOffset( attributes, context, OPENS_BEFORE_META );
	const closesBefore = useWindowOffset( attributes, context, CLOSES_BEFORE_META );
	const unsetStates = useUnsetStates( attributes, context );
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
			moments: {
				not_open_yet: getOpening( opensBefore, dateTimeStart, timezone, showTimezone ),
				closed: getClosing( closesBefore, dateTimeStart, timezone, showTimezone ),
			},
			state,
			preview,
			unsetStates,
		} ),
		[ opensBefore, closesBefore, dateTimeStart, timezone, showTimezone, state, preview, unsetStates ],
	);

	return <WindowDateContext.Provider value={ value }>{ children }</WindowDateContext.Provider>;
};

/**
 * Shows when RSVPs open or closed in place of a date format in brackets.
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
		const { moments, preview } = inherited;
		const visibility = attributes?.metadata?.gatherpressRsvpFormVisibility;
		const rules = noRsvpRules();
		// In an RSVP Form, a block set to show in one of the states, and what's inside it. One set
		// to show in several has the date of the state previewed.
		const ownState = inherited.state
			? undefined
			: [ preview, ...Object.keys( moments ) ].find(
				( key ) => moments[ key ] && 'show' === visibility?.[ rules[ key ] ],
			);
		const state = ownState ?? inherited.state;
		const value = useMemo( () => ( { ...inherited, state } ), [ inherited, state ] );
		const moment = moments[ state ];
		const isFilled = moment && ! isSelected && TEXT_BLOCKS.includes( name );
		const edit = (
			<BlockEdit
				{ ...props }
				attributes={
					isFilled
						? { ...attributes, content: fillWindowDate( String( attributes.content ?? '' ), moment ) }
						: attributes
				}
			/>
		);

		return ownState ? (
			<WindowDateContext.Provider value={ value }>{ edit }</WindowDateContext.Provider>
		) : (
			edit
		);
	},
	'withWindowDate',
);

addFilter( 'editor.BlockEdit', 'gatherpress/window-date', withWindowDate );
