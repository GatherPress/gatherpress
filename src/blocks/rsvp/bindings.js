/**
 * WordPress dependencies
 */
import { InspectorControls } from '@wordpress/block-editor';
import { registerBlockBindingsSource } from '@wordpress/blocks';
import { PanelBody, SelectControl } from '@wordpress/components';
import { createHigherOrderComponent } from '@wordpress/compose';
import { addFilter } from '@wordpress/hooks';
import { __, _x } from '@wordpress/i18n';

const SOURCE = 'gatherpress/rsvp-window';
const DEFAULT_KEY = 'opens_message';

/**
 * What the editor shows for each text the source offers.
 *
 * The real date depends on the event, and on the date of a repeating event
 * being viewed, so the server fills it in.
 *
 * @since TBD
 *
 * @type {Object<string, string>}
 */
const PREVIEWS = {
	opens_message: __( 'RSVPs open on [date].', 'gatherpress' ),
	opens_date: __( '[date]', 'gatherpress' ),
};

/**
 * Lets blocks show when an event opens for RSVPs.
 *
 * Window_Binding registers the same source in PHP. It has no list of fields,
 * since the editor would then offer it on every paragraph of every post.
 *
 * @since TBD
 */
registerBlockBindingsSource( {
	name: SOURCE,
	label: _x( 'RSVP Window', 'Block Bindings Source', 'gatherpress' ),
	usesContext: [ 'postId' ],
	getValues: ( { bindings } ) =>
		Object.fromEntries(
			Object.entries( bindings ).map( ( [ attribute, { args } ] ) => [
				attribute,
				PREVIEWS[ args?.key ?? DEFAULT_KEY ],
			] ),
		),
} );

/**
 * Adds the choice between the sentence and the date to blocks bound to the source.
 *
 * @since TBD
 *
 * @param {Function} BlockEdit The block's edit component.
 *
 * @return {Function} The component with the control.
 */
const withRsvpWindowControls = createHigherOrderComponent(
	( BlockEdit ) => ( props ) => {
		const { attributes, setAttributes } = props;
		const metadata = attributes?.metadata;
		const binding = metadata?.bindings?.content;

		if ( SOURCE !== binding?.source ) {
			return <BlockEdit { ...props } />;
		}

		return (
			<>
				<BlockEdit { ...props } />
				<InspectorControls>
					<PanelBody title={ __( 'RSVP Window', 'gatherpress' ) }>
						<SelectControl
							__next40pxDefaultSize
							label={ __( 'Text', 'gatherpress' ) }
							help={ __(
								'The date is filled in for each event, or each date of a repeating event.',
								'gatherpress',
							) }
							value={ binding.args?.key ?? DEFAULT_KEY }
							options={ [
								{
									label: __( 'Whole sentence', 'gatherpress' ),
									value: 'opens_message',
								},
								{
									label: __( 'Only the date', 'gatherpress' ),
									value: 'opens_date',
								},
							] }
							onChange={ ( key ) =>
								setAttributes( {
									metadata: {
										...metadata,
										bindings: {
											...metadata.bindings,
											content: { ...binding, args: { ...binding.args, key } },
										},
									},
								} )
							}
						/>
					</PanelBody>
				</InspectorControls>
			</>
		);
	},
	'withRsvpWindowControls',
);

addFilter(
	'editor.BlockEdit',
	'gatherpress/rsvp-window-binding-controls',
	withRsvpWindowControls,
);
