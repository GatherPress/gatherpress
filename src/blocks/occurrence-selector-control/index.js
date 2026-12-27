/**
 * WordPress dependencies
 */
import { InnerBlocks } from '@wordpress/block-editor';
import { registerBlockType } from '@wordpress/blocks';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import metadata from './block.json';
import Edit from './edit';
import { getAttributes, getTemplate } from './template';
import './style.scss';

registerBlockType( metadata.name, {
	edit: Edit,
	save: () => <InnerBlocks.Content />,
	variations: [
		{
			name: 'previous',
			title: __( 'Previous Occurrences', 'gatherpress' ),
			icon: 'arrow-left-alt2',
			attributes: getAttributes( 'previous' ),
			innerBlocks: getTemplate( 'previous' ),
			isActive: [ 'direction' ],
			isDefault: true,
		},
		{
			name: 'next',
			title: __( 'Next Occurrences', 'gatherpress' ),
			icon: 'arrow-right-alt2',
			attributes: getAttributes( 'next' ),
			innerBlocks: getTemplate( 'next' ),
			isActive: [ 'direction' ],
		},
	],
} );
