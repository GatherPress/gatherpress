/**
 * External dependencies
 */
import { afterEach, beforeEach, describe, expect, it, jest } from '@jest/globals';
import { act, fireEvent, render, screen } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import { useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import Edit from '@src/blocks/form-field/edit';

// Text an organizer types in the block, and one input per color.
jest.mock( '@wordpress/block-editor', () => ( {
	InspectorControls: ( { children } ) => <aside>{ children }</aside>,
	FontSizePicker: ( { value, onChange } ) => (
		<input aria-label="Font Size" value={ value ?? '' } onChange={ ( event ) => onChange( event.target.value ) } />
	),
	PanelColorSettings: ( { colorSettings } ) =>
		colorSettings.map( ( { label, value, onChange } ) => (
			<input
				key={ label }
				data-testid="color"
				aria-label={ label }
				value={ value ?? '' }
				onChange={ ( event ) => onChange( event.target.value ) }
			/>
		) ),
	RichText: ( { tagName: Tag, className = '', value, placeholder, style, onChange, onBlur, onKeyDown } ) => (
		<Tag
			className={ `rich-text ${ className }` }
			data-placeholder={ placeholder }
			style={ style }
			tabIndex={ 0 }
			onInput={ ( event ) => onChange( event.target.textContent ) }
			onBlur={ onBlur }
			onKeyDown={ onKeyDown }
		>
			{ value }
		</Tag>
	),
	useBlockProps: () => ( { className: 'block' } ),
} ) );

let saved;

/**
 * A Form Field that keeps its attributes, as the editor does.
 *
 * @param {Object}  props            Component props.
 * @param {Object}  props.initial    The first attributes.
 * @param {boolean} props.isSelected Whether the block is selected.
 *
 * @return {JSX.Element} The field.
 */
function Field( { initial, isSelected } ) {
	const [ attributes, setAttributes ] = useState( {
		fieldName: '',
		fieldValue: '',
		label: '',
		required: false,
		requiredText: '',
		autocomplete: '',
		helpText: '',
		placeholder: '',
		...initial,
	} );

	saved = attributes;

	return (
		<Edit
			attributes={ attributes }
			setAttributes={ ( update ) => setAttributes( ( current ) => ( { ...current, ...update } ) ) }
			isSelected={ isSelected }
		/>
	);
}

const renderField = ( initial, isSelected = true ) => render( <Field initial={ initial } isSelected={ isSelected } /> ).container;
const text = ( placeholder ) => document.querySelector( `[data-placeholder="${ placeholder }"]` );
const type = ( element, textContent ) => fireEvent.input( element, { target: { textContent } } );
const change = ( label, value, index = 0 ) =>
	fireEvent.change( screen.getAllByLabelText( label )[ index ], { target: { value } } );
const slide = ( label, value, index ) =>
	fireEvent.change( screen.getAllByRole( 'slider', { name: label } )[ index ], { target: { value } } );

describe.each( [
	[ 'text', 'Add label…', 'input[type="text"]' ],
	[ 'number', 'Add label…', 'input[type="number"]' ],
	[ 'textarea', 'Add label…', 'textarea' ],
	[ 'checkbox', 'Add checkbox label…', 'input[type="checkbox"]' ],
	[ 'radio', 'Radio group title…', 'input[type="radio"]' ],
	[ 'select', 'Add label…', '.gatherpress-select-options' ],
] )( 'a %s field in the editor', ( fieldType, labelPlaceholder, control ) => {
	it( 'names itself after its label, once', () => {
		const container = renderField( { fieldType } );

		expect( container.querySelector( `.gatherpress-form-field--${ fieldType } ${ control }` ) ).not.toBeNull();

		// Nothing to make a name from.
		fireEvent.blur( text( labelPlaceholder ) );
		type( text( labelPlaceholder ), '!!!' );
		fireEvent.blur( text( labelPlaceholder ) );
		expect( saved.fieldName ).toBe( '' );

		type( text( labelPlaceholder ), 'Your  T-shirt size?' );
		fireEvent.blur( text( labelPlaceholder ) );
		expect( saved ).toMatchObject( { label: 'Your  T-shirt size?', fieldName: 'your_tshirt_size' } );

		type( text( labelPlaceholder ), 'Size' );
		fireEvent.blur( text( labelPlaceholder ) );
		expect( saved ).toMatchObject( { label: 'Size', fieldName: 'your_tshirt_size' } );
	} );

	it( 'shows a required text and a help text when it has them', () => {
		const container = renderField( { fieldType } );

		expect( text( '(required)' ) ).toBeNull();
		expect( container.querySelector( '.gatherpress-help-text' ) ).toBeNull();

		fireEvent.click( screen.getByLabelText( 'Required' ) );
		type( text( '(required)' ), 'needed' );
		change( 'Help Text', 'Pick with care.' );

		expect( saved ).toMatchObject( { required: true, requiredText: 'needed', helpText: 'Pick with care.' } );
		expect( container.querySelector( '.gatherpress-help-text' ).textContent ).toBe( 'Pick with care.' );
		expect( text( '(required)' ).style.color ).toBe( '' );

		change( 'Required Text', 'rgb(1, 2, 3)' );
		expect( text( '(required)' ).style.color ).toBe( 'rgb(1, 2, 3)' );
	} );

	it( 'saves the styles of its label', () => {
		renderField( { fieldType } );

		change( 'Font Size', '20px' );
		change( 'Line Height', '2' );
		change( 'Label Text', 'red' );

		expect( saved ).toMatchObject( { labelFontSize: '20px', labelLineHeight: 2, labelTextColor: 'red' } );
	} );
} );

describe( 'a hidden field in the editor', () => {
	it( 'shows only its name and value, and has no settings for viewers', () => {
		const container = renderField( { fieldType: 'hidden' } );

		expect( container.querySelector( '.block' ).textContent ).toBe( 'Hidden Field' );
		[ 'Help Text', 'Required', 'Autocomplete', 'Placeholder' ].forEach( ( label ) => {
			expect( screen.queryByLabelText( label ) ).toBeNull();
		} );
		expect( screen.queryByTestId( 'color' ) ).toBeNull();

		change( 'Field Name', 'source' );
		change( 'Value', 'newsletter' );

		expect( container.querySelector( '.block' ).textContent ).toBe( 'Hidden Field: sourceValue: newsletter' );
	} );
} );

describe( 'the settings of a form field', () => {
	it.each( [
		[ 'email', 'email' ],
		[ 'url', 'url' ],
		[ 'tel', 'tel' ],
		[ 'number', '' ],
	] )( 'start over when its type changes to %s', ( fieldType, autocomplete ) => {
		renderField( { fieldType: 'text', fieldValue: 'Sam', prefillCurrentUser: true, autocomplete: 'name' } );
		change( 'Field Type', fieldType );

		expect( saved ).toMatchObject( { fieldType, fieldValue: '', prefillCurrentUser: false, autocomplete } );
	} );

	it( 'keep only what HTML allows in a name, an ID and autocomplete', () => {
		renderField( { fieldType: 'text', inputId: '', autocomplete: '' } );

		change( 'Field Name', 'my field[1]-a_b' );
		change( 'Input ID', ' my id ' );
		change( 'Autocomplete', 'Section-a email!' );

		expect( saved ).toMatchObject( { fieldName: 'myfield1-a_b', inputId: 'myid', autocomplete: 'ection-a email' } );
	} );

	it( 'fill in a logged-in user\'s name or email', () => {
		renderField( { fieldType: 'text', prefillCurrentUser: false } );

		fireEvent.click( screen.getByLabelText( 'Prefill with user name' ) );
		expect( saved.prefillCurrentUser ).toBe( true );

		change( 'Field Type', 'email' );
		expect( screen.getByLabelText( 'Prefill with user email' ).checked ).toBe( false );

		change( 'Field Type', 'url' );
		expect( screen.queryByLabelText( /^Prefill/ ) ).toBeNull();
	} );

	it.each( [
		[ 'text', 'Length', 'input', [ 'min', 'max' ] ],
		[ 'number', 'Value', 'input', [ 'min', 'max' ] ],
		[ 'textarea', 'Length', 'textarea', [ 'minlength', 'maxlength' ] ],
	] )( 'limit a %s field by its %s', ( fieldType, unit, control, limits ) => {
		const container = renderField( { fieldType, minValue: undefined, maxValue: undefined } );
		const limitsOf = () => limits.map( ( limit ) => container.querySelector( `.block ${ control }` ).getAttribute( limit ) );

		expect( limitsOf() ).toEqual( [ null, null ] );

		change( 'Placeholder', 'Type here' );
		change( `Minimum ${ unit }`, '2' );
		change( `Maximum ${ unit }`, '9' );

		expect( saved ).toMatchObject( { placeholder: 'Type here', minValue: 2, maxValue: 9 } );
		expect( limitsOf() ).toEqual( [ '2', '9' ] );

		change( `Minimum ${ unit }`, '' );
		change( `Maximum ${ unit }`, '' );

		expect( saved ).toMatchObject( { minValue: undefined, maxValue: undefined } );
	} );

	it( 'style the input', () => {
		renderField( { fieldType: 'text', inlineLayout: false, fieldWidth: 100 } );

		fireEvent.click( screen.getByLabelText( 'Inline Layout' ) );
		change( 'Field Width (%)', '50' );
		change( 'Font Size', '18px', 1 );
		slide( 'Line Height', '1.5', 1 );
		change( 'Padding (px)', '8' );
		change( 'Border Width (px)', '2' );
		change( 'Border Radius (px)', '4' );
		change( 'Field Text', 'blue' );
		change( 'Field Background', 'white' );
		change( 'Border', 'black' );

		expect( saved ).toMatchObject( {
			inlineLayout: true,
			fieldWidth: 50,
			inputFontSize: '18px',
			inputLineHeight: 1.5,
			inputPadding: 8,
			inputBorderWidth: 2,
			inputBorderRadius: 4,
			fieldTextColor: 'blue',
			fieldBackgroundColor: 'white',
			borderColor: 'black',
		} );
	} );

	it( 'set the rows of a textarea, which has no inline layout', () => {
		const container = renderField( { fieldType: 'textarea', textareaRows: 4 } );

		expect( screen.queryByLabelText( 'Inline Layout' ) ).toBeNull();
		change( 'Rows', '7' );
		expect( container.querySelector( '.block textarea' ).rows ).toBe( 7 );
	} );

	it( 'style the options of a radio field', () => {
		renderField( { fieldType: 'radio' } );

		change( 'Font Size', '14px', 1 );
		slide( 'Line Height', '1.2', 1 );
		change( 'Option Text', 'green' );

		expect( saved ).toMatchObject( { optionFontSize: '14px', optionLineHeight: 1.2, optionTextColor: 'green' } );
	} );
} );

describe.each( [
	[ 'radio', '.gatherpress-radio-option' ],
	[ 'select', '.gatherpress-select-option' ],
] )( 'the options of a %s field', ( fieldType, optionClass ) => {
	const labels = () => Array.from( document.querySelectorAll( `${ optionClass } .rich-text` ) );
	const options = ( ...names ) =>
		names.map( ( name, index ) => ( { label: name, value: name.toLowerCase(), id: `option-${ index }` } ) );
	const savedLabels = () => saved.radioOptions.map( ( { label } ) => label );
	const press = ( index, key ) => {
		const isLeftToTheField = fireEvent.keyDown( labels()[ index ], { key } );

		act( () => jest.advanceTimersByTime( 50 ) );

		return isLeftToTheField;
	};

	beforeEach( () => {
		jest.useFakeTimers();
	} );

	afterEach( () => {
		jest.useRealTimers();
	} );

	it( 'name the field after the first one when nothing else has', () => {
		renderField( { fieldType } );

		type( labels()[ 0 ], '?' );
		expect( saved.fieldName ).toBe( '' );
		type( labels()[ 0 ], 'Small size' );
		expect( saved.radioOptions[ 0 ] ).toMatchObject( { label: 'Small size', value: 'small-size' } );
		expect( saved.fieldName ).toBe( 'small_size' );
	} );

	it( 'are added after the current one with Enter', () => {
		renderField( { fieldType, radioOptions: options( 'One', 'Two' ) } );

		expect( press( 0, 'Enter' ) ).toBe( false );
		expect( savedLabels() ).toEqual( [ 'One', '', 'Two' ] );
		expect( document.activeElement ).toBe( labels()[ 1 ] );
	} );

	it( 'are removed with Backspace or Delete, once empty', () => {
		renderField( { fieldType, fieldValue: '', radioOptions: options( 'One', '', '' ) } );

		// The key still edits the text.
		expect( press( 0, 'Backspace' ) ).toBe( true );
		expect( press( 1, 'a' ) ).toBe( true );
		expect( savedLabels() ).toHaveLength( 3 );

		expect( press( 2, 'Backspace' ) ).toBe( false );
		expect( press( 1, 'Delete' ) ).toBe( false );
		expect( savedLabels() ).toEqual( [ 'One' ] );

		// The caret goes to the end of the option before it.
		expect( document.activeElement ).toBe( labels()[ 0 ] );
		expect( window.getSelection().anchorNode ).toBe( labels()[ 0 ] );
		expect( window.getSelection().anchorOffset ).toBe( 1 );

		// The last one stays.
		type( labels()[ 0 ], '' );
		expect( press( 0, 'Backspace' ) ).toBe( true );
		expect( savedLabels() ).toEqual( [ '' ] );
	} );

	it( 'keep the default when another option is removed', () => {
		renderField( { fieldType, fieldValue: 'one', radioOptions: options( 'One', '' ) } );
		press( 1, 'Backspace' );

		expect( saved.fieldValue ).toBe( 'one' );
	} );

	it( 'lose the focus quietly when the block goes away first', () => {
		const { unmount } = render( <Field initial={ { fieldType, radioOptions: options( 'One', '' ) } } isSelected /> );
		const list = labels()[ 0 ].closest( optionClass ).parentElement;

		fireEvent.keyDown( labels()[ 1 ], { key: 'Backspace' } );
		unmount();
		list.replaceChildren();

		expect( () => jest.advanceTimersByTime( 50 ) ).not.toThrow();
	} );

	it( 'take the focus even where the browser has no selection to move', () => {
		renderField( { fieldType, radioOptions: options( 'One', '' ) } );
		const getSelection = jest.spyOn( window, 'getSelection' ).mockReturnValue( null );

		press( 1, 'Backspace' );
		getSelection.mockRestore();

		expect( document.activeElement ).toBe( labels()[ 0 ] );
	} );

	it( 'can be changed in the sidebar', () => {
		renderField( { fieldType, radioOptions: options( 'One' ) } );

		// The only option can't be removed.
		expect( screen.queryByLabelText( 'Remove option' ) ).toBeNull();

		fireEvent.click( screen.getByText( 'Add Option' ) );
		change( 'Option 2', 'Two' );
		expect( saved.radioOptions[ 1 ] ).toMatchObject( { label: 'Two', value: 'two' } );

		const isDefault = ( index ) => screen.getAllByLabelText( 'Default Selected' )[ index ];

		fireEvent.click( isDefault( 0 ) );
		expect( saved.fieldValue ).toBe( 'one' );
		fireEvent.click( isDefault( 0 ) );
		expect( saved.fieldValue ).toBe( '' );

		// Removing another option keeps the default; removing the default clears it.
		fireEvent.click( isDefault( 1 ) );
		fireEvent.click( screen.getAllByLabelText( 'Remove option' )[ 0 ] );
		expect( saved ).toMatchObject( { fieldValue: 'two', radioOptions: [ { label: 'Two' } ] } );

		fireEvent.click( screen.getByText( 'Add Option' ) );
		fireEvent.click( screen.getAllByLabelText( 'Remove option' )[ 0 ] );
		expect( saved ).toMatchObject( { fieldValue: '', radioOptions: [ { label: '' } ] } );
	} );
} );

describe( 'a select that is not being edited', () => {
	const closed = ( attributes ) =>
		renderField( { fieldType: 'select', ...attributes }, false ).querySelector( '.block select' );
	const radioOptions = [ { label: 'One', value: 'one', id: 'a' }, { label: 'Two', value: 'two', id: 'b' } ];

	it( 'is closed, and shows what a viewer sees first', () => {
		expect( closed( { radioOptions } ).value ).toBe( 'one' );
		expect( closed( { radioOptions, fieldValue: 'two' } ).value ).toBe( 'two' );
		expect( closed( { radioOptions: [] } ).options ).toHaveLength( 0 );
	} );

	it( 'asks for a choice when it is required and has no default', () => {
		const select = closed( { radioOptions, required: true } );

		expect( select.value ).toBe( '' );
		expect( select.options[ 0 ].textContent ).toBe( 'Select an option' );
	} );
} );
