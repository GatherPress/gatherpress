/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { useBlockProps, InspectorControls } from '@wordpress/block-editor';
import {
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalNumberControl as NumberControl,
	ExternalLink,
	PanelBody,
	SelectControl,
	TextControl,
	ToggleControl,
} from '@wordpress/components';

/**
 * Internal dependencies
 */
import DefaultField from './types/default';
import RadioField from './types/radio';
import SelectField from './types/select';
import CheckboxField from './types/checkbox';
import TextareaField from './types/textarea';
import HiddenField from './types/hidden';
import DefaultFieldPanels from './panels/default-field-panels';
import RadioFieldPanels from './panels/radio-field-panels';
import SelectFieldPanels from './panels/select-field-panels';
import CheckboxFieldPanels from './panels/checkbox-field-panels';
import FieldValue, { getLabelText } from './helpers';

/**
 * Edit component for the Form Field block.
 *
 * @param {Object}   props               The block props.
 * @param {Object}   props.attributes    The block attributes.
 * @param {Function} props.setAttributes Function to set block attributes.
 * @param {boolean}  props.isSelected    Whether the block is currently selected.
 *
 * @return {JSX.Element} The edit component.
 */
export default function Edit( { attributes, setAttributes, isSelected } ) {
	const {
		fieldType,
		fieldName,
		minValue,
		maxValue,
		placeholder,
		required,
		prefillCurrentUser,
		autocomplete,
		helpText,
		inputId,
	} = attributes;

	// Handle data attributes for conditional rendering.
	const additionalProps = {};
	if ( attributes[ 'data-gatherpress-no-render' ] ) {
		additionalProps[ 'data-gatherpress-no-render' ] = attributes[ 'data-gatherpress-no-render' ];
	}

	const blockProps = useBlockProps( additionalProps );

	/**
	 * Generate field name from label.
	 *
	 * @param {string} labelValue The label value to convert.
	 *
	 * @return {string} The generated field name.
	 */
	const generateFieldName = ( labelValue ) => {
		return getLabelText( labelValue )
			.toLowerCase()
			.trim()
			.replaceAll( /[^a-z0-9\s]/g, '' ) // Remove special characters.
			.split( /\s+/ ) // Split on whitespace sequences.
			.filter( ( part ) => 0 < part.length ) // Remove empty strings.
			.join( '_' ); // Join with underscores.
	};

	/**
	 * Get the default autocomplete value based on field type.
	 *
	 * Types without an unambiguous token return the empty string — the
	 * attribute's default — which the server resolves at render time
	 * (see Form_Field::resolve_autocomplete()). An empty value is "infer
	 * from the field type"; any stored token is an author choice.
	 *
	 * @param {string} value - The field type.
	 *
	 * @return {string} The default autocomplete value.
	 */
	const getDefaultAutocomplete = ( value ) => {
		switch ( value ) {
			case 'email':
				return 'email';
			case 'url':
				return 'url';
			case 'tel':
				return 'tel';
			default:
				return '';
		}
	};

	/**
	 * Get the appropriate field component based on field type.
	 *
	 * @return {JSX.Element} The field component.
	 */
	const getFieldComponent = () => {
		const commonProps = {
			attributes,
			setAttributes,
			blockProps,
			generateFieldName,
			isSelected,
		};

		switch ( fieldType ) {
			case 'radio':
				return <RadioField { ...commonProps } />;
			case 'select':
				return <SelectField { ...commonProps } />;
			case 'checkbox':
				return <CheckboxField { ...commonProps } />;
			case 'textarea':
				return <TextareaField { ...commonProps } />;
			case 'hidden':
				return <HiddenField { ...commonProps } />;
			default:
				return <DefaultField { ...commonProps } />;
		}
	};

	/**
	 * Get field-specific panels based on field type.
	 *
	 * @return {JSX.Element} The field-specific panels.
	 */
	const getFieldPanels = () => {
		const commonProps = { attributes, setAttributes };

		switch ( fieldType ) {
			case 'radio':
				return <RadioFieldPanels { ...commonProps } />;
			case 'select':
				return <SelectFieldPanels { ...commonProps } />;
			case 'checkbox':
				return <CheckboxFieldPanels { ...commonProps } />;
			case 'hidden':
				return <></>;
			default:
				return <DefaultFieldPanels { ...commonProps } />;
		}
	};

	return (
		<>
			{ getFieldComponent() }
			<InspectorControls>
				<PanelBody title={ __( 'Field Settings', 'gatherpress' ) }>
					<SelectControl
						__next40pxDefaultSize
						label={ __( 'Field Type', 'gatherpress' ) }
						value={ fieldType }
						options={ [
							{ label: __( 'Text', 'gatherpress' ), value: 'text' },
							{
								label: __( 'Email', 'gatherpress' ),
								value: 'email',
							},
							{
								label: __( 'Telephone', 'gatherpress' ),
								value: 'tel',
							},
							{ label: __( 'URL', 'gatherpress' ), value: 'url' },
							{
								label: __( 'Number', 'gatherpress' ),
								value: 'number',
							},
							{
								label: __( 'Textarea', 'gatherpress' ),
								value: 'textarea',
							},
							{
								label: __( 'Checkbox', 'gatherpress' ),
								value: 'checkbox',
							},
							{
								label: __( 'Radio', 'gatherpress' ),
								value: 'radio',
							},
							{
								label: __( 'Select', 'gatherpress' ),
								value: 'select',
							},
							{
								label: __( 'Hidden', 'gatherpress' ),
								value: 'hidden',
							},
						] }
						onChange={ ( value ) => {
							setAttributes( {
								fieldType: value,
								fieldValue: '', // Reset fieldValue when type changes.
								// The prefill source is type-specific, so a
								// type change resets the toggle too.
								prefillCurrentUser: false,
								autocomplete: getDefaultAutocomplete( value ),
							} );
						} }
					/>
					<TextControl
						__next40pxDefaultSize
						label={ __( 'Field Name', 'gatherpress' ) }
						value={ fieldName }
						onChange={ ( value ) => {
							// Only allow alphanumeric, underscore, and hyphen.
							const sanitized = value.replaceAll(
								/[^a-zA-Z0-9_-]/g,
								'',
							);

							setAttributes( { fieldName: sanitized } );
						} }
						help={ __(
							'The name attribute for the form field.',
							'gatherpress',
						) }
					/>

					<TextControl
						__next40pxDefaultSize
						label={ __( 'Input ID', 'gatherpress' ) }
						value={ inputId }
						onChange={ ( value ) => {
							// An HTML id cannot contain whitespace.
							const sanitized = value.replaceAll( /\s/g, '' );

							setAttributes( { inputId: sanitized } );
						} }
						help={ __(
							'Optional. Sets a fixed id on the field instead of a generated one. Must be unique on the page.',
							'gatherpress',
						) }
					/>

					{ 'hidden' !== fieldType && (
						<TextControl
							__next40pxDefaultSize
							label={ __( 'Help Text', 'gatherpress' ) }
							value={ helpText }
							onChange={ ( value ) =>
								setAttributes( { helpText: value } )
							}
							help={ __(
								'Optional description shown below the field and announced by screen readers.',
								'gatherpress',
							) }
						/>
					) }

					{ 'hidden' !== fieldType && (
						<ToggleControl
							label={ __( 'Required', 'gatherpress' ) }
							checked={ required }
							onChange={ ( value ) =>
								setAttributes( { required: value } )
							}
							help={ __(
								'Make this field required.',
								'gatherpress',
							) }
						/>
					) }

					{ [ 'text', 'email' ].includes( fieldType ) && (
						<ToggleControl
							label={
								'email' === fieldType
									? __(
										'Prefill with user email',
										'gatherpress',
									)
									: __(
										'Prefill with user name',
										'gatherpress',
									)
							}
							checked={ prefillCurrentUser }
							onChange={ ( value ) =>
								setAttributes( { prefillCurrentUser: value } )
							}
							help={
								'email' === fieldType
									? __(
										'Prefill with the email address of the logged-in user, overriding the default value. Logged-out viewers see the default value.',
										'gatherpress',
									)
									: __(
										'Prefill with the display name of the logged-in user, overriding the default value. Logged-out viewers see the default value.',
										'gatherpress',
									)
							}
						/>
					) }

					<FieldValue
						fieldType={ fieldType }
						attributes={ attributes }
						setAttributes={ setAttributes }
					/>

					{ ! [ 'hidden', 'checkbox', 'radio', 'select' ].includes( fieldType ) && (
						<>
							<TextControl
								__next40pxDefaultSize
								label={ __( 'Placeholder', 'gatherpress' ) }
								value={ placeholder }
								onChange={ ( value ) =>
									setAttributes( { placeholder: value } )
								}
								help={ __(
									'Placeholder text shown inside the field.',
									'gatherpress',
								) }
							/>
							<NumberControl
								__next40pxDefaultSize
								label={
									'number' === fieldType
										? __( 'Minimum Value', 'gatherpress' )
										: __( 'Minimum Length', 'gatherpress' )
								}
								value={ minValue }
								onChange={ ( value ) =>
									setAttributes( {
										minValue:
											'' === value
												? undefined
												: parseInt( value, 10 ),
									} )
								}
								min={ 0 }
								help={
									'number' === fieldType
										? __(
											'Minimum allowed value for this number field.',
											'gatherpress',
										)
										: __(
											'Minimum number of characters required.',
											'gatherpress',
										)
								}
							/>
							<NumberControl
								__next40pxDefaultSize
								label={
									'number' === fieldType
										? __( 'Maximum Value', 'gatherpress' )
										: __( 'Maximum Length', 'gatherpress' )
								}
								value={ maxValue }
								onChange={ ( value ) =>
									setAttributes( {
										maxValue:
											'' === value
												? undefined
												: parseInt( value, 10 ),
									} )
								}
								min={ 0 }
								help={
									'number' === fieldType
										? __(
											'Maximum allowed value for this number field.',
											'gatherpress',
										)
										: __(
											'Maximum number of characters allowed.',
											'gatherpress',
										)
								}
							/>
						</>
					) }

					{ ! [ 'hidden' ].includes( fieldType ) && (
						<TextControl
							__next40pxDefaultSize
							label={ __( 'Autocomplete', 'gatherpress' ) }
							value={ autocomplete }
							onChange={ ( value ) => {
								// Only allow lowercase alphanumeric, underscore, hyphen, space.
								const sanitized = value.replaceAll(
									/[^a-z0-9_\s-]/g,
									'',
								);

								setAttributes( { autocomplete: sanitized } );
							} }
							help={
								<>
									{ __(
										'Controls browser autocomplete behavior. Leave empty to infer from the field type, or enter "on", "off", or specific values like "email", "name", etc.',
										'gatherpress',
									) }
									<br />
									<ExternalLink href="https://developer.mozilla.org/en-US/docs/Web/HTML/Attributes/autocomplete">
										{ __( 'Learn more', 'gatherpress' ) }
									</ExternalLink>
								</>
							}
						/>
					) }
				</PanelBody>
				{ getFieldPanels() }
			</InspectorControls>
		</>
	);
}
