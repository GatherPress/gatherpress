/**
 * WordPress dependencies
 */
import { useSelect } from '@wordpress/data';

/**
 * A hex color or a keyword such as `transparent`.
 *
 * @since 0.37.3
 *
 * @type {RegExp}
 */
const SIMPLE_COLOR = /^(?:#[0-9a-f]{3,8}|[a-z]+)$/i;

/**
 * The start of a color function, such as `rgb(` or `var(`.
 *
 * @since 0.37.3
 *
 * @type {RegExp}
 */
const COLOR_FUNCTION =
	/^(?:rgba?|hsla?|hwb|lab|lch|oklab|oklch|color|color-mix|light-dark|var)\(/i;

/**
 * The characters a color function may hold. The whitespace is listed rather than
 * written as `\s`, which in JavaScript matches more characters than in PHP.
 *
 * @since 0.37.3
 *
 * @type {RegExp}
 */
const COLOR_FUNCTION_CHARACTERS = /^[\w \t\n\v\f\r.,%/+#()-]+$/;

/**
 * A `url()` inside a color function, such as a `var()` fallback. It is never a
 * color, so it is not let through.
 *
 * @since 0.37.3
 *
 * @type {RegExp}
 */
const URL_FUNCTION = /url\(/i;

/**
 * The block's default item padding, in pixels, for each side.
 *
 * @since 0.37.3
 *
 * @type {number}
 */
const DEFAULT_ITEM_PADDING = 8;

/**
 * Gets the text of a label or an item, which is saved as HTML.
 *
 * @since TBD
 *
 * @param {string} html The saved HTML.
 *
 * @return {string} The text.
 */
export function getPlainText( html ) {
	return new DOMParser().parseFromString( html ?? '', 'text/html' ).body.textContent.trim();
}

/**
 * Gets the border thickness of the open dropdown, in pixels, as the page does.
 *
 * @since TBD
 *
 * @param {*} thickness The saved setting.
 *
 * @return {number} The thickness, which is 1 unless one is set.
 */
export function getBorderThickness( thickness ) {
	return toPixels( thickness ?? 1 );
}

/**
 * Checks that a color function's parentheses are balanced and that the first
 * one opened is the last one closed.
 *
 * @since 0.37.3
 *
 * @param {string} value The color function.
 *
 * @return {boolean} Whether the parentheses close at the end and only there.
 */
function closesAtEnd( value ) {
	let depth = 0;

	for ( let index = 0; index < value.length; index++ ) {
		if ( '(' === value[ index ] ) {
			depth++;
		} else if ( ')' === value[ index ] ) {
			depth--;

			if ( 0 === depth ) {
				return index === value.length - 1;
			}
		}
	}

	return false;
}

/**
 * Gets a color setting, or a fallback when the value is not a color.
 *
 * The colors are printed into CSS, where a value could otherwise add declarations
 * or rules. So the whole value has to be a hex color, a keyword, or a color
 * function with balanced parentheses, the same rules the block's PHP uses.
 *
 * @since 0.37.3
 *
 * @param {*} value    The saved setting.
 * @param {*} fallback The value to use instead of a missing or invalid color.
 *
 * @return {*} The color, or the fallback.
 */
export function getColor( value, fallback ) {
	const isColor =
		'string' === typeof value &&
		( SIMPLE_COLOR.test( value ) ||
			( COLOR_FUNCTION.test( value ) &&
				COLOR_FUNCTION_CHARACTERS.test( value ) &&
				! URL_FUNCTION.test( value ) &&
				closesAtEnd( value ) ) );

	return isColor ? value : fallback;
}

/**
 * Gets the dropdown's ID, reduced to letters, digits, hyphens and underscores.
 *
 * It is used in CSS selectors as well as in the `id` and `aria-controls`
 * attributes, which all have to match.
 *
 * @since 0.37.3
 *
 * @param {*} dropdownId The saved ID.
 *
 * @return {string} The ID, or '' when there is none.
 */
export function getDropdownId( dropdownId ) {
	return 'string' === typeof dropdownId
		? dropdownId.replace( /[^A-Za-z0-9_-]/g, '' )
		: '';
}

/**
 * Gets a whole number of pixels from a saved number or text such as `8px`.
 *
 * Reads a number from the start of the text and drops the fraction, as PHP's
 * `intval()` does on the page, so `1e3` gives 1000 on both.
 *
 * @since 0.37.3
 *
 * @param {*} value The saved value.
 *
 * @return {number} The pixels, or 0 when the value is not a number.
 */
function toPixels( value ) {
	const isNumberOrText = 'number' === typeof value || 'string' === typeof value;
	const pixels = isNumberOrText ? Math.trunc( Number.parseFloat( value ) ) : 0;

	return Number.isFinite( pixels ) ? pixels : 0;
}

/**
 * Gets the item padding, in pixels, for each side.
 *
 * The same rules as the block's PHP: when the setting is not an object, every
 * side gets the default of 8, and a side that is missing or not a number gives 0.
 *
 * @since 0.37.3
 *
 * @param {*} itemPadding The saved setting.
 *
 * @return {Object} The padding for `top`, `right`, `bottom` and `left`.
 */
export function getItemPadding( itemPadding ) {
	const isObject = null !== itemPadding && 'object' === typeof itemPadding;
	const side = ( name ) =>
		isObject ? toPixels( itemPadding[ name ] ) : DEFAULT_ITEM_PADDING;

	return {
		top: side( 'top' ),
		right: side( 'right' ),
		bottom: side( 'bottom' ),
		left: side( 'left' ),
	};
}

/**
 * Builds the item styles the editor canvas prints in a `<style>` element.
 *
 * Every value goes through a check first, as on the page, so a saved setting
 * cannot add CSS rules or declarations to the editor.
 *
 * @since 0.37.3
 *
 * @param {Object} attributes The block's attributes.
 *
 * @return {string} The CSS.
 */
export function getDropdownStyles( attributes ) {
	const id = getDropdownId( attributes.dropdownId );
	const padding = getItemPadding( attributes.itemPadding );
	const dividerThickness = toPixels( attributes.itemDividerThickness ?? 1 );

	return `
		#${ id } .wp-block-gatherpress-dropdown-item {
			padding: ${ padding.top }px ${ padding.right }px ${ padding.bottom }px ${ padding.left }px;
			color: ${ getColor( attributes.itemTextColor, 'inherit' ) };
			background-color: ${ getColor( attributes.itemBgColor, 'transparent' ) };
		}

		#${ id } .wp-block-gatherpress-dropdown-item:hover {
			color: ${ getColor( attributes.itemHoverTextColor, 'inherit' ) };
			background-color: ${ getColor( attributes.itemHoverBgColor, 'transparent' ) };
		}

		#${ id } .wp-block-gatherpress-dropdown-item:not(:first-child) {
			border-top: ${ dividerThickness }px solid ${ getColor( attributes.itemDividerColor, 'transparent' ) };
		}
	`;
}

/**
 * Checks whether a dropdown needs a new ID: one that, once reduced to letters,
 * digits, hyphens and underscores, cannot start a CSS ID selector. That needs a
 * letter or an underscore first, after at most one hyphen, or two hyphens.
 *
 * @since 0.37.3
 *
 * @param {*} dropdownId The saved ID.
 *
 * @return {boolean} Whether to make a new ID.
 */
export function needsNewDropdownId( dropdownId ) {
	return ! /^(?:-?[A-Za-z_]|--)/.test( getDropdownId( dropdownId ) );
}

/**
 * Computes the attribute updates needed when a dropdown's "Default Selected Item"
 * is removed while "Select Mode" is enabled.
 *
 * When an item set as the default selection is deleted, `selectedIndex` is left
 * pointing at an item that no longer exists, which keeps the stale label on the
 * trigger. This resolves that state:
 *
 * - Select mode off, or the selection still points at a real item: no change.
 * - The selected item was removed but others remain: fall back to the first item.
 * - Every item removed: turn select mode off and reset the label, so the block
 *   behaves like a fresh, empty dropdown.
 *
 * @since 0.34.0
 *
 * @param {boolean} actAsSelect   Whether "Select Mode" is enabled.
 * @param {Array}   innerBlocks   The dropdown's inner item blocks.
 * @param {number}  selectedIndex The currently selected item index.
 * @param {string}  defaultLabel  Label to fall back to when all items are removed.
 *
 * @return {Object|null} Attribute updates to apply, or null when nothing changes.
 */
export function getSelectedItemReset(
	actAsSelect,
	innerBlocks,
	selectedIndex,
	defaultLabel,
) {
	// Only relevant while the dropdown is acting as a select.
	if ( ! actAsSelect ) {
		return null;
	}

	const itemCount = Array.isArray( innerBlocks ) ? innerBlocks.length : 0;

	// All items removed: behave like an empty dropdown and switch select mode off.
	if ( ! itemCount ) {
		return { actAsSelect: false, selectedIndex: 0, label: defaultLabel };
	}

	// Selected item removed but others remain: fall back to the first item.
	if ( 0 > selectedIndex || selectedIndex >= itemCount ) {
		return { selectedIndex: 0 };
	}

	// Selection still points at a valid item: nothing to do.
	return null;
}

/**
 * Custom hook to detect if a block or any of its children are currently selected.
 *
 * This hook is useful for UI components that need to show/hide based on whether
 * the block is in focus. For example, a dropdown that should auto-close when
 * clicking outside of it.
 *
 * @since 0.33.0
 *
 * @param {string} clientId The unique identifier for the block instance.
 *
 * @return {boolean} True if the block or any of its children are selected, false otherwise.
 */
export function useIsBlockOrDescendantSelected( clientId ) {
	return useSelect(
		( select ) => {
			const selectedBlockId =
				select( 'core/block-editor' ).getSelectedBlockClientId();

			// If no block is selected, this block is not selected.
			if ( ! selectedBlockId ) {
				return false;
			}

			// Check if selected block is this block itself.
			if ( selectedBlockId === clientId ) {
				return true;
			}

			// Check if selected block is a child of this block.
			const selectedBlockParents =
				select( 'core/block-editor' ).getBlockParents( selectedBlockId );

			return selectedBlockParents.includes( clientId );
		},
		[ clientId ],
	);
}
