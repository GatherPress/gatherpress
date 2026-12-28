/**
 * The same value on every side, as the Padding control stores it.
 *
 * @since TBD
 *
 * @param {string} value The CSS length.
 *
 * @return {Object} The padding.
 */
const allSides = ( value ) => ( { top: value, right: value, bottom: value, left: value } );

/**
 * The attributes a button starts with, so its look is in the block's own settings, where it can be changed.
 *
 * Both come to 40 pixels round with the 24-pixel icon in them. The shadow is
 * in hex, since WordPress drops one written with `rgb()` from saved styles.
 *
 * @since TBD
 *
 * @param {string}  direction `previous` or `next`.
 * @param {boolean} isOverlay Whether it sits over the end of the row, in the Overlay style.
 *
 * @return {Object} The attributes.
 */
export const getAttributes = ( direction, isOverlay = false ) =>
	isOverlay
		? {
			direction,
			className: 'is-style-overlay',
			backgroundColor: 'base',
			textColor: 'contrast',
			style: {
				border: { radius: '50%' },
				shadow: '0 1px 4px #0000004d',
				spacing: { padding: allSides( '8px' ) },
			},
		}
		: {
			direction,
			style: {
				border: { radius: '50%', style: 'solid', width: '1px' },
				spacing: { padding: allSides( '7px' ) },
			},
		};

/**
 * The blocks a button starts with: a chevron that points its way.
 *
 * Locked in place, so the button isn't left blank by accident. The icon can still be changed.
 *
 * @since TBD
 *
 * @param {string} direction `previous` or `next`.
 *
 * @return {Array} The `InnerBlocks` template.
 */
export const getTemplate = ( direction ) => [
	[
		'core/icon',
		{
			icon: 'next' === direction ? 'core/chevron-right' : 'core/chevron-left',
			lock: { move: true, remove: true },
			style: { dimensions: { width: '24px' } },
		},
	],
];
