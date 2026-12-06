/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import {
	PanelBody,
	Placeholder,
	RangeControl,
	TextControl,
} from '@wordpress/components';
import { mapMarker } from '@wordpress/icons';

/**
 * Edit component for the Events Map block.
 *
 * The map itself only renders on the front end, so the editor shows a
 * placeholder next to the settings.
 *
 * @since TBD
 *
 * @param {Object}   props               Block props.
 * @param {Object}   props.attributes    Block attributes.
 * @param {Function} props.setAttributes Sets block attributes.
 *
 * @return {JSX.Element} The block editor UI.
 */
export default function Edit( { attributes, setAttributes } ) {
	const { latitude, longitude, numberOfEvents, height } = attributes;
	const blockProps = useBlockProps();

	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Settings', 'gatherpress' ) }>
					<TextControl
						label={ __( 'Default latitude', 'gatherpress' ) }
						help={ __(
							'With a default location, the nearest events come first. Without one, the soonest events do.',
							'gatherpress',
						) }
						value={ latitude }
						onChange={ ( value ) => setAttributes( { latitude: value } ) }
					/>
					<TextControl
						label={ __( 'Default longitude', 'gatherpress' ) }
						value={ longitude }
						onChange={ ( value ) =>
							setAttributes( { longitude: value } )
						}
					/>
					<RangeControl
						label={ __( 'Number of events', 'gatherpress' ) }
						value={ numberOfEvents }
						min={ 1 }
						max={ 100 }
						onChange={ ( value ) =>
							setAttributes( { numberOfEvents: value } )
						}
					/>
					<RangeControl
						label={ __( 'Map height (px)', 'gatherpress' ) }
						value={ height }
						min={ 200 }
						max={ 1000 }
						onChange={ ( value ) => setAttributes( { height: value } ) }
					/>
				</PanelBody>
			</InspectorControls>
			<div { ...blockProps }>
				<Placeholder
					icon={ mapMarker }
					label={ __( 'Events Map', 'gatherpress' ) }
					instructions={ __(
						'Upcoming events with a public location appear on the map on the front end.',
						'gatherpress',
					) }
				/>
			</div>
		</>
	);
}
