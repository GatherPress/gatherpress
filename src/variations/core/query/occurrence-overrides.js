/**
 * External dependencies
 */
import clsx from 'clsx';

/**
 * WordPress dependencies
 */
import { RichText, useBlockProps } from '@wordpress/block-editor';
import { store as coreStore } from '@wordpress/core-data';
import { useSelect } from '@wordpress/data';
// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
import { safeHTML, __unstableStripHTML as stripHTML } from '@wordpress/dom';
import { Fragment } from '@wordpress/element';
import { addFilter } from '@wordpress/hooks';
import { __, _x } from '@wordpress/i18n';
import { decodeEntities } from '@wordpress/html-entities';

/**
 * Internal dependencies
 */
import { getOccurrenceOverride } from '../../../helpers/occurrence-override';
import { ExcerptSettings, FeaturedImageSettings, TermsSettings, TitleSettings } from './occurrence-override-settings';

/**
 * Context that carries a list row's occurrence, with what the occurrence sets for itself in `override`.
 *
 * @since TBD
 * @type {string}
 */
export const OCCURRENCE_CONTEXT = 'gatherpress/occurrence';

/**
 * Core blocks that show an occurrence's own value in a list of each occurrence.
 *
 * @since TBD
 * @type {string[]}
 */
export const OVERRIDDEN_BLOCKS = [
	'core/post-title',
	'core/post-content',
	'core/post-excerpt',
	'core/post-featured-image',
	'core/post-terms',
];

/**
 * Give the core blocks a list row's occurrence, and an edit that shows what the occurrence sets for itself.
 *
 * Wraps the block's edit rather than its place in `editor.BlockEdit`, so the
 * block-support controls still show for a block showing an occurrence's own value.
 *
 * @since TBD
 *
 * @param {Object} settings The block's settings.
 * @param {string} name     The block's name.
 *
 * @return {Object} The settings.
 */
export function addOccurrenceContext( settings, name ) {
	if ( ! OVERRIDDEN_BLOCKS.includes( name ) || settings.usesContext?.includes( OCCURRENCE_CONTEXT ) ) {
		return settings;
	}

	return {
		...settings,
		usesContext: [ ...( settings.usesContext ?? [] ), OCCURRENCE_CONTEXT ],
		...( settings.edit ? { edit: withOccurrenceOverrides( settings.edit ) } : {} ),
	};
}

/**
 * The value a block shows for its row's occurrence, when the occurrence sets its own.
 *
 * @since TBD
 *
 * @param {string} name       The block's name.
 * @param {Object} attributes The block's attributes.
 * @param {Object} context    The block's context.
 *
 * @return {string|number|number[]|null} The occurrence's own value, or null to show the event's.
 */
export function getOverride( name, attributes, context ) {
	// Only a block showing the row's event, not one inside a Venue block showing the venue.
	const override = getOccurrenceOverride( context );

	switch ( override && name ) {
		case 'core/post-title':
			return override.title || null;
		case 'core/post-content':
			return override.content || null;
		case 'core/post-excerpt':
			return override.excerpt || null;
		case 'core/post-featured-image':
			return override.featured_media || null;
		case 'core/post-terms':
			return override.terms?.[ attributes.term ]?.length ? override.terms[ attributes.term ] : null;
		default:
			return null;
	}
}

/**
 * The formats the Post Terms block allows in its prefix and suffix.
 *
 * @since TBD
 * @type {string[]}
 */
const TERMS_FORMATS = [ 'core/bold', 'core/image', 'core/italic', 'core/link', 'core/strikethrough', 'core/text-color' ];

/**
 * The most term IDs one REST request can ask for.
 *
 * @since TBD
 * @type {number}
 */
const TERMS_PER_REQUEST = 100;

/**
 * How the site's language counts an excerpt's length, as the Excerpt block reads it.
 *
 * @since TBD
 *
 * @return {string} `words`, `characters_excluding_spaces` or `characters_including_spaces`.
 */
export function wordCountType() {
	// Core's own setting, which each language's translation of WordPress chooses.
	// eslint-disable-next-line @wordpress/i18n-text-domain
	return _x( 'words', 'Word count type. Do not translate!' );
}

/**
 * Cut an excerpt to a length, without its tags, as the Excerpt block does.
 *
 * @since TBD
 *
 * @param {string} excerpt The excerpt.
 * @param {number} length  The most words, or characters where the site's language counts those.
 * @param {string} type    How to count, from `wordCountType()`.
 *
 * @return {string} The excerpt.
 */
export function trimExcerpt( excerpt, length, type = wordCountType() ) {
	const text = decodeEntities( stripHTML( excerpt ) ).trim();

	if ( 'words' === type ) {
		const words = text.split( /\s+/ );

		return words.length > length ? `${ words.slice( 0, length ).join( ' ' ) }…` : words.join( ' ' );
	}

	const characters = Array.from( text );
	const first = characters.slice( 0, length ).join( '' );
	// Where spaces don't count, as many characters again as the spaces among the first ones.
	const spaces = 'characters_excluding_spaces' === type ? first.length - first.replaceAll( ' ', '' ).length : 0;

	return characters.length > length + spaces ? `${ characters.slice( 0, length + spaces ).join( '' ) }…` : text;
}

