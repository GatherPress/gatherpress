/**
 * WordPress dependencies
 */
import {
	AlignmentControl,
	BlockControls,
	HeadingLevelDropdown,
	InspectorControls,
	store as blockEditorStore,
} from '@wordpress/block-editor';
import {
	PanelBody,
	RangeControl,
	SelectControl,
	TextControl,
	ToggleControl,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalUnitControl as UnitControl,
} from '@wordpress/components';
import { getBlockType } from '@wordpress/blocks';
import { useSelect } from '@wordpress/data';
import { __ } from '@wordpress/i18n';

/**
 * A block's text alignment, where the block keeps it in a `textAlign` attribute.
 *
 * In WordPress 7.0, the Title and Excerpt blocks set it in their own edit,
 * which a row showing an occurrence's own value replaces. Where alignment is a block
 * support instead, as for Post Terms in 7.0 and for all three later, its
 * control stays.
 *
 * @since TBD
 *
 * @param {Object}   props               Component props.
 * @param {string}   props.name          The block's name.
 * @param {Object}   props.attributes    The block's attributes.
 * @param {Function} props.setAttributes Sets the block's attributes.
 *
 * @return {JSX.Element|null} The control, or null where the block support gives it.
 */
function AlignmentSettings( { name, attributes, setAttributes } ) {
	if ( ! getBlockType( name )?.attributes?.textAlign ) {
		return null;
	}

	return (
		<BlockControls group="block">
			<AlignmentControl
				value={ attributes.textAlign }
				onChange={ ( textAlign ) => setAttributes( { textAlign } ) }
			/>
		</BlockControls>
	);
}

/**
 * A link's settings, as the Title and Featured Image blocks have them.
 *
 * @since TBD
 *
 * @param {Object}   props               Component props.
 * @param {string}   props.label         The link toggle's label.
 * @param {Object}   props.attributes    The block's attributes.
 * @param {Function} props.setAttributes Sets the block's attributes.
 *
 * @return {JSX.Element} The settings.
 */
function LinkSettings( { label, attributes, setAttributes } ) {
	const { isLink = false, linkTarget = '_self', rel = '' } = attributes;

	return (
		<>
			<ToggleControl
				__nextHasNoMarginBottom
				label={ label }
				checked={ isLink }
				onChange={ () => setAttributes( { isLink: ! isLink } ) }
			/>
			{ isLink && (
				<>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Open in new tab', 'gatherpress' ) }
						checked={ '_blank' === linkTarget }
						onChange={ ( value ) => setAttributes( { linkTarget: value ? '_blank' : '_self' } ) }
					/>
					<TextControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ __( 'Link relation', 'gatherpress' ) }
						value={ rel }
						onChange={ ( value ) => setAttributes( { rel: value } ) }
					/>
				</>
			) }
		</>
	);
}

/**
 * The Title block's settings, for a row showing an occurrence's own title.
 *
 * @since TBD
 *
 * @param {Object}   props               Component props.
 * @param {Object}   props.attributes    The block's attributes.
 * @param {Function} props.setAttributes Sets the block's attributes.
 *
 * @return {JSX.Element} The settings.
 */
export function TitleSettings( { attributes, setAttributes } ) {
	return (
		<>
			<BlockControls group="block">
				<HeadingLevelDropdown
					value={ attributes.level ?? 2 }
					options={ attributes.levelOptions }
					onChange={ ( level ) => setAttributes( { level } ) }
				/>
			</BlockControls>
			<AlignmentSettings name="core/post-title" attributes={ attributes } setAttributes={ setAttributes } />
			<InspectorControls>
				<PanelBody title={ __( 'Settings', 'gatherpress' ) }>
					<LinkSettings
						label={ __( 'Make title a link', 'gatherpress' ) }
						attributes={ attributes }
						setAttributes={ setAttributes }
					/>
				</PanelBody>
			</InspectorControls>
		</>
	);
}

/**
 * The Excerpt block's settings, for a row showing an occurrence's own excerpt.
 *
 * @since TBD
 *
 * @param {Object}   props               Component props.
 * @param {Object}   props.attributes    The block's attributes.
 * @param {Function} props.setAttributes Sets the block's attributes.
 *
 * @return {JSX.Element} The settings.
 */
export function ExcerptSettings( { attributes, setAttributes } ) {
	const { excerptLength = 55, showMoreOnNewLine = true } = attributes;

	return (
		<>
			<AlignmentSettings name="core/post-excerpt" attributes={ attributes } setAttributes={ setAttributes } />
			<InspectorControls>
				<PanelBody title={ __( 'Settings', 'gatherpress' ) }>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Show link on new line', 'gatherpress' ) }
						checked={ showMoreOnNewLine }
						onChange={ ( value ) => setAttributes( { showMoreOnNewLine: value } ) }
					/>
					<RangeControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ __( 'Max number of words', 'gatherpress' ) }
						value={ excerptLength }
						onChange={ ( value ) => setAttributes( { excerptLength: value } ) }
						min={ 10 }
						max={ 100 }
					/>
				</PanelBody>
			</InspectorControls>
		</>
	);
}

