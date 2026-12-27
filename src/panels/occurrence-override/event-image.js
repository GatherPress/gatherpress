/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalVStack as VStack,
} from '@wordpress/components';
import { createHigherOrderComponent } from '@wordpress/compose';
import { useDispatch, useSelect } from '@wordpress/data';
import { useRef } from '@wordpress/element';
import { addFilter } from '@wordpress/hooks';

/**
 * Adds a button under the featured image control of an occurrence that brings back its event's image.
 *
 * Shown only while the occurrence has no image and its event has one. It picks the
 * event's image, and saving an occurrence with the event's image makes the occurrence
 * follow the event's again.
 *
 * @since TBD
 *
 * @param {Function} PostFeaturedImage The editor's featured image control.
 *
 * @return {Function} The control, with the button on an occurrence without an image.
 */
export const withEventImage = createHigherOrderComponent(
	( PostFeaturedImage ) =>
		function OccurrenceFeaturedImage( props ) {
			const { imageId, series } = useSelect( ( select ) => {
				const editor = select( 'core/editor' );

				return {
					imageId: editor.getEditedPostAttribute( 'featured_media' ),
					// Only an occurrence has it.
					series: editor.getCurrentPostAttribute( 'gatherpress_series' ),
				};
			}, [] );
			const { editPost } = useDispatch( 'core/editor' );
			const wrapper = useRef( null );

			if ( ! series?.featured_media ) {
				return <PostFeaturedImage { ...props } />;
			}

			const restore = () => {
				// The button goes away and WordPress swaps its control, so focus moves to what stays around them.
				wrapper.current.focus();
				editPost( { featured_media: series.featured_media } );
			};

			return (
				<div ref={ wrapper } tabIndex={ -1 }>
					<VStack spacing={ 2 }>
						<PostFeaturedImage { ...props } />
						{ ! imageId && (
							<Button variant="link" onClick={ restore }>
								{ sprintf(
									/* translators: %s: Singular post type label, e.g. "event". */
									__( 'Use the featured image of the %s', 'gatherpress' ),
									( series.singular_name || __( 'Event', 'gatherpress' ) ).toLowerCase(),
								) }
							</Button>
						) }
					</VStack>
				</div>
			);
		},
	'withEventImage',
);

addFilter( 'editor.PostFeaturedImage', 'gatherpress/occurrence-event-image', withEventImage );
