/**
 * WordPress dependencies
 */
import { _x } from '@wordpress/i18n';

/**
 * What an event shows before it opens for RSVPs: the sentence saying when it does.
 *
 * @since TBD
 *
 * @type {Array}
 */
const NOT_OPEN = [
	[
		'core/paragraph',
		{
			metadata: {
				name: _x(
					'Opening Message',
					'Block name displayed in the editor',
					'gatherpress',
				),
				bindings: {
					content: {
						source: 'gatherpress/rsvp-window',
						args: { key: 'opens_message' },
					},
				},
			},
		},
	],
];

export default NOT_OPEN;
