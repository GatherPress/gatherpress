/**
 * External dependencies
 */
import { v4 as uuidv4 } from 'uuid';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { FontSizePicker, PanelColorSettings } from '@wordpress/block-editor';
import {
	BaseControl,
	PanelBody,
	RangeControl,
	Button,
	Flex,
	FlexItem,
	TextControl,
	ToggleControl,
} from '@wordpress/components';

/**
 * Internal dependencies
 */
import { getLabelHtml, getLabelText, getOptionUpdates } from '../helpers';

/**
 * Renders styling and configuration panels for radio button form fields.
 *
 * @param {Object}   props               - Component props.
 * @param {Object}   props.attributes    - Block attributes object.
 * @param {Function} props.setAttributes - Function to update block attributes.
 *
 * @return {JSX.Element} The radio field styling and options panels.
 */
export default function RadioFieldPanels( { attributes, setAttributes } ) {
	const {
		radioOptions = [ { label: '', value: '', id: uuidv4() } ],
		fieldValue,
		required,
		labelFontSize,
		labelLineHeight,
		optionFontSize,
		optionLineHeight,
		labelTextColor,
		requiredTextColor,
		optionTextColor,
	} = attributes;

	// Handle radio option changes
	const updateRadioOption = ( index, field, value ) => {
		setAttributes(
			getOptionUpdates( {
				options: radioOptions,
				index,
				field,
				value,
				fieldValue,
			} ),
		);
	};

	const addRadioOption = () => {
		const newOptions = [
			...radioOptions,
			{ label: '', value: '', id: uuidv4() },
		];

		setAttributes( { radioOptions: newOptions } );
	};

	const removeRadioOption = ( index ) => {
		const optionToRemove = radioOptions[ index ];
		const newOptions = radioOptions.filter( ( _, i ) => i !== index );

		// Clear fieldValue if removing the selected option.
		const updates = { radioOptions: newOptions };
		if ( fieldValue === optionToRemove.value ) {
			updates.fieldValue = '';
		}

		setAttributes( updates );
	};

	return (
		<>
			<PanelBody title={ __( 'Radio Options', 'gatherpress' ) }>
				{ radioOptions.map( ( option, index ) => (
					<div key={ option.id }>
						<Flex
							justify="normal"
							gap="2"
							style={ { position: 'relative' } }
						>
							<FlexItem>
								<TextControl
									__next40pxDefaultSize
									label={ `${ __( 'Option', 'gatherpress' ) } ${ index + 1 }` }
									value={ getLabelText( option.label ) }
									onChange={ ( value ) =>
										updateRadioOption( index, 'label', getLabelHtml( value ) )
									}
									help={ __(
										'Label and value for this option.',
										'gatherpress',
									) }
								/>
								<ToggleControl
									label={ __(
										'Default Selected',
										'gatherpress',
									) }
									checked={
										fieldValue === option.value &&
										'' !== option.value
									}
									onChange={ ( checked ) => {
										setAttributes( {
											fieldValue: checked
												? option.value
												: '',
										} );
									} }
									help={ __(
										'Select this option by default.',
										'gatherpress',
									) }
								/>
							</FlexItem>
							<FlexItem>
								{ 1 < radioOptions.length && (
									<Button
										variant="secondary"
										isDestructive
										onClick={ () => removeRadioOption( index ) }
										style={ {
											padding: 0,
											position: 'absolute',
											top: '1.45rem',
											width: '2rem',
											height: '2rem',
										} }
										icon="no-alt"
										label={ __(
											'Remove option',
											'gatherpress',
										) }
									/>
								) }
							</FlexItem>
						</Flex>
					</div>
				) ) }
				<Button
					variant="secondary"
					onClick={ addRadioOption }
					style={ { marginTop: '0.75rem' } }
				>
					{ __( 'Add Option', 'gatherpress' ) }
				</Button>
			</PanelBody>

			<PanelBody title={ __( 'Label Styles', 'gatherpress' ) }>
				<BaseControl>
					<FontSizePicker
						__next40pxDefaultSize
						withReset={ true }
						onChange={ ( value ) =>
							setAttributes( { labelFontSize: value } )
						}
						value={ labelFontSize }
					/>
				</BaseControl>
				<RangeControl
					__next40pxDefaultSize
					label={ __( 'Line Height', 'gatherpress' ) }
					value={ labelLineHeight }
					onChange={ ( value ) =>
						setAttributes( { labelLineHeight: value } )
					}
					min={ 1 }
					max={ 3 }
					step={ 0.1 }
				/>
			</PanelBody>

			<PanelBody title={ __( 'Option Styles', 'gatherpress' ) }>
				<BaseControl>
					<FontSizePicker
						__next40pxDefaultSize
						withReset={ true }
						onChange={ ( value ) =>
							setAttributes( { optionFontSize: value } )
						}
						value={ optionFontSize }
					/>
				</BaseControl>

				<RangeControl
					__next40pxDefaultSize
					label={ __( 'Line Height', 'gatherpress' ) }
					value={ optionLineHeight }
					onChange={ ( value ) =>
						setAttributes( { optionLineHeight: value } )
					}
					min={ 1 }
					max={ 3 }
					step={ 0.1 }
				/>
			</PanelBody>

			<PanelColorSettings
				title={ __( 'Colors', 'gatherpress' ) }
				colorSettings={ [
					{
						value: labelTextColor,
						onChange: ( value ) =>
							setAttributes( { labelTextColor: value } ),
						label: __( 'Label Text', 'gatherpress' ),
					},
					...( required
						? [
							{
								value: requiredTextColor,
								onChange: ( value ) =>
									setAttributes( {
										requiredTextColor: value,
									} ),
								label: __( 'Required Text', 'gatherpress' ),
							},
						]
						: [] ),
					{
						value: optionTextColor,
						onChange: ( value ) =>
							setAttributes( { optionTextColor: value } ),
						label: __( 'Option Text', 'gatherpress' ),
					},
				] }
			/>
		</>
	);
}
