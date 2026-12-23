/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { fireEvent, render, screen } from '@testing-library/react';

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
	withOccurrenceOverrides,
	wordCountType,
} from '@src/variations/core/query/occurrence-overrides';

jest.mock( '@wordpress/block-editor', () => ( {
	// Shows its value's formatting, and clicking it stands in for editing it.
	RichText: ( { tagName: Tag, identifier, className, value, onChange } ) => (
		<Tag
			className={ className }
			data-identifier={ identifier }
			dangerouslySetInnerHTML={ { __html: value ?? '' } }
			onClick={ () => onChange( `${ identifier } edited` ) }
		/>
	),
	useBlockProps: jest.fn( ( props = {} ) => ( { ...props, 'data-testid': 'block' } ) ),
} ) );

jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );

jest.mock( '@wordpress/data', () => ( { useSelect: jest.fn() } ) );

jest.mock( '@wordpress/hooks', () => ( { addFilter: jest.fn() } ) );

jest.mock( '@src/variations/core/query/occurrence-override-settings', () => {
	// A stand-in for a block's settings, with a button, without text, that changes one.
	const settings = ( name ) =>
		function Settings( { setAttributes } ) {
			return <button type="button" aria-label={ `${ name } settings` } onClick={ () => setAttributes( { changed: name } ) } />;
		};

	return {
		ExcerptSettings: settings( 'excerpt' ),
		FeaturedImageSettings: settings( 'featured image' ),
		TermsSettings: settings( 'terms' ),
		TitleSettings: settings( 'title' ),
	};
} );

/**
 * Block edit props for a row whose occurrence has the given override.
 *
 * @param {string}      name       The block's name.
 * @param {Object|null} override   The occurrence's own values.
 * @param {Object}      attributes The block's attributes.
 * @param {boolean}     isSelected Whether the block is selected.
 *
 * @return {Object} The props.
 */
const props = ( name, override, attributes = {}, isSelected = false ) => ( {
	name,
	attributes,
	isSelected,
	setAttributes: jest.fn(),
	context: { postId: 1, [ OCCURRENCE_CONTEXT ]: { recurrence_id: '20990112T190000', post_id: 1, override } },
} );

/**
 * The edit component the filter wraps.
 *
 * @return {JSX.Element} A marker for the block's own edit.
 */
const BlockEdit = () => <div>series value</div>;

const Edit = withOccurrenceOverrides( BlockEdit );