/**
 * The aspect ratios the Featured Image block offers.
 *
 * @since TBD
 *
 * @return {Object[]} The options.
 */
const aspectRatios = () => [
	{ label: __( 'Original', 'gatherpress' ), value: 'auto' },
	{ label: __( 'Square - 1:1', 'gatherpress' ), value: '1' },
	{ label: __( 'Standard - 4:3', 'gatherpress' ), value: '4/3' },
	{ label: __( 'Portrait - 3:4', 'gatherpress' ), value: '3/4' },
	{ label: __( 'Classic - 3:2', 'gatherpress' ), value: '3/2' },
	{ label: __( 'Classic Portrait - 2:3', 'gatherpress' ), value: '2/3' },
	{ label: __( 'Wide - 16:9', 'gatherpress' ), value: '16/9' },
	{ label: __( 'Tall - 9:16', 'gatherpress' ), value: '9/16' },
];

/**
 * The Featured Image block's settings, for a row showing an occurrence's own image.
 *
 * @since TBD
 *
 * @param {Object}   props               Component props.
 * @param {Object}   props.attributes    The block's attributes.
 * @param {Function} props.setAttributes Sets the block's attributes.
 * @param {Object}   props.media         The image, once loaded.
 *
 * @return {JSX.Element} The settings.
 */
export function FeaturedImageSettings( { attributes, setAttributes, media } ) {
	const { aspectRatio = 'auto', height = '', width = '', scale = 'cover', sizeSlug = 'full' } = attributes;
	const imageSizes = useSelect( ( select ) => select( blockEditorStore ).getSettings().imageSizes ?? [], [] );
	// Only the sizes this image has, as the block offers them.
	const sizes = imageSizes
		.filter( ( { slug } ) => media?.media_details?.sizes?.[ slug ]?.source_url )
		.map( ( { name, slug } ) => ( { label: name, value: slug } ) );

	return (
		<InspectorControls>
			<PanelBody title={ __( 'Settings', 'gatherpress' ) }>
				<LinkSettings
					label={ __( 'Make image a link', 'gatherpress' ) }
					attributes={ attributes }
					setAttributes={ setAttributes }
				/>
				{ 0 < sizes.length && (
					<SelectControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ __( 'Resolution', 'gatherpress' ) }
						value={ sizeSlug }
						options={ sizes }
						onChange={ ( value ) => setAttributes( { sizeSlug: value } ) }
					/>
				) }
			</PanelBody>
			<PanelBody title={ __( 'Dimensions', 'gatherpress' ) }>
				<SelectControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Aspect ratio', 'gatherpress' ) }
					value={ aspectRatio }
					options={ aspectRatios() }
					onChange={ ( value ) => setAttributes( { aspectRatio: 'auto' === value ? undefined : value } ) }
				/>
				<UnitControl
					__next40pxDefaultSize
					label={ __( 'Height', 'gatherpress' ) }
					value={ height }
					onChange={ ( value ) => setAttributes( { height: value || undefined } ) }
				/>
				<UnitControl
					__next40pxDefaultSize
					label={ __( 'Width', 'gatherpress' ) }
					value={ width }
					onChange={ ( value ) => setAttributes( { width: value || undefined } ) }
				/>
				<SelectControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Scale', 'gatherpress' ) }
					value={ scale }
					options={ [
						{ label: __( 'Cover', 'gatherpress' ), value: 'cover' },
						{ label: __( 'Contain', 'gatherpress' ), value: 'contain' },
						{ label: __( 'Fill', 'gatherpress' ), value: 'fill' },
					] }
					onChange={ ( value ) => setAttributes( { scale: value } ) }
				/>
			</PanelBody>
		</InspectorControls>
	);
}

/**
 * The Post Terms block's settings, for a row showing an occurrence's own terms.
 *
 * @since TBD
 *
 * @param {Object}   props               Component props.
 * @param {Object}   props.attributes    The block's attributes.
 * @param {Function} props.setAttributes Sets the block's attributes.
 *
 * @return {JSX.Element} The settings.
 */
export function TermsSettings( { attributes, setAttributes } ) {
	return (
		<>
			<AlignmentSettings name="core/post-terms" attributes={ attributes } setAttributes={ setAttributes } />
			<InspectorControls group="advanced">
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					autoComplete="off"
					label={ __( 'Separator', 'gatherpress' ) }
					value={ attributes.separator ?? ', ' }
					onChange={ ( value ) => setAttributes( { separator: value } ) }
					help={ __( 'Enter character(s) used to separate terms.', 'gatherpress' ) }
				/>
			</InspectorControls>
		</>
	);
}
