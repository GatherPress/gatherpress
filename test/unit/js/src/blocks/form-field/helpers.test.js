/**
 * External dependencies
 */
import { describe, expect, it, jest, beforeEach } from '@jest/globals';

/**
 * Internal dependencies
 */
import FieldValue, {
	getInputStyles,
	getLabelStyles,
	getLabelWrapperStyles,
	getOptionStyles,
	getLabelHtml,
	getLabelText,
	getOptionUpdates,
	getWrapperClasses,
} from '@src/blocks/form-field/helpers';

/**
 * Mock WordPress i18n.
 */
jest.mock( '@wordpress/i18n', () => ( {
	__: jest.fn( ( text ) => text ),
} ) );

/**
 * Mock WordPress components.
 */
jest.mock( '@wordpress/components', () => ( {
	TextControl: jest.fn( ( props ) => ( { type: 'TextControl', props } ) ),
	TextareaControl: jest.fn( ( props ) => ( { type: 'TextareaControl', props } ) ),
	ToggleControl: jest.fn( ( props ) => ( { type: 'ToggleControl', props } ) ),
} ) );

describe( 'Form field helper functions', () => {
	describe( 'getInputStyles', () => {
		it( 'returns basic opacity style for all field types', () => {
			const result = getInputStyles( 'text', {} );

			expect( result ).toHaveProperty( 'opacity', 1 );
		} );

		it( 'applies font and text styles for text-based inputs', () => {
			const attributes = {
				inputFontSize: '16px',
				inputLineHeight: '1.5',
				inputPadding: 10,
				inputBorderWidth: 2,
				inputBorderRadius: 5,
				fieldWidth: 75,
				fieldTextColor: '#333',
				fieldBackgroundColor: '#fff',
				borderColor: '#ccc',
			};

			const result = getInputStyles( 'text', attributes );

			expect( result.fontSize ).toBe( '16px' );
			expect( result.lineHeight ).toBe( '1.5' );
			expect( result.color ).toBe( '#333' );
			expect( result.backgroundColor ).toBe( '#fff' );
			expect( result.padding ).toBe( '10px' );
			expect( result.borderRadius ).toBe( '5px' );
			expect( result.width ).toBe( '75%' );
			expect( result.borderWidth ).toBe( '2px' );
			expect( result.borderColor ).toBe( '#ccc' );
			expect( result.cursor ).toBe( 'text' );
		} );

		it( 'does not apply text styles for checkbox inputs', () => {
			const attributes = {
				inputFontSize: '16px',
				inputPadding: 10,
			};

			const result = getInputStyles( 'checkbox', attributes );

			expect( result.fontSize ).toBeUndefined();
			expect( result.padding ).toBeUndefined();
			expect( result.cursor ).toBe( 'default' );
			expect( result.opacity ).toBe( 1 );
		} );

		it( 'does not apply text styles for radio inputs', () => {
			const attributes = {
				inputFontSize: '16px',
				inputPadding: 10,
			};

			const result = getInputStyles( 'radio', attributes );

			expect( result.fontSize ).toBeUndefined();
			expect( result.padding ).toBeUndefined();
			expect( result.cursor ).toBe( 'default' );
			expect( result.opacity ).toBe( 1 );
		} );

		it( 'does not apply text styles for hidden inputs', () => {
			const attributes = {
				inputFontSize: '16px',
				inputPadding: 10,
			};

			const result = getInputStyles( 'hidden', attributes );

			expect( result.fontSize ).toBeUndefined();
			expect( result.padding ).toBeUndefined();
			expect( result.cursor ).toBe( 'default' );
		} );

		it( 'applies transparent background when no background color is set for text inputs', () => {
			const result = getInputStyles( 'text', {} );

			expect( result.backgroundColor ).toBe( 'transparent' );
		} );

		it( 'applies inherit color when no text color is set', () => {
			const result = getInputStyles( 'text', {} );

			expect( result.color ).toBe( 'inherit' );
		} );

		it( 'does not override background color when set', () => {
			const attributes = {
				fieldBackgroundColor: '#f0f0f0',
			};

			const result = getInputStyles( 'text', attributes );

			expect( result.backgroundColor ).toBe( '#f0f0f0' );
		} );

		it( 'handles textarea field type with text styles', () => {
			const attributes = {
				inputFontSize: '14px',
				inputLineHeight: '1.6',
			};

			const result = getInputStyles( 'textarea', attributes );

			expect( result.fontSize ).toBe( '14px' );
			expect( result.lineHeight ).toBe( '1.6' );
			expect( result.cursor ).toBe( 'text' );
		} );
	} );

	describe( 'getLabelStyles', () => {
		it( 'returns cursor text style by default', () => {
			const result = getLabelStyles( {} );

			expect( result.cursor ).toBe( 'text' );
		} );

		it( 'applies label text color when provided', () => {
			const attributes = {
				labelTextColor: '#666',
			};

			const result = getLabelStyles( attributes );

			expect( result.color ).toBe( '#666' );
			expect( result.cursor ).toBe( 'text' );
		} );

		it( 'does not set color when labelTextColor is not provided', () => {
			const result = getLabelStyles( {} );

			expect( result.color ).toBeUndefined();
		} );
	} );

	describe( 'getLabelWrapperStyles', () => {
		it( 'returns empty object when no attributes provided', () => {
			const result = getLabelWrapperStyles( {} );

			expect( Object.keys( result ).length ).toBe( 0 );
		} );

		it( 'applies font size when provided', () => {
			const attributes = {
				labelFontSize: '18px',
			};

			const result = getLabelWrapperStyles( attributes );

			expect( result.fontSize ).toBe( '18px' );
		} );

		it( 'applies line height when provided', () => {
			const attributes = {
				labelLineHeight: '1.8',
			};

			const result = getLabelWrapperStyles( attributes );

			expect( result.lineHeight ).toBe( '1.8' );
		} );

		it( 'applies both font size and line height', () => {
			const attributes = {
				labelFontSize: '16px',
				labelLineHeight: '1.5',
			};

			const result = getLabelWrapperStyles( attributes );

			expect( result.fontSize ).toBe( '16px' );
			expect( result.lineHeight ).toBe( '1.5' );
		} );
	} );

	describe( 'getOptionStyles', () => {
		it( 'returns cursor text style by default', () => {
			const result = getOptionStyles( {} );

			expect( result.cursor ).toBe( 'text' );
		} );

		it( 'applies option font size when provided', () => {
			const attributes = {
				optionFontSize: '14px',
			};

			const result = getOptionStyles( attributes );

			expect( result.fontSize ).toBe( '14px' );
		} );

		it( 'applies option line height when provided', () => {
			const attributes = {
				optionLineHeight: '1.4',
			};

			const result = getOptionStyles( attributes );

			expect( result.lineHeight ).toBe( '1.4' );
		} );

		it( 'applies option text color when provided', () => {
			const attributes = {
				optionTextColor: '#444',
			};

			const result = getOptionStyles( attributes );

			expect( result.color ).toBe( '#444' );
		} );

		it( 'applies all option styles together', () => {
			const attributes = {
				optionFontSize: '15px',
				optionLineHeight: '1.6',
				optionTextColor: '#555',
			};

			const result = getOptionStyles( attributes );

			expect( result.fontSize ).toBe( '15px' );
			expect( result.lineHeight ).toBe( '1.6' );
			expect( result.color ).toBe( '#555' );
			expect( result.cursor ).toBe( 'text' );
		} );
	} );

	describe( 'getWrapperClasses', () => {
		it( 'returns basic field type class', () => {
			const blockProps = { className: '' };

			const result = getWrapperClasses( 'text', blockProps, false );

			expect( result ).toBe( 'gatherpress-form-field--text' );
		} );

		it( 'includes blockProps className if provided', () => {
			const blockProps = { className: 'custom-class' };

			const result = getWrapperClasses( 'text', blockProps, false );

			expect( result ).toBe( 'custom-class gatherpress-form-field--text' );
		} );

		it( 'adds inline layout class for text fields when inlineLayout is true', () => {
			const blockProps = { className: '' };

			const result = getWrapperClasses( 'text', blockProps, true );

			expect( result ).toContain( 'gatherpress-inline-layout' );
			expect( result ).toContain( 'gatherpress-form-field--text' );
		} );

		it( 'does not add inline layout class for checkbox fields', () => {
			const blockProps = { className: '' };

			const result = getWrapperClasses( 'checkbox', blockProps, true );

			expect( result ).not.toContain( 'gatherpress-inline-layout' );
			expect( result ).toBe( 'gatherpress-form-field--checkbox' );
		} );

		it( 'does not add inline layout class for radio fields', () => {
			const blockProps = { className: '' };

			const result = getWrapperClasses( 'radio', blockProps, true );

			expect( result ).not.toContain( 'gatherpress-inline-layout' );
		} );

		it( 'does not add inline layout class for hidden fields', () => {
			const blockProps = { className: '' };

			const result = getWrapperClasses( 'hidden', blockProps, true );

			expect( result ).not.toContain( 'gatherpress-inline-layout' );
		} );

		it( 'does not add inline layout class for textarea fields', () => {
			const blockProps = { className: '' };

			const result = getWrapperClasses( 'textarea', blockProps, true );

			expect( result ).not.toContain( 'gatherpress-inline-layout' );
		} );

		it( 'adds inline layout class for email fields when inlineLayout is true', () => {
			const blockProps = { className: '' };

			const result = getWrapperClasses( 'email', blockProps, true );

			expect( result ).toContain( 'gatherpress-inline-layout' );
		} );

		it( 'handles undefined className in blockProps', () => {
			const blockProps = {};

			const result = getWrapperClasses( 'text', blockProps, false );

			expect( result ).toBe( 'gatherpress-form-field--text' );
		} );

		it( 'trims whitespace from final class string', () => {
			const blockProps = { className: '  extra-spaces  ' };

			const result = getWrapperClasses( 'text', blockProps, false );

			// Should not have leading/trailing spaces.
			expect( result ).toBe( result.trim() );
		} );

		it( 'uses default inlineLayout value of false when not provided', () => {
			const blockProps = { className: '' };

			// Call without third parameter to test default value.
			const result = getWrapperClasses( 'text', blockProps );

			// Should not include inline layout class when using default false.
			expect( result ).not.toContain( 'gatherpress-inline-layout' );
			expect( result ).toBe( 'gatherpress-form-field--text' );
		} );
	} );

	describe( 'FieldValue', () => {
		const mockSetAttributes = jest.fn();

		beforeEach( () => {
			mockSetAttributes.mockClear();
		} );

		it( 'renders TextControl for email field type and calls onChange', () => {
			const attributes = { fieldValue: 'test@example.com' };
			const result = FieldValue( {
				fieldType: 'email',
				attributes,
				setAttributes: mockSetAttributes,
			} );

			expect( result ).toBeTruthy();
			expect( result.props ).toBeDefined();

			// Test onChange callback.
			result.props.onChange( 'new@example.com' );
			expect( mockSetAttributes ).toHaveBeenCalledWith( {
				fieldValue: 'new@example.com',
			} );
		} );

		it( 'renders TextControl for url field type and calls onChange', () => {
			const attributes = { fieldValue: 'https://example.com' };
			const result = FieldValue( {
				fieldType: 'url',
				attributes,
				setAttributes: mockSetAttributes,
			} );

			expect( result ).toBeTruthy();
			expect( result.props ).toBeDefined();

			// Test onChange callback.
			result.props.onChange( 'https://newsite.com' );
			expect( mockSetAttributes ).toHaveBeenCalledWith( {
				fieldValue: 'https://newsite.com',
			} );
		} );

		it( 'renders TextControl for tel field type and calls onChange', () => {
			const attributes = { fieldValue: '555-1234' };
			const result = FieldValue( {
				fieldType: 'tel',
				attributes,
				setAttributes: mockSetAttributes,
			} );

			expect( result ).toBeTruthy();
			expect( result.props ).toBeDefined();

			// Test onChange callback.
			result.props.onChange( '555-5678' );
			expect( mockSetAttributes ).toHaveBeenCalledWith( {
				fieldValue: '555-5678',
			} );
		} );

		it( 'renders TextControl for number field type and calls onChange', () => {
			const attributes = { fieldValue: '42' };
			const result = FieldValue( {
				fieldType: 'number',
				attributes,
				setAttributes: mockSetAttributes,
			} );

			expect( result ).toBeTruthy();
			expect( result.props ).toBeDefined();

			// Test onChange callback.
			result.props.onChange( '99' );
			expect( mockSetAttributes ).toHaveBeenCalledWith( {
				fieldValue: '99',
			} );
		} );

		it( 'renders TextareaControl for textarea field type and calls onChange', () => {
			const attributes = { fieldValue: 'Some text content' };
			const result = FieldValue( {
				fieldType: 'textarea',
				attributes,
				setAttributes: mockSetAttributes,
			} );

			expect( result ).toBeTruthy();
			expect( result.props ).toBeDefined();

			// Test onChange callback.
			result.props.onChange( 'Updated content' );
			expect( mockSetAttributes ).toHaveBeenCalledWith( {
				fieldValue: 'Updated content',
			} );
		} );

		it( 'renders ToggleControl for checkbox field type and calls onChange', () => {
			const attributes = { fieldValue: true };
			const result = FieldValue( {
				fieldType: 'checkbox',
				attributes,
				setAttributes: mockSetAttributes,
			} );

			expect( result ).toBeTruthy();
			expect( result.props ).toBeDefined();

			// Test onChange callback.
			result.props.onChange( false );
			expect( mockSetAttributes ).toHaveBeenCalledWith( {
				fieldValue: false,
			} );
		} );

		it( 'returns null for radio field type', () => {
			const attributes = { fieldValue: '' };
			const result = FieldValue( {
				fieldType: 'radio',
				attributes,
				setAttributes: mockSetAttributes,
			} );

			expect( result ).toBeNull();
		} );

		it( 'returns null for select field type', () => {
			const attributes = { fieldValue: 'engineering' };
			const result = FieldValue( {
				fieldType: 'select',
				attributes,
				setAttributes: mockSetAttributes,
			} );

			// The default is chosen from the option list, so a free-text
			// control here could name a value no option carries.
			expect( result ).toBeNull();
		} );

		it( 'renders TextControl for hidden field type and calls onChange', () => {
			const attributes = { fieldValue: 'hidden-value' };
			const result = FieldValue( {
				fieldType: 'hidden',
				attributes,
				setAttributes: mockSetAttributes,
			} );

			expect( result ).toBeTruthy();
			expect( result.props ).toBeDefined();

			// Test onChange callback.
			result.props.onChange( 'new-hidden-value' );
			expect( mockSetAttributes ).toHaveBeenCalledWith( {
				fieldValue: 'new-hidden-value',
			} );
		} );

		it( 'renders TextControl for default/text field type and calls onChange', () => {
			const attributes = { fieldValue: 'default text' };
			const result = FieldValue( {
				fieldType: 'text',
				attributes,
				setAttributes: mockSetAttributes,
			} );

			expect( result ).toBeTruthy();
			expect( result.props ).toBeDefined();

			// Test onChange callback.
			result.props.onChange( 'updated text' );
			expect( mockSetAttributes ).toHaveBeenCalledWith( {
				fieldValue: 'updated text',
			} );
		} );
	} );
} );

