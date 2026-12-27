/**
 * WordPress dependencies
 */
import {
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalUseBlockPreview as useBlockPreview,
	BlockContextProvider,
	store as blockEditorStore,
	useBlockProps,
	useInnerBlocksProps,
} from '@wordpress/block-editor';
import { useSelect } from '@wordpress/data';
import { memo, useCallback, useEffect, useRef, useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import TEMPLATE from './template';

const TemplateInnerBlocks = ( {
	response,
	blocks,
	activeRsvpId,
	activateRsvp,
	activatedRsvpId,
	firstRsvpId,
} ) => {
	const { children, ...innerBlocksProps } = useInnerBlocksProps(
		{},
		{ template: TEMPLATE },
	);
	const isActive = response.commentId === ( activeRsvpId || firstRsvpId );

	// Activating a preview hides its own button (display: none), which strands
	// keyboard focus. When this response becomes the active one, move focus to
	// the revealed template content so focus follows the keyboard interaction.
	const childrenRef = useRef( null );

	useEffect( () => {
		// Only a preview the user activated moves focus. Effects also run when
		// the block mounts as the editor opens, and twice in React's Strict
		// Mode, and none of those may take focus from where the user is.
		if ( isActive && response.commentId === activatedRsvpId.current ) {
			activatedRsvpId.current = null;
			childrenRef.current?.focus();
		}
	}, [ isActive, activatedRsvpId, response.commentId ] );

	return (
		<div { ...innerBlocksProps }>
			{ isActive
				? <div ref={ childrenRef } tabIndex={ -1 }>{ children }</div>
				: null }

			<MemoizedRsvpTemplatePreview
				blocks={ blocks }
				commentId={ response.commentId }
				setActiveRsvpId={ activateRsvp }
				isHidden={ isActive }
			/>
		</div>
	);
};

const RsvpTemplatePreview = ( {
	blocks,
	commentId,
	setActiveRsvpId,
	isHidden,
} ) => {
	const blockPreviewProps = useBlockPreview( {
		blocks,
	} );

	const handleOnClick = () => {
		setActiveRsvpId( commentId );
	};

	const handleKeyDown = ( event ) => {
		if ( 'Enter' === event.key ) {
			event.preventDefault();
			handleOnClick();
		} else if ( ' ' === event.key ) {
			// Prevent scroll on Space; activation fires on keyup per button semantics.
			event.preventDefault();
		}
	};

	const handleKeyUp = ( event ) => {
		if ( ' ' === event.key ) {
			event.preventDefault();
			handleOnClick();
		}
	};

	// We have to hide the preview block if the `comment` props points to
	// the currently active block!

	// Or, to put it differently, every preview block is visible unless it is the
	// currently active block - in this case we render its inner blocks.
	const style = {
		display: isHidden ? 'none' : undefined,
	};

	return (
		<div
			{ ...blockPreviewProps }
			tabIndex={ 0 }
			role="button"
			style={ style }
			onClick={ handleOnClick }
			onKeyDown={ handleKeyDown }
			onKeyUp={ handleKeyUp }
		/>
	);
};

const MemoizedRsvpTemplatePreview = memo( RsvpTemplatePreview );

const List = ( {
	responses,
	blocks,
	blockProps,
	activeRsvpId,
	activateRsvp,
	activatedRsvpId,
	firstRsvpId,
	postId,
} ) => (
	<>
		{ responses.map( ( { commentId, ...response } ) => {
			// Force commentId to be an integer
			const forcedCommentId = parseInt( commentId, 10 );

			return (
				<BlockContextProvider
					key={ forcedCommentId }
					value={ {
						commentId:
								0 > forcedCommentId ? null : forcedCommentId,
						postId,
					} }
				>
					<TemplateInnerBlocks
						response={ {
							commentId: forcedCommentId,
							...response,
						} }
						blockProps={ blockProps }
						blocks={ blocks }
						activeRsvpId={ activeRsvpId }
						activateRsvp={ activateRsvp }
						activatedRsvpId={ activatedRsvpId }
						firstRsvpId={ firstRsvpId }
					/>
				</BlockContextProvider>
			);
		} ) }
	</>
);

const Edit = ( { clientId, context } ) => {
	const blockProps = useBlockProps();

	// Access the provided RSVP responses context from the parent block.
	const rsvpResponses = context?.[ 'gatherpress/rsvpResponses' ] ?? null;
	const rsvpLimitEnabled = context?.[ 'gatherpress/rsvpLimitEnabled' ] ?? false;
	const rsvpLimit = context?.[ 'gatherpress/rsvpLimit' ] ?? 8;
	const postId = context?.postId;

	// Without RSVPs this is NaN, and the example is the active one.
	const [ activeRsvpId, setActiveRsvpId ] = useState(
		parseInt( rsvpResponses?.attending?.records?.[ 0 ]?.commentId, 10 ),
	);

	// The RSVP whose preview the user activated, until its template takes focus.
	const activatedRsvpId = useRef( null );
	const activateRsvp = useCallback( ( commentId ) => {
		activatedRsvpId.current = commentId;
		setActiveRsvpId( commentId );
	}, [] );

	// Get the block's inner blocks.
	const { blocks } = useSelect(
		( select ) => {
			const { getBlocks } = select( blockEditorStore );
			return {
				blocks: getBlocks( clientId ),
			};
		},
		[ clientId ],
	);

	// Prepare RSVP data.
	let rsvps = [ { commentId: -1 } ];

	if ( rsvpResponses?.attending?.records?.length ) {
		rsvps = rsvpResponses.attending.records;

		// Apply limit if enabled.
		if ( rsvpLimitEnabled ) {
			rsvps = rsvps.slice( 0, rsvpLimit );
		}
	}

	return (
		<List
			responses={ rsvps }
			blockProps={ blockProps }
			blocks={ blocks }
			activeRsvpId={ activeRsvpId }
			activateRsvp={ activateRsvp }
			activatedRsvpId={ activatedRsvpId }
			firstRsvpId={ rsvps[ 0 ].commentId }
			postId={ postId }
		/>
	);
};

export default Edit;