/**
 * An occurrence's own title, shown as the Title block shows one, with its markup made safe.
 *
 * @since TBD
 *
 * @param {Object}   props               Component props.
 * @param {Object}   props.attributes    The block's attributes.
 * @param {Function} props.setAttributes Sets the block's attributes.
 * @param {string}   props.value         The title.
 *
 * @return {JSX.Element} The title, with the block's settings.
 */
function OverriddenTitle( { attributes, setAttributes, value } ) {
	const { level = 2, isLink, textAlign } = attributes;
	const TagName = 0 === level ? 'p' : `h${ level }`;
	const blockProps = useBlockProps( { className: clsx( { [ `has-text-align-${ textAlign }` ]: textAlign } ) } );
	const title = { __html: safeHTML( value ) };

	return (
		<>
			<TitleSettings attributes={ attributes } setAttributes={ setAttributes } />
			{ isLink ? (
				<TagName { ...blockProps }>
					<a
						href="#post-title-pseudo-link"
						onClick={ ( event ) => event.preventDefault() }
						dangerouslySetInnerHTML={ title }
					/>
				</TagName>
			) : (
				<TagName { ...blockProps } dangerouslySetInnerHTML={ title } />
			) }
		</>
	);
}

/**
 * An occurrence's own content, rendered as the site shows it, with its markup made safe.
 *
 * @since TBD
 *
 * @param {Object} props       Component props.
 * @param {string} props.value The rendered content.
 *
 * @return {JSX.Element} The content.
 */
function OverriddenContent( { value } ) {
	const blockProps = useBlockProps();

	return <div { ...blockProps } dangerouslySetInnerHTML={ { __html: safeHTML( value ) } } />;
}

/**
 * An occurrence's own excerpt, shown as the Excerpt block shows one.
 *
 * @since TBD
 *
 * @param {Object}   props               Component props.
 * @param {Object}   props.attributes    The block's attributes.
 * @param {Function} props.setAttributes Sets the block's attributes.
 * @param {boolean}  props.isSelected    Whether the block is selected.
 * @param {string}   props.value         The excerpt.
 *
 * @return {JSX.Element} The excerpt, with the block's settings and its editable more link.
 */
function OverriddenExcerpt( { attributes, setAttributes, isSelected, value } ) {
	const { excerptLength = 55, moreText, showMoreOnNewLine = true, textAlign } = attributes;
	const blockProps = useBlockProps( { className: clsx( { [ `has-text-align-${ textAlign }` ]: textAlign } ) } );
	const more =
		isSelected || moreText ? (
			<RichText
				identifier="moreText"
				className="wp-block-post-excerpt__more-link"
				tagName="a"
				aria-label={ __( '“Read more” link text', 'gatherpress' ) }
				placeholder={ __( 'Add "read more" link text', 'gatherpress' ) }
				value={ moreText }
				onChange={ ( text ) => setAttributes( { moreText: text } ) }
				withoutInteractiveFormatting
			/>
		) : null;

	return (
		<div { ...blockProps }>
			<ExcerptSettings attributes={ attributes } setAttributes={ setAttributes } />
			<p className="wp-block-post-excerpt__excerpt">
				{ trimExcerpt( value, excerptLength ) }
				{ more && ! showMoreOnNewLine ? <> { more }</> : null }
			</p>
			{ more && showMoreOnNewLine ? <p className="wp-block-post-excerpt__more-text">{ more }</p> : null }
		</div>
	);
}

/**
 * An occurrence's own featured image, at the block's size, shown as the Featured Image block shows one.
 *
 * @since TBD
 *
 * @param {Object}   props               Component props.
 * @param {Object}   props.attributes    The block's attributes.
 * @param {Function} props.setAttributes Sets the block's attributes.
 * @param {number}   props.value         The image's attachment ID, or -1 when the occurrence removed the image.
 *
 * @return {JSX.Element} The image, with the block's settings.
 */
function OverriddenFeaturedImage( { attributes, setAttributes, value } ) {
	const { aspectRatio, height, width, scale = 'cover', sizeSlug } = attributes;
	const media = useSelect(
		( select ) => ( 0 < value ? select( coreStore ).getMedia( value, { context: 'view' } ) : undefined ),
		[ value ],
	);
	const blockProps = useBlockProps( { style: { width, height, aspectRatio } } );
	const url = media?.media_details?.sizes?.[ sizeSlug ]?.source_url ?? media?.source_url;

	return (
		<figure { ...blockProps }>
			<FeaturedImageSettings attributes={ attributes } setAttributes={ setAttributes } media={ media } />
			{ url ? (
				<img
					src={ url }
					alt={ media.alt_text ?? '' }
					style={ { width: '100%', height: height || aspectRatio ? '100%' : undefined, objectFit: scale } }
				/>
			) : null }
		</figure>
	);
}

