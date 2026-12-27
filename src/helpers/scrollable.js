/**
 * The setting in a Group's `layout` that makes it scroll sideways.
 *
 * Kept in `layout`, so choosing another of core's Group variations, which replaces the layout, clears it.
 *
 * The same as `Group::LAYOUT_KEY` on the server.
 *
 * @since TBD
 *
 * @type {string}
 */
export const SCROLLABLE_KEY = 'gatherpressScrollable';

/**
 * The layout of a Scrollable Group: a Row that doesn't wrap, with the setting that makes it scroll.
 *
 * It names the orientation, though horizontal is the default, so one turned vertical shows as a Stack.
 *
 * @since TBD
 *
 * @type {Object}
 */
export const SCROLLABLE_LAYOUT = {
	type: 'flex',
	flexWrap: 'nowrap',
	orientation: 'horizontal',
	[ SCROLLABLE_KEY ]: true,
};

/**
 * Whether a Group with this layout scrolls sideways.
 *
 * One set to wrap or to stack its blocks has nothing to scroll.
 *
 * @since TBD
 *
 * @param {Object|undefined} layout The Group's `layout` attribute.
 *
 * @return {boolean} True when it scrolls.
 */
export const isScrollableLayout = ( layout ) =>
	true === layout?.[ SCROLLABLE_KEY ] &&
	'flex' === layout.type &&
	'nowrap' === layout.flexWrap &&
	'vertical' !== layout.orientation;
