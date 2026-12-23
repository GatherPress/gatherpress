/**
 * WordPress dependencies
 */
import { registerBlockVariation } from '@wordpress/blocks';
import { Path, SVG } from '@wordpress/components';
import { createHigherOrderComponent } from '@wordpress/compose';
import { addFilter } from '@wordpress/hooks';
import { __ } from '@wordpress/i18n';

/**
 * External dependencies
 */
import clsx from 'clsx';

/**
 * Internal dependencies
 */
import { isScrollableLayout, SCROLLABLE_KEY, SCROLLABLE_LAYOUT } from '../../../helpers/scrollable';

/**
 * Two blocks between arrows. Unlike the other variations' icons, or the switch between them becomes a menu.
 *
 * @since TBD
 *
 * @type {JSX.Element}
 */
const icon = (
	<SVG xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24">
		<Path d="M7 7.5h4.25v9H7zM12.75 7.5H17v9h-4.25zM4.8 9.2 2 12l2.8 2.8.9-.9L3.8 12l1.9-1.9zM19.2 9.2l-.9.9 1.9 1.9-1.9 1.9.9.9L22 12z" />
	</SVG>
);

/**
 * Scrollable, next to core's Row, Stack and Grid.
 *
 * WordPress picks the variation that matches on the most attributes, so this one wins over Row, which
 * matches on the layout's type alone.
 */
registerBlockVariation( 'core/group', {
	name: 'gatherpress-scrollable',
	title: __( 'Scrollable', 'gatherpress' ),
	description: __( 'Arrange blocks in a row that scrolls sideways when they don\'t fit.', 'gatherpress' ),
	keywords: [ __( 'carousel', 'gatherpress' ), __( 'slider', 'gatherpress' ), __( 'row', 'gatherpress' ) ],
	attributes: { layout: SCROLLABLE_LAYOUT },
	isActive: [ 'layout.type', 'layout.flexWrap', 'layout.orientation', `layout.${ SCROLLABLE_KEY }` ],
	scope: [ 'block', 'inserter', 'transform' ],
	icon,
} );

/**
 * Gives a Scrollable Group its class in the editor, as `Group::render_scrollable()` does on the site.
 *
 * @since TBD
 */
const withScrollableClass = createHigherOrderComponent(
	( BlockListBlock ) => ( props ) =>
		'core/group' === props.name && isScrollableLayout( props.attributes?.layout ) ? (
			<BlockListBlock { ...props } className={ clsx( props.className, 'gatherpress--is-scrollable' ) } />
		) : (
			<BlockListBlock { ...props } />
		),
	'withScrollableClass',
);

addFilter( 'editor.BlockListBlock', 'gatherpress/scrollable-group', withScrollableClass );