describe( 'occurrence overrides in the editor list of each occurrence', () => {
	beforeEach( () => {
		useSelect.mockReset();
	} );

	it( "registers one filter, on the blocks' settings", () => {
		expect( addFilter ).toHaveBeenCalledTimes( 1 );
		expect( addFilter ).toHaveBeenCalledWith( 'blocks.registerBlockType', 'gatherpress/occurrence-overrides-context', addOccurrenceContext );
	} );

	it( "wraps the core blocks' own edit, so their block-support controls stay", () => {
		const settings = addOccurrenceContext( { edit: BlockEdit }, 'core/post-title' );
		const Wrapped = settings.edit;
		const { container, rerender } = render( <Wrapped { ...props( 'core/post-title', { title: 'Huddle with Nilo' } ) } /> );

		expect( container.querySelector( 'h2' ).textContent ).toBe( 'Huddle with Nilo' );

		rerender( <Wrapped { ...props( 'core/post-title', null ) } /> );

		expect( container.textContent ).toBe( 'series value' );
		expect( addOccurrenceContext( { edit: BlockEdit }, 'core/paragraph' ).edit ).toBe( BlockEdit );
		expect( addOccurrenceContext( {}, 'core/post-content' ) ).not.toHaveProperty( 'edit' );
	} );

	it( 'gives the core blocks the row occurrence context, once', () => {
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
			content: '<p>Nilo brings cake.</p>',
			excerpt: 'Nilo hosts.',
			featured_media: 42,
			terms: { _gatherpress_venue: [ 7 ], gatherpress_topic: [] },
		};

		expect( getOverride( 'core/post-title', {}, props( '', override ).context ) ).toBe( 'Huddle with Nilo' );
		expect( getOverride( 'core/post-content', {}, props( '', override ).context ) ).toBe( '<p>Nilo brings cake.</p>' );
		expect( getOverride( 'core/post-content', {}, props( '', { title: 'Huddle' } ).context ) ).toBeNull();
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
		expect( wordCountType() ).toBe( 'words' );
		expect( trimExcerpt( 'one two three', 2 ) ).toBe( 'one two…' );
		expect( trimExcerpt( ' one  two ', 5 ) ).toBe( 'one two' );
		expect( trimExcerpt( 'Tom &amp; Nilo', 5 ) ).toBe( 'Tom & Nilo' );
		expect( trimExcerpt( '<strong>One</strong> two three', 2 ) ).toBe( 'One two…' );
	} );

	it( "counts an excerpt's characters where the site's language does", () => {
		const japanese = '今日は公園でピクニックをします。';

		expect( trimExcerpt( japanese, 5, 'characters_including_spaces' ) ).toBe( '今日は公園…' );
		expect( trimExcerpt( japanese, 20, 'characters_including_spaces' ) ).toBe( japanese );
		expect( trimExcerpt( 'ab cd ef', 4, 'characters_excluding_spaces' ) ).toBe( 'ab cd…' );
		expect( trimExcerpt( 'ab cd', 4, 'characters_excluding_spaces' ) ).toBe( 'ab cd' );
		expect( trimExcerpt( 'ab cd ef', 4, 'characters_including_spaces' ) ).toBe( 'ab c…' );
	} );

	it.each( [
		[ 'core/post-title', { title: 'Huddle with Nilo' }, {}, 'title' ],
		[ 'core/post-excerpt', { excerpt: 'Nilo hosts.' }, {}, 'excerpt' ],
		[ 'core/post-featured-image', { featured_media: 42 }, {}, 'featured image' ],
		[ 'core/post-terms', { terms: { _gatherpress_venue: [ 7 ] } }, { term: '_gatherpress_venue' }, 'terms' ],
	] )( "keeps %s's settings on a row showing its occurrence's value", ( name, override, attributes, settings ) => {
		useSelect.mockImplementation( ( callback ) =>
			callback( () => ( { getMedia: () => undefined, getEntityRecords: () => [] } ) ),
		);

		const row = props( name, override, attributes );
		const { container } = render( <Edit { ...row } /> );

		fireEvent.click( screen.getByRole( 'button', { name: `${ settings } settings` } ) );

		expect( row.setAttributes ).toHaveBeenCalledWith( { changed: settings } );
		expect( container.textContent ).not.toContain( 'series value' );
	} );

	it( "shows the event's value when the row's occurrence sets none", () => {
		render( <Edit { ...props( 'core/post-title', { excerpt: 'Nilo hosts.' } ) } /> );

		expect( screen.getByText( 'series value' ) ).toBeTruthy();
	} );

	it.each( [ 'core/post-content', 'core/post-excerpt', 'core/post-featured-image', 'core/post-terms' ] )(
		"shows the event's %s when the occurrence only sets its title",
		( name ) => {
			const { container } = render( <Edit { ...props( name, { title: 'Huddle' } ) } /> );

			expect( container.textContent ).toBe( 'series value' );
		},
	);

	it( "shows an occurrence's own title markup, without anything unsafe", () => {
		const { container } = render(
			<Edit { ...props( 'core/post-title', { title: '<em>Gala</em> night<img src="x" onerror="alert(1)">' } ) } />,
		);

		expect( container.querySelector( 'h2 em' ).textContent ).toBe( 'Gala' );
		expect( container.querySelector( 'h2' ).textContent ).toBe( 'Gala night' );
		expect( container.querySelector( 'img' )?.getAttribute( 'onerror' ) ?? null ).toBeNull();
	} );

	it( "shows an occurrence's own content as the site renders it, without anything unsafe", () => {
		const { container } = render(
			<Edit { ...props( 'core/post-content', { content: '<p>Nilo brings <strong>cake</strong>.</p><img src="x" onerror="alert(1)">' } ) } />,
		);
		const block = screen.getByTestId( 'block' );

		expect( block.tagName ).toBe( 'DIV' );
		expect( block.querySelector( 'p strong' ).textContent ).toBe( 'cake' );
		expect( block.textContent ).toBe( 'Nilo brings cake.' );
		expect( container.querySelector( 'img' )?.getAttribute( 'onerror' ) ?? null ).toBeNull();
		expect( container.textContent ).not.toContain( 'series value' );
	} );

	it( "shows an occurrence's own title, as a heading or a link", () => {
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

	it( "shows an occurrence's own excerpt, with its more link inline or below", () => {
		const { container, rerender } = render(
			<Edit { ...props( 'core/post-excerpt', { excerpt: 'one two three' }, { excerptLength: 2, moreText: 'More', showMoreOnNewLine: false } ) } />,
		);

		expect( container.querySelector( '.wp-block-post-excerpt__excerpt' ).textContent ).toBe( 'one two… More' );

		rerender( <Edit { ...props( 'core/post-excerpt', { excerpt: 'one two' }, { moreText: 'More', textAlign: 'right' } ) } /> );

		expect( container.querySelector( '.has-text-align-right .wp-block-post-excerpt__more-text' ).textContent ).toBe( 'More' );

		rerender( <Edit { ...props( 'core/post-excerpt', { excerpt: 'one two' } ) } /> );

		expect( container.querySelector( '.wp-block-post-excerpt__more-link' ) ).toBeNull();
	} );

	it( "keeps the excerpt's more link editable, with its formatting", () => {
		const excerpt = props( 'core/post-excerpt', { excerpt: 'one two' }, { moreText: '<strong>Read</strong> on' } );
		const { container, rerender } = render( <Edit { ...excerpt } /> );
		const link = container.querySelector( '[data-identifier="moreText"]' );

		expect( link.querySelector( 'strong' ).textContent ).toBe( 'Read' );

		fireEvent.click( link );

		expect( excerpt.setAttributes ).toHaveBeenCalledWith( { moreText: 'moreText edited' } );

		rerender( <Edit { ...props( 'core/post-excerpt', { excerpt: 'one two' }, {}, true ) } /> );

		expect( container.querySelector( '[data-identifier="moreText"]' ) ).toBeTruthy();
	} );

	it( "keeps the terms' prefix and suffix editable, with their formatting", () => {
		useSelect.mockImplementation( ( callback ) => callback( () => ( { getEntityRecords: () => [] } ) ) );

		const terms = props(
			'core/post-terms',
			{ terms: { category: [ 1 ] } },
			{ term: 'category', suffix: ' <strong>only</strong>' },
			true,
		);
		const { container, rerender } = render( <Edit { ...terms } /> );
		const suffix = container.querySelector( '[data-identifier="suffix"]' );

		expect( suffix.querySelector( 'strong' ).textContent ).toBe( 'only' );

		fireEvent.click( container.querySelector( '[data-identifier="prefix"]' ) );
		fireEvent.click( suffix );

		expect( terms.setAttributes ).toHaveBeenCalledWith( { prefix: 'prefix edited' } );
		expect( terms.setAttributes ).toHaveBeenCalledWith( { suffix: 'suffix edited' } );

		rerender( <Edit { ...props( 'core/post-terms', { terms: { category: [ 1 ] } }, { term: 'category' }, true ) } /> );

		expect( container.querySelectorAll( '[data-identifier]' ) ).toHaveLength( 2 );

		rerender( <Edit { ...props( 'core/post-terms', { terms: { category: [ 1 ] } }, { term: 'category' } ) } /> );

		expect( container.querySelector( '[data-identifier]' ) ).toBeNull();
	} );

	it( 'shows no image on a row whose occurrence removed it', () => {
		const getMedia = jest.fn();

		useSelect.mockImplementation( ( callback ) => callback( () => ( { getMedia } ) ) );

		const { container } = render( <Edit { ...props( 'core/post-featured-image', { featured_media: -1 } ) } /> );

		expect( getMedia ).not.toHaveBeenCalled();
		expect( container.querySelector( 'figure' ) ).not.toBeNull();
		expect( container.querySelector( 'img' ) ).toBeNull();
		expect( container.textContent ).not.toContain( 'series value' );
	} );

	it( "shows an occurrence's own featured image once it loads", () => {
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

		rerender( <Edit { ...props( 'core/post-featured-image', { featured_media: 43 }, { height: '200px' } ) } /> );

		expect( container.querySelector( 'figure' ).style.height ).toBe( '200px' );
		expect( container.querySelector( 'figure img' ).style.height ).toBe( '100%' );

		useSelect.mockImplementation( ( callback ) =>
			callback( () => ( {
				getMedia: () => ( {
					source_url: 'full.jpg',
					media_details: { sizes: { thumbnail: { source_url: 'thumbnail.jpg' } } },
				} ),
			} ) ),
		);
		rerender( <Edit { ...props( 'core/post-featured-image', { featured_media: 45 }, { sizeSlug: 'thumbnail' } ) } /> );

		expect( container.querySelector( 'figure img' ).getAttribute( 'src' ) ).toBe( 'thumbnail.jpg' );

		rerender( <Edit { ...props( 'core/post-featured-image', { featured_media: 45 }, { sizeSlug: 'large' } ) } /> );

		expect( container.querySelector( 'figure img' ).getAttribute( 'src' ) ).toBe( 'full.jpg' );

		useSelect.mockImplementation( ( callback ) => callback( () => ( { getMedia: () => undefined } ) ) );
		rerender( <Edit { ...props( 'core/post-featured-image', { featured_media: 44 } ) } /> );

		expect( container.querySelector( 'figure' ) ).toBeTruthy();
		expect( container.querySelector( 'figure img' ) ).toBeNull();
	} );

	it( "shows an occurrence's own terms with the block's prefix, separator and suffix", () => {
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

	it( 'asks for many terms in batches the REST API allows', () => {
		const ids = Array.from( { length: 101 }, ( _, index ) => index + 1 );
		const getEntityRecords = jest.fn( ( kind, name, query ) =>
			query.include.map( ( id ) => ( { id, name: `Topic ${ id }`, link: '#' } ) ),
		);

		useSelect.mockImplementation( ( callback ) => callback( () => ( { getEntityRecords } ) ) );

		const { container } = render(
			<Edit { ...props( 'core/post-terms', { terms: { gatherpress_topic: ids } }, { term: 'gatherpress_topic' } ) } />,
		);

		expect( getEntityRecords.mock.calls.map( ( call ) => call[ 2 ].per_page ) ).toEqual( [ 100, 1 ] );
		expect( container.querySelectorAll( 'a' ) ).toHaveLength( 101 );
	} );
} );
