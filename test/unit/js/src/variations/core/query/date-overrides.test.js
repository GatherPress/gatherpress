/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { render, screen } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import { useSelect } from '@wordpress/data';
import { addFilter } from '@wordpress/hooks';

/**
 * Internal dependencies
 */
import {
	OCCURRENCE_CONTEXT,
	addOccurrenceContext,
	getOverride,
	trimExcerpt,
	withDateOverrides,
} from '@src/variations/core/query/date-overrides';

jest.mock( '@wordpress/block-editor', () => ( {
	useBlockProps: jest.fn( ( props = {} ) => ( { ...props, 'data-testid': 'block' } ) ),
} ) );

jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );

jest.mock( '@wordpress/data', () => ( { useSelect: jest.fn() } ) );

jest.mock( '@wordpress/hooks', () => ( { addFilter: jest.fn() } ) );

/**
 * Block edit props for a row whose date has the given override.
 *
 * @param {string}      name       The block's name.
 * @param {Object|null} override   The date's own values.
 * @param {Object}      attributes The block's attributes.
 *
 * @return {Object} The props.
 */
const props = ( name, override, attributes = {} ) => ( {
	name,
	attributes,
	context: { postId: 1, [ OCCURRENCE_CONTEXT ]: { recurrence_id: '20990112T190000', post_id: 1, override } },
} );

/**
 * The edit component the filter wraps.
 *
 * @return {JSX.Element} A marker for the block's own edit.
 */
const BlockEdit = () => <div>series value</div>;

const Edit = withDateOverrides( BlockEdit );

