<?php
/**
 * Renders the Occurrence Selector Control block.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Blocks;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

/**
 * Class Occurrence_Selector_Control.
 *
 * A Previous or Next button that scrolls the Scrollable Group of its Occurrence Selector.
 *
 * @since TBD
 */
final class Occurrence_Selector_Control {

	/**
	 * Render the button.
	 *
	 * Hidden until the view script finds a Scrollable Group whose blocks don't fit, since it does nothing otherwise.
	 * At an end, it is off through `aria-disabled`, as `disabled` would drop the focus of someone pressing it.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $attributes The block's attributes.
	 * @param string               $content    The rendered inner blocks, its icon.
	 *
	 * @return string The markup.
	 */
	public static function render( array $attributes, string $content ): string {
		$is_next   = 'next' === ( $attributes['direction'] ?? '' );
		$direction = $is_next ? 'Next' : 'Previous';
		$label     = $is_next
			? __( 'Next occurrences', 'gatherpress' )
			: __( 'Previous occurrences', 'gatherpress' );

		return sprintf(
			'<button type="button" %1$s aria-label="%2$s" data-wp-on--click="actions.scrollOccurrences%3$s"'
			. ' data-wp-bind--aria-disabled="!context.canScroll%3$s" data-wp-bind--hidden="!context.isScrollable"'
			. ' aria-disabled="true" hidden>%4$s</button>',
			get_block_wrapper_attributes(
				array( 'class' => $is_next ? 'gatherpress--is-next' : 'gatherpress--is-previous' )
			),
			esc_attr( $label ),
			$direction,
			$content
		);
	}
}
