/**
 * WordPress dependencies
 */
import { registerBlockType } from '@wordpress/blocks';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import metadata from './block.json';
import Edit from './edit';
import './style.scss';

registerBlockType( metadata.name, {
	edit: Edit,
	variations: [
		{
			name: 'previous',
			title: __( 'Previous Occurrences', 'gatherpress' ),
			icon: 'arrow-left-alt2',
			attributes: { direction: 'previous' },
			isActive: [ 'direction' ],
			isDefault: true,
		},
		{
			name: 'next',
			title: __( 'Next Occurrences', 'gatherpress' ),
			icon: 'arrow-right-alt2',
			attributes: { direction: 'next' },
			isActive: [ 'direction' ],
		},
	],
} );