describe( 'date overrides in the editor list of each date', () => {
	beforeEach( () => {
		useSelect.mockReset();
	} );

	it( 'registers both filters', () => {
		expect( addFilter ).toHaveBeenCalledWith( 'blocks.registerBlockType', 'gatherpress/date-overrides-context', addOccurrenceContext );
		expect( addFilter ).toHaveBeenCalledWith( 'editor.BlockEdit', 'gatherpress/date-overrides', withDateOverrides );
	} );

	it( 'gives the core blocks the row date context, once', () => {
		expect( addOccurrenceContext( { usesContext: [ 'postId' ] }, 'core/post-title' ).usesContext ).toEqual( [
			'postId',
			OCCURRENCE_CONTEXT,
		] );
		expect( addOccurrenceContext( {}, 'core/post-terms' ).usesContext ).toEqual( [ OCCURRENCE_CONTEXT ] );

		const settings = { usesContext: [ OCCURRENCE_CONTEXT ] };

		expect( addOccurrenceContext( settings, 'core/post-excerpt' ) ).toBe( settings );
		expect( addOccurrenceContext( { usesContext: [] }, 'core/paragraph' ).usesContext ).toEqual( [] );
	} );

	it( "finds a block's value in its row's override", () => {
		const override = {
			title: 'Huddle with Nilo',
			excerpt: 'Nilo hosts.',
			featured_media: 42,
			terms: { _gatherpress_venue: [ 7 ], gatherpress_topic: [] },
		};

		expect( getOverride( 'core/post-title', {}, props( '', override ).context ) ).toBe( 'Huddle with Nilo' );
		expect( getOverride( 'core/post-excerpt', {}, props( '', override ).context ) ).toBe( 'Nilo hosts.' );
		expect( getOverride( 'core/post-featured-image', {}, props( '', override ).context ) ).toBe( 42 );
		expect( getOverride( 'core/post-terms', { term: '_gatherpress_venue' }, props( '', override ).context ) ).toEqual( [ 7 ] );
		expect( getOverride( 'core/post-terms', { term: 'gatherpress_topic' }, props( '', override ).context ) ).toBeNull();
		expect( getOverride( 'core/post-terms', { term: 'category' }, props( '', override ).context ) ).toBeNull();
		expect( getOverride( 'core/paragraph', {}, props( '', override ).context ) ).toBeNull();
		expect( getOverride( 'core/post-title', {}, props( '', {} ).context ) ).toBeNull();
		expect( getOverride( 'core/post-title', {}, props( '', null ).context ) ).toBeNull();
		expect( getOverride( 'core/post-title', {}, undefined ) ).toBeNull();
	} );

	it( "leaves a block showing another post, such as the venue in a Venue block, to that post's value", () => {
		const context = { ...props( '', { title: 'Huddle with Nilo' } ).context, postId: 9 };

		expect( getOverride( 'core/post-title', {}, context ) ).toBeNull();
	} );

	it( 'cuts an excerpt to its length', () => {
		expect( trimExcerpt( 'one two three', 2 ) ).toBe( 'one two…' );
		expect( trimExcerpt( ' one  two ', 5 ) ).toBe( 'one two' );
		expect( trimExcerpt( 'Tom &amp; Nilo', 5 ) ).toBe( 'Tom & Nilo' );
	} );

	it( "shows the event's value when the row's date sets none", () => {
		render( <Edit { ...props( 'core/post-title', { excerpt: 'Nilo hosts.' } ) } /> );

		expect( screen.getByText( 'series value' ) ).toBeTruthy();
	} );

	it( "shows a date's own title, as a heading or a link", () => {
		const { container, rerender } = render(
			<Edit { ...props( 'core/post-title', { title: 'Tom &amp; Nilo' }, { level: 3, textAlign: 'center' } ) } />,
		);

		expect( container.querySelector( 'h3.has-text-align-center' ).textContent ).toBe( 'Tom & Nilo' );

		rerender( <Edit { ...props( 'core/post-title', { title: 'Huddle' }, { level: 0, isLink: true } ) } /> );

		const link = container.querySelector( 'p a' );

		expect( link.textContent ).toBe( 'Huddle' );
		expect( link.dispatchEvent( new MouseEvent( 'click', { bubbles: true, cancelable: true } ) ) ).toBe( false );

		rerender( <Edit { ...props( 'core/post-title', { title: 'Huddle' } ) } /> );

		expect( container.querySelector( 'h2' ).textContent ).toBe( 'Huddle' );
	} );

	it( "shows a date's own excerpt, with its more link inline or below", () => {
		const { container, rerender } = render(
			<Edit { ...props( 'core/post-excerpt', { excerpt: 'one two three' }, { excerptLength: 2, moreText: 'More', showMoreOnNewLine: false } ) } />,
		);

		expect( container.querySelector( '.wp-block-post-excerpt__excerpt' ).textContent ).toBe( 'one two… More' );
		expect(
			container
				.querySelector( '.wp-block-post-excerpt__more-link' )
				.dispatchEvent( new MouseEvent( 'click', { bubbles: true, cancelable: true } ) ),
		).toBe( false );

		rerender( <Edit { ...props( 'core/post-excerpt', { excerpt: 'one two' }, { moreText: 'More', textAlign: 'right' } ) } /> );

		expect( container.querySelector( '.has-text-align-right .wp-block-post-excerpt__more-text' ).textContent ).toBe( 'More' );

		rerender( <Edit { ...props( 'core/post-excerpt', { excerpt: 'one two' } ) } /> );

		expect( container.querySelector( '.wp-block-post-excerpt__more-link' ) ).toBeNull();
	} );

	it( "shows a date's own featured image once it loads", () => {
		const getMedia = jest.fn( () => ( { source_url: 'https://example.org/park.jpg', alt_text: 'The park' } ) );

		useSelect.mockImplementation( ( callback ) => callback( () => ( { getMedia } ) ) );

		const { container, rerender } = render(
			<Edit { ...props( 'core/post-featured-image', { featured_media: 42 }, { aspectRatio: '16/9', scale: 'contain' } ) } />,
		);
		const image = container.querySelector( 'figure img' );

		expect( getMedia ).toHaveBeenCalledWith( 42, { context: 'view' } );
		expect( image.getAttribute( 'src' ) ).toBe( 'https://example.org/park.jpg' );
		expect( image.getAttribute( 'alt' ) ).toBe( 'The park' );
		expect( image.style.objectFit ).toBe( 'contain' );
		expect( image.style.height ).toBe( '100%' );

		useSelect.mockImplementation( ( callback ) => callback( () => ( { getMedia: () => ( { source_url: 'x.jpg' } ) } ) ) );
		rerender( <Edit { ...props( 'core/post-featured-image', { featured_media: 43 } ) } /> );

		expect( container.querySelector( 'figure img' ).getAttribute( 'alt' ) ).toBe( '' );
		expect( container.querySelector( 'figure img' ).style.height ).toBe( '' );

		useSelect.mockImplementation( ( callback ) => callback( () => ( { getMedia: () => undefined } ) ) );
		rerender( <Edit { ...props( 'core/post-featured-image', { featured_media: 44 } ) } /> );

		expect( container.querySelector( 'figure' ) ).toBeTruthy();
		expect( container.querySelector( 'figure img' ) ).toBeNull();
	} );

	it( "shows a date's own terms with the block's prefix, separator and suffix", () => {
		const getEntityRecords = jest.fn( () => [
			{ id: 7, name: 'Park', link: 'https://example.org/park/' },
			{ id: 8, name: 'Hall &amp; Annex', link: 'https://example.org/hall/' },
		] );

		useSelect.mockImplementation( ( callback ) => callback( () => ( { getEntityRecords } ) ) );

		const { container, rerender } = render(
			<Edit
				{ ...props(
					'core/post-terms',
					{ terms: { _gatherpress_venue: [ 7, 8 ] } },
					{ term: '_gatherpress_venue', separator: ' / ', prefix: 'At ', suffix: '.', textAlign: 'left' },
				) }
			/>,
		);
		const block = container.querySelector( '.taxonomy-_gatherpress_venue.has-text-align-left' );

		expect( getEntityRecords ).toHaveBeenCalledWith( 'taxonomy', '_gatherpress_venue', {
			include: [ 7, 8 ],
			per_page: 2,
			context: 'view',
		} );
		expect( block.textContent ).toBe( 'At Park / Hall & Annex.' );
		expect(
			block.querySelector( 'a' ).dispatchEvent( new MouseEvent( 'click', { bubbles: true, cancelable: true } ) ),
		).toBe( false );

		useSelect.mockImplementation( ( callback ) => callback( () => ( { getEntityRecords: () => null } ) ) );
		rerender( <Edit { ...props( 'core/post-terms', { terms: { category: [ 1 ] } }, { term: 'category' } ) } /> );

		expect( container.querySelector( '.taxonomy-category' ).textContent ).toBe( '' );
	} );
} );
