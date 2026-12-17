/**
 * External dependencies
 */
import clsx from 'clsx';

/**
 * WordPress dependencies
 */
import { useBlockProps } from '@wordpress/block-editor';
import { store as coreStore } from '@wordpress/core-data';
import { useSelect } from '@wordpress/data';
// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
import { safeHTML, __unstableStripHTML as stripHTML } from '@wordpress/dom';
import { Fragment } from '@wordpress/element';
import { addFilter } from '@wordpress/hooks';
import { decodeEntities } from '@wordpress/html-entities';

/**
 * Internal dependencies
 */
import { getDateOverride } from '../../../helpers/date-override';

/**
 * Context that carries a list row's date, with what the date sets for itself in `override`.
 *
 * @since TBD
 * @type {string}
 */
export const OCCURRENCE_CONTEXT = 'gatherpress/occurrence';

/**
 * Core blocks that show a date's own value in a list of each date.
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
 * Give the core blocks a list row's date, and an edit that shows what the date sets for itself.
 *
 * Wraps the block's edit rather than its place in `editor.BlockEdit`, so the
 * block-support controls still show for a block showing a date's own value.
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
		...( settings.edit ? { edit: withDateOverrides( settings.edit ) } : {} ),
	};
}

/**
 * The value a block shows for its row's date, when the date sets its own.
 *
 * @since TBD
 *
 * @param {string} name       The block's name.
 * @param {Object} attributes The block's attributes.
 * @param {Object} context    The block's context.
 *
 * @return {string|number|number[]|null} The date's own value, or null to show the event's.
 */
export function getOverride( name, attributes, context ) {
	// Only a block showing the row's event, not one inside a Venue block showing the venue.
	const override = getDateOverride( context );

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
 * The most term IDs one REST request can ask for.
 *
 * @since TBD
 * @type {number}
 */
const TERMS_PER_REQUEST = 100;

/**
 * Cut an excerpt to a number of words, without its tags, as the Excerpt block does.
 *
 * @since TBD
 *
 * @param {string} excerpt The excerpt.
 * @param {number} length  The most words to keep.
 *
 * @return {string} The excerpt.
 */
export function trimExcerpt( excerpt, length ) {
	const words = decodeEntities( stripHTML( excerpt ) ).trim().split( /\s+/ );

	return words.length > length ? `${ words.slice( 0, length ).join( ' ' ) }…` : words.join( ' ' );
}

/**
 * A date's own title, shown as the Title block shows one, with its markup made safe.
 *
 * @since TBD
 *
 * @param {Object} props            Component props.
 * @param {Object} props.attributes The block's attributes.
 * @param {string} props.value      The title.
 *
 * @return {JSX.Element} The title.
 */
function OverriddenTitle( { attributes, value } ) {
	const { level = 2, isLink, textAlign } = attributes;
	const TagName = 0 === level ? 'p' : `h${ level }`;
	const blockProps = useBlockProps( { className: clsx( { [ `has-text-align-${ textAlign }` ]: textAlign } ) } );
	const title = { __html: safeHTML( value ) };

	return isLink ? (
		<TagName { ...blockProps }>
			<a
				href="#post-title-pseudo-link"
				onClick={ ( event ) => event.preventDefault() }
				dangerouslySetInnerHTML={ title }
			/>
		</TagName>
	) : (
		<TagName { ...blockProps } dangerouslySetInnerHTML={ title } />
	);
}

/**
 * A date's own content, rendered as the site shows it, with its markup made safe.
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
 * A date's own excerpt, shown as the Excerpt block shows one.
 *
 * @since TBD
 *
 * @param {Object} props            Component props.
 * @param {Object} props.attributes The block's attributes.
 * @param {string} props.value      The excerpt.
 *
 * @return {JSX.Element} The excerpt.
 */
function OverriddenExcerpt( { attributes, value } ) {
	const { excerptLength = 55, moreText, showMoreOnNewLine = true, textAlign } = attributes;
	const blockProps = useBlockProps( { className: clsx( { [ `has-text-align-${ textAlign }` ]: textAlign } ) } );
	const more = moreText ? (
		<a className="wp-block-post-excerpt__more-link" href="#post-excerpt-pseudo-link" onClick={ ( event ) => event.preventDefault() }>
			{ moreText }
		</a>
	) : null;

	return (
		<div { ...blockProps }>
			<p className="wp-block-post-excerpt__excerpt">
				{ trimExcerpt( value, excerptLength ) }
				{ more && ! showMoreOnNewLine ? <> { more }</> : null }
			</p>
			{ more && showMoreOnNewLine ? <p className="wp-block-post-excerpt__more-text">{ more }</p> : null }
		</div>
	);
}

/**
 * A date's own featured image, at the block's size, shown as the Featured Image block shows one.
 *
 * @since TBD
 *
 * @param {Object} props            Component props.
 * @param {Object} props.attributes The block's attributes.
 * @param {number} props.value      The image's attachment ID.
 *
 * @return {JSX.Element} The image.
 */
function OverriddenFeaturedImage( { attributes, value } ) {
	const { aspectRatio, height, width, scale = 'cover', sizeSlug } = attributes;
	const media = useSelect( ( select ) => select( coreStore ).getMedia( value, { context: 'view' } ), [ value ] );
	const blockProps = useBlockProps( { style: { width, height, aspectRatio } } );
	const url = media?.media_details?.sizes?.[ sizeSlug ]?.source_url ?? media?.source_url;

	return (
		<figure { ...blockProps }>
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
 * A date's own terms, shown as the Post Terms block shows them.
 *
 * @since TBD
 *
 * @param {Object}   props            Component props.
 * @param {Object}   props.attributes The block's attributes.
 * @param {number[]} props.value      The term IDs.
 *
 * @return {JSX.Element} The terms.
 */
function OverriddenTerms( { attributes, value } ) {
	const { term, separator = ', ', prefix, suffix, textAlign } = attributes;
	// In batches a REST request allows, so a date with many terms shows them all.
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
			{ prefix ? <span className="wp-block-post-terms__prefix">{ prefix }</span> : null }
			{ ( terms ?? [] ).map( ( item, index ) => (
				<Fragment key={ item.id }>
					{ 0 < index ? <span className="wp-block-post-terms__separator">{ separator }</span> : null }
					<a href={ item.link } onClick={ ( event ) => event.preventDefault() }>
						{ decodeEntities( item.name ) }
					</a>
				</Fragment>
			) ) }
			{ suffix ? <span className="wp-block-post-terms__suffix">{ suffix }</span> : null }
		</div>
	);
}

/**
 * The component that shows a date's own value, for each block in `OVERRIDDEN_BLOCKS`.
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
 * Wrap a block's edit, so it shows a date's own title, content, excerpt, featured image or terms in a list of each date.
 *
 * The blocks read the event, which every row of a repeating event shares, so
 * a date's own values come with its row instead. They aren't edited there: a
 * date is edited on its own page, so a row never shows the event's value
 * where its date has its own.
 *
 * @since TBD
 *
 * @param {Function} BlockEdit The block's edit.
 *
 * @return {Function} The edit, showing the row's date where the date has its own value.
 */
export function withDateOverrides( BlockEdit ) {
	return function DateOverrideEdit( props ) {
		const value = getOverride( props.name, props.attributes, props.context );

		if ( null === value ) {
			return <BlockEdit { ...props } />;
		}

		const Override = OVERRIDES[ props.name ];

		return <Override attributes={ props.attributes } value={ value } />;
	};
}

addFilter( 'blocks.registerBlockType', 'gatherpress/date-overrides-context', addOccurrenceContext );