describe( 'getOptionUpdates', () => {
	const options = [
		{ label: 'One', value: 'one', id: 'a' },
		{ label: 'Two', value: 'two', id: 'b' },
	];

	it( 'regenerates the option value from an edited label', () => {
		const updates = getOptionUpdates( {
			options,
			index: 0,
			field: 'label',
			value: 'First Choice',
			fieldValue: '',
		} );

		expect( updates.radioOptions[ 0 ].label ).toBe( 'First Choice' );
		expect( updates.radioOptions[ 0 ].value ).toBe( 'first-choice' );
	} );

	it( 'moves the default along when the edited option was the default', () => {
		const updates = getOptionUpdates( {
			options,
			index: 0,
			field: 'label',
			value: 'Uno',
			fieldValue: 'one',
		} );

		// Without this the default would still point at "one", which no
		// option carries any more, silently losing the selection.
		expect( updates.fieldValue ).toBe( 'uno' );
	} );

	it( 'leaves the default alone when another option is edited', () => {
		const updates = getOptionUpdates( {
			options,
			index: 1,
			field: 'label',
			value: 'Dos',
			fieldValue: 'one',
		} );

		expect( updates.fieldValue ).toBeUndefined();
	} );

	it( 'does not make a blank option the default when its label is typed', () => {
		const updates = getOptionUpdates( {
			options: [ ...options, { label: '', value: '', id: 'c' } ],
			index: 2,
			field: 'label',
			value: 'Three',
			fieldValue: '',
		} );

		// An empty field value means no default is set, so it must stay unset.
		expect( updates.fieldValue ).toBeUndefined();
	} );

	it( 'does not mutate the options it was given', () => {
		const original = [ { label: 'One', value: 'one', id: 'a' } ];

		getOptionUpdates( {
			options: original,
			index: 0,
			field: 'label',
			value: 'Changed',
			fieldValue: 'one',
		} );

		expect( original[ 0 ].label ).toBe( 'One' );
		expect( original[ 0 ].value ).toBe( 'one' );
	} );

	it( 'leaves the value alone when the edited field is not the label', () => {
		const updates = getOptionUpdates( {
			options: [ { label: 'One', value: 'one', id: 'a' } ],
			index: 0,
			field: 'value',
			value: 'typed-directly',
			fieldValue: 'one',
		} );

		// Editing the value is the author saying what it should be, so nothing
		// regenerates it from the label.
		expect( updates.radioOptions[ 0 ].value ).toBe( 'typed-directly' );
		expect( updates.radioOptions[ 0 ].label ).toBe( 'One' );
	} );

	it( 'keeps the raw label as the value when it has nothing to slug', () => {
		const updates = getOptionUpdates( {
			options: [ { label: 'One', value: 'one', id: 'a' } ],
			index: 0,
			field: 'label',
			value: '!!!',
			fieldValue: 'one',
		} );

		// Every character is stripped by the slug rules, and an option with an
		// empty value could never be selected, so the label stands in for it.
		expect( updates.radioOptions[ 0 ].value ).toBe( '!!!' );
	} );

	it( 'makes the value from the label\'s text, not its HTML', () => {
		const valueOf = ( label ) =>
			getOptionUpdates( {
				options: [ { label: '', value: '', id: 'a' } ],
				index: 0,
				field: 'label',
				value: label,
				fieldValue: '',
			} ).radioOptions[ 0 ].value;

		expect( valueOf( 'Fish &amp; chips' ) ).toBe( 'fish-chips' );
		expect( valueOf( 'Vegan <span class="gatherpress-tooltip">menu</span>' ) ).toBe( 'vegan-menu' );
		// A label without Latin letters or digits is its own value.
		expect( valueOf( '魚 &amp; 米' ) ).toBe( '魚 & 米' );
	} );
} );

describe( 'the text and HTML of a label', () => {
	it( 'keep every character, and lose only the tags', () => {
		expect( getLabelText( 'Fish &amp; <em>chips</em> ' ) ).toBe( 'Fish & chips ' );
		expect( getLabelText( undefined ) ).toBe( '' );
		expect( getLabelHtml( 'Under <18 & over 65' ) ).toBe( 'Under &lt;18 &amp; over 65' );
		expect( getLabelText( getLabelHtml( '1 < 2 &amp; 3' ) ) ).toBe( '1 < 2 &amp; 3' );
	} );
} );
