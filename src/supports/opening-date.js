/**
 * WordPress dependencies
 */
import { createHigherOrderComponent } from '@wordpress/compose';
import { useSelect } from '@wordpress/data';
import { createContext, useContext, useMemo } from '@wordpress/element';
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
import { fillOpeningDate, getOpening } from '../helpers/opening-date';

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
 * `isNotOpen` says whether the blocks inside are what shows before it does.
 *
 * @since TBD
 */
const OpeningContext = createContext( { opening: null, isNotOpen: false } );

/**
 * Gives the blocks inside an RSVP or RSVP Form block the date its event opens for RSVPs.
 *
 * @since TBD
 *
 * @param {Object}  props            Component props.
 * @param {Object}  props.attributes The RSVP or RSVP Form block's attributes.
 * @param {Object}  props.context    The block's context.
 * @param {boolean} props.isNotOpen  Whether every block inside is for before RSVPs open.
 * @param {Object}  props.children   The block's content.
 *
 * @return {JSX.Element} The content.
 */
export const OpeningProvider = ( { attributes, context, isNotOpen = false, children } ) => {
	const { postId: ownPostId } = attributes;
	const { postType, queryId } = context;
	const postId = ownPostId || context.postId;
	const selected = useSelect(
		( select ) => {
			const editor = select( 'core/editor' );
			const isEdited =
				!! postId && undefined === queryId && editor?.getCurrentPostId() === postId;
			const meta = isEdited
				? editor.getEditedPostAttribute( 'meta' )
				: postId && findEventPostById( select, postId )?.meta;

			return {
				...resolveEventDateData( select, postType, queryId, postId, !! ownPostId ),
				opensBefore: meta?.[ OPENS_BEFORE_META ],
			};
		},
		[ postId, ownPostId, postType, queryId ],
	);
	const { opensBefore, dateTimeStart, timezone, timezonePreference } = withOccurrence(
		selected,
		context[ 'gatherpress/occurrence' ],
		postId,
	);
	const showTimezone = isTimezoneAppended( timezonePreference, '', getFromSettings( 'showTimezone' ) );
	const value = useMemo(
		() => ( {
			opening: getOpening( opensBefore, dateTimeStart, timezone, showTimezone ),
			isNotOpen,
		} ),
		[ opensBefore, dateTimeStart, timezone, showTimezone, isNotOpen ],
	);

	return <OpeningContext.Provider value={ value }>{ children }</OpeningContext.Provider>;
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
export const withOpeningDate = createHigherOrderComponent(
	( BlockEdit ) => ( props ) => {
		const { attributes, isSelected, name } = props;
		const inherited = useContext( OpeningContext );
		const { opening } = inherited;
		// In an RSVP Form, a block set to show before RSVPs open, and what's inside it.
		const startsNotice =
			! inherited.isNotOpen &&
			!! opening &&
			'show' === attributes?.metadata?.gatherpressRsvpFormVisibility?.whenNotOpen;
		const value = useMemo(
			() => ( { opening, isNotOpen: inherited.isNotOpen || startsNotice } ),
			[ opening, inherited.isNotOpen, startsNotice ],
		);
		const isFilled = value.isNotOpen && ! isSelected && TEXT_BLOCKS.includes( name );
		const edit = (
			<BlockEdit
				{ ...props }
				attributes={
					isFilled
						? { ...attributes, content: fillOpeningDate( String( attributes.content ?? '' ), opening ) }
						: attributes
				}
			/>
		);

		return startsNotice ? (
			<OpeningContext.Provider value={ value }>{ edit }</OpeningContext.Provider>
		) : (
			edit
		);
	},
	'withOpeningDate',
);

addFilter( 'editor.BlockEdit', 'gatherpress/opening-date', withOpeningDate );