/**
 * An occurrence's own terms, shown as the Post Terms block shows them.
 *
 * @since TBD
 *
 * @param {Object}   props               Component props.
 * @param {Object}   props.attributes    The block's attributes.
 * @param {Function} props.setAttributes Sets the block's attributes.
 * @param {boolean}  props.isSelected    Whether the block is selected.
 * @param {number[]} props.value         The term IDs.
 *
 * @return {JSX.Element} The terms, with the block's settings and its editable prefix and suffix.
 */
function OverriddenTerms( { attributes, setAttributes, isSelected, value } ) {
	const { term, separator = ', ', prefix, suffix, textAlign } = attributes;
	// In batches a REST request allows, so an occurrence with many terms shows them all.
	const batches = useSelect(
		( select ) => {
			const requests = [];

			for ( let start = 0; start < value.length; start += TERMS_PER_REQUEST ) {
				const ids = value.slice( start, start + TERMS_PER_REQUEST );

				requests.push(
					select( coreStore ).getEntityRecords( 'taxonomy', term, {
						include: ids,
						per_page: ids.length,
						context: 'view',
					} ),
				);
			}

			return requests;
		},
		[ term, value ],
	);
	const terms = batches.every( Array.isArray ) ? batches.flat() : null;
	const blockProps = useBlockProps( {
		className: clsx( `taxonomy-${ term }`, { [ `has-text-align-${ textAlign }` ]: textAlign } ),
	} );

	return (
		<div { ...blockProps }>
			<TermsSettings attributes={ attributes } setAttributes={ setAttributes } />
			{ isSelected || prefix ? (
				<RichText
					identifier="prefix"
					allowedFormats={ TERMS_FORMATS }
					className="wp-block-post-terms__prefix"
					aria-label={ __( 'Prefix', 'gatherpress' ) }
					placeholder={ __( 'Prefix', 'gatherpress' ) + ' ' }
					value={ prefix }
					onChange={ ( text ) => setAttributes( { prefix: text } ) }
					tagName="span"
				/>
			) : null }
			{ ( terms ?? [] ).map( ( item, index ) => (
				<Fragment key={ item.id }>
					{ 0 < index ? <span className="wp-block-post-terms__separator">{ separator }</span> : null }
					<a href={ item.link } onClick={ ( event ) => event.preventDefault() }>
						{ decodeEntities( item.name ) }
					</a>
				</Fragment>
			) ) }
			{ isSelected || suffix ? (
				<RichText
					identifier="suffix"
					allowedFormats={ TERMS_FORMATS }
					className="wp-block-post-terms__suffix"
					aria-label={ __( 'Suffix', 'gatherpress' ) }
					placeholder={ ' ' + __( 'Suffix', 'gatherpress' ) }
					value={ suffix }
					onChange={ ( text ) => setAttributes( { suffix: text } ) }
					tagName="span"
				/>
			) : null }
		</div>
	);
}

/**
 * The component that shows an occurrence's own value, for each block in `OVERRIDDEN_BLOCKS`.
 *
 * @since TBD
 * @type {Object<string, Function>}
 */
const OVERRIDES = {
	'core/post-title': OverriddenTitle,
	'core/post-content': OverriddenContent,
	'core/post-excerpt': OverriddenExcerpt,
	'core/post-featured-image': OverriddenFeaturedImage,
	'core/post-terms': OverriddenTerms,
};

/**
 * Wrap a block's edit, so it shows an occurrence's own title, content, excerpt, featured image or terms in a list of
 * each occurrence.
 *
 * The blocks read the event, which every row of a repeating event shares, so
 * an occurrence's own values come with its row instead. They aren't edited there: a
 * occurrence is edited on its own page, so a row never shows the event's value
 * where its occurrence has its own. The block's own settings and text, such as a
 * more link or a prefix, stay editable, so any row can change them.
 *
 * @since TBD
 *
 * @param {Function} BlockEdit The block's edit.
 *
 * @return {Function} The edit, showing the row's occurrence where the occurrence has its own value.
 */
export function withOccurrenceOverrides( BlockEdit ) {
	return function OccurrenceOverrideEdit( props ) {
		const value = getOverride( props.name, props.attributes, props.context );

		if ( null === value ) {
			return <BlockEdit { ...props } />;
		}

		const Override = OVERRIDES[ props.name ];

		return (
			<Override
				attributes={ props.attributes }
				setAttributes={ props.setAttributes }
				isSelected={ props.isSelected }
				value={ value }
			/>
		);
	};
}

addFilter( 'blocks.registerBlockType', 'gatherpress/occurrence-overrides-context', addOccurrenceContext );
