/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { fireEvent, render, screen } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import { getBlockType } from '@wordpress/blocks';
import { useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import {
	ExcerptSettings,
	FeaturedImageSettings,
	TermsSettings,
	TitleSettings,
} from '@src/variations/core/query/occurrence-override-settings';

jest.mock( '@wordpress/data', () => ( { useSelect: jest.fn() } ) );

jest.mock( '@wordpress/blocks', () => ( { getBlockType: jest.fn() } ) );

jest.mock( '@wordpress/block-editor', () => ( {
	AlignmentControl: ( { value, onChange } ) => (
		<button type="button" aria-label="Align text" data-value={ value } onClick={ () => onChange( 'center' ) } />
	),
	BlockControls: ( { children, group } ) => <div data-testid={ `controls-${ group }` }>{ children }</div>,
	HeadingLevelDropdown: ( { value, onChange } ) => (
		<button type="button" data-level={ value } onClick={ () => onChange( 4 ) }>
			Heading level
		</button>
	),
	InspectorControls: ( { children, group = 'settings' } ) => <div data-testid={ `inspector-${ group }` }>{ children }</div>,
	store: 'core/block-editor',
} ) );

jest.mock( '@wordpress/components', () => {
	const input = ( { label, value, onChange } ) => (
		<input aria-label={ label } value={ value ?? '' } onChange={ ( event ) => onChange( event.target.value ) } />
	);

	return {
		PanelBody: ( { title, children } ) => <section aria-label={ title }>{ children }</section>,
		RangeControl: ( { label, value, onChange, min, max } ) => (
			<input
				aria-label={ label }
				type="number"
				value={ value }
				min={ min }
				max={ max }
				onChange={ ( event ) => onChange( Number( event.target.value ) ) }
			/>
		),
		SelectControl: ( { label, value, options, onChange } ) => (
			<select aria-label={ label } value={ value } onChange={ ( event ) => onChange( event.target.value ) }>
				{ options.map( ( option ) => (
					<option key={ option.value } value={ option.value }>
						{ option.label }
					</option>
				) ) }
			</select>
		),
		TextControl: input,
		ToggleControl: ( { label, checked, onChange } ) => (
			<input
				aria-label={ label }
				type="checkbox"
				checked={ checked }
				onChange={ ( event ) => onChange( event.target.checked ) }
			/>
		),
		__experimentalUnitControl: input,
	};
} );

describe( 'the settings of a block showing an occurrence’s own value', () => {
	let setAttributes;

	beforeEach( () => {
		setAttributes = jest.fn();
		useSelect.mockImplementation( ( callback ) =>
			callback( () => ( {
				getSettings: () => ( {
					imageSizes: [
						{ name: 'Thumbnail', slug: 'thumbnail' },
						{ name: 'Large', slug: 'large' },
						{ name: 'Full Size', slug: 'full' },
					],
				} ),
			} ) ),
		);
	} );

	it( "keeps the Title block's level and link settings", () => {
		const { rerender } = render( <TitleSettings attributes={ {} } setAttributes={ setAttributes } /> );

		expect( screen.getByRole( 'button', { name: 'Heading level' } ).dataset.level ).toBe( '2' );
		expect( screen.queryByLabelText( 'Open in new tab' ) ).toBeNull();

		fireEvent.click( screen.getByRole( 'button', { name: 'Heading level' } ) );
		fireEvent.click( screen.getByLabelText( 'Make title a link' ) );

		expect( setAttributes ).toHaveBeenCalledWith( { level: 4 } );
		expect( setAttributes ).toHaveBeenCalledWith( { isLink: true } );

		rerender(
			<TitleSettings
				attributes={ { level: 3, isLink: true, linkTarget: '_blank', rel: 'nofollow' } }
				setAttributes={ setAttributes }
			/>,
		);

		expect( screen.getByRole( 'button', { name: 'Heading level' } ).dataset.level ).toBe( '3' );
		expect( screen.getByLabelText( 'Open in new tab' ).checked ).toBe( true );
		expect( screen.getByLabelText( 'Link relation' ).value ).toBe( 'nofollow' );

		fireEvent.click( screen.getByLabelText( 'Open in new tab' ) );
		fireEvent.change( screen.getByLabelText( 'Link relation' ), { target: { value: 'noopener' } } );
		fireEvent.click( screen.getByLabelText( 'Make title a link' ) );

		expect( setAttributes ).toHaveBeenCalledWith( { linkTarget: '_self' } );
		expect( setAttributes ).toHaveBeenCalledWith( { rel: 'noopener' } );
		expect( setAttributes ).toHaveBeenCalledWith( { isLink: false } );

		rerender( <TitleSettings attributes={ { isLink: true } } setAttributes={ setAttributes } /> );
		fireEvent.click( screen.getByLabelText( 'Open in new tab' ) );

		expect( setAttributes ).toHaveBeenCalledWith( { linkTarget: '_blank' } );
	} );

	it( "keeps the Excerpt block's length and more link settings", () => {
		const { rerender } = render( <ExcerptSettings attributes={ {} } setAttributes={ setAttributes } /> );

		expect( screen.getByLabelText( 'Max number of words' ).value ).toBe( '55' );
		expect( screen.getByLabelText( 'Show link on new line' ).checked ).toBe( true );

		fireEvent.change( screen.getByLabelText( 'Max number of words' ), { target: { value: '20' } } );
		fireEvent.click( screen.getByLabelText( 'Show link on new line' ) );

		expect( setAttributes ).toHaveBeenCalledWith( { excerptLength: 20 } );
		expect( setAttributes ).toHaveBeenCalledWith( { showMoreOnNewLine: false } );

		rerender( <ExcerptSettings attributes={ { excerptLength: 30 } } setAttributes={ setAttributes } /> );

		expect( screen.getByLabelText( 'Max number of words' ).value ).toBe( '30' );
	} );

	it( "keeps the Featured Image block's link, size and dimension settings", () => {
		const media = { media_details: { sizes: { thumbnail: { source_url: 't.jpg' }, full: { source_url: 'f.jpg' } } } };
		const { rerender } = render(
			<FeaturedImageSettings attributes={ {} } setAttributes={ setAttributes } media={ media } />,
		);
		const resolution = screen.getByLabelText( 'Resolution' );

		expect( Array.from( resolution.options ).map( ( option ) => option.value ) ).toEqual( [ 'thumbnail', 'full' ] );
		expect( resolution.value ).toBe( 'full' );
		expect( screen.getByLabelText( 'Aspect ratio' ).value ).toBe( 'auto' );
		expect( screen.getByLabelText( 'Scale' ).value ).toBe( 'cover' );

		fireEvent.click( screen.getByLabelText( 'Make image a link' ) );
		fireEvent.change( resolution, { target: { value: 'thumbnail' } } );
		fireEvent.change( screen.getByLabelText( 'Aspect ratio' ), { target: { value: '16/9' } } );
		fireEvent.change( screen.getByLabelText( 'Height' ), { target: { value: '200px' } } );
		fireEvent.change( screen.getByLabelText( 'Width' ), { target: { value: '50%' } } );
		fireEvent.change( screen.getByLabelText( 'Scale' ), { target: { value: 'contain' } } );

		expect( setAttributes.mock.calls.map( ( call ) => call[ 0 ] ) ).toEqual( [
			{ isLink: true },
			{ sizeSlug: 'thumbnail' },
			{ aspectRatio: '16/9' },
			{ height: '200px' },
			{ width: '50%' },
			{ scale: 'contain' },
		] );

		setAttributes.mockClear();
		rerender(
			<FeaturedImageSettings
				attributes={ { aspectRatio: '16/9', height: '200px', width: '50%', isLink: true } }
				setAttributes={ setAttributes }
			/>,
		);

		expect( screen.queryByLabelText( 'Resolution' ) ).toBeNull();
		expect( screen.getByLabelText( 'Open in new tab' ) ).toBeTruthy();

		fireEvent.change( screen.getByLabelText( 'Aspect ratio' ), { target: { value: 'auto' } } );
		fireEvent.change( screen.getByLabelText( 'Height' ), { target: { value: '' } } );
		fireEvent.change( screen.getByLabelText( 'Width' ), { target: { value: '' } } );

		expect( setAttributes.mock.calls.map( ( call ) => call[ 0 ] ) ).toEqual( [
			{ aspectRatio: undefined },
			{ height: undefined },
			{ width: undefined },
		] );

		useSelect.mockImplementation( ( callback ) => callback( () => ( { getSettings: () => ( {} ) } ) ) );
		rerender( <FeaturedImageSettings attributes={ {} } setAttributes={ setAttributes } media={ media } /> );

		expect( screen.queryByLabelText( 'Resolution' ) ).toBeNull();
	} );

	it( "keeps the Post Terms block's separator", () => {
		const { rerender } = render( <TermsSettings attributes={ {} } setAttributes={ setAttributes } /> );

		expect( screen.getByTestId( 'inspector-advanced' ) ).toBeTruthy();
		expect( screen.getByLabelText( 'Separator' ).value ).toBe( ', ' );

		fireEvent.change( screen.getByLabelText( 'Separator' ), { target: { value: ' / ' } } );

		expect( setAttributes ).toHaveBeenCalledWith( { separator: ' / ' } );

		rerender( <TermsSettings attributes={ { separator: ' | ' } } setAttributes={ setAttributes } /> );

		expect( screen.getByLabelText( 'Separator' ).value ).toBe( ' | ' );
	} );

	it.each( [
		[ 'Title', TitleSettings, 'core/post-title' ],
		[ 'Excerpt', ExcerptSettings, 'core/post-excerpt' ],
		[ 'Post Terms', TermsSettings, 'core/post-terms' ],
	] )( "keeps the %s block's text alignment where it is an attribute", ( label, Settings, name ) => {
		getBlockType.mockImplementation( ( type ) => ( type === name ? { attributes: { textAlign: { type: 'string' } } } : null ) );

		const { rerender } = render( <Settings attributes={ { textAlign: 'right' } } setAttributes={ setAttributes } /> );
		const control = screen.getByRole( 'button', { name: 'Align text' } );

		expect( control.dataset.value ).toBe( 'right' );
		expect( control.closest( '[data-testid="controls-block"]' ) ).toBeTruthy();

		fireEvent.click( control );

		expect( setAttributes ).toHaveBeenCalledWith( { textAlign: 'center' } );

		// Where the block support gives it, the support's own control stays instead.
		getBlockType.mockReturnValue( { attributes: {} } );
		rerender( <Settings attributes={ {} } setAttributes={ setAttributes } /> );

		expect( screen.queryByRole( 'button', { name: 'Align text' } ) ).toBeNull();
	} );
} );
