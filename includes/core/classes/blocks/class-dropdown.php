<?php
/**
 * The "Dropdown" class handles the functionality of the Dropdown block,
 * ensuring proper behavior and rendering of individual dropdowns.
 *
 * This class is responsible for transforming block content to dynamically inject
 * styles and attributes specific to dropdown functionality.
 *
 * @package GatherPress\Core
 * @since 0.33.0
 */

namespace GatherPress\Core\Blocks;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Traits\Singleton;
use WP_HTML_Tag_Processor;

/**
 * Class responsible for managing the "Dropdown" block and its functionality,
 * including dynamic rendering adjustments.
 *
 * @since 0.33.0
 */
final class Dropdown {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * Constant representing the Block Name.
	 *
	 * @since 0.33.0
	 * @var string
	 */
	const BLOCK_NAME = 'gatherpress/dropdown';

	/**
	 * Default color for text and borders.
	 *
	 * @since 0.33.0
	 * @var string
	 */
	const DEFAULT_COLOR_BLACK = '#000000';

	/**
	 * Default background color.
	 *
	 * @since 0.33.0
	 * @var string
	 */
	const DEFAULT_COLOR_WHITE = '#FFFFFF';

	/**
	 * Default hover background color.
	 *
	 * @since 0.33.0
	 * @var string
	 */
	const DEFAULT_COLOR_LIGHT_GRAY = '#EEEEEE';

	/**
	 * Class constructor.
	 *
	 * This method initializes the object and sets up necessary hooks.
	 *
	 * @since 0.33.0
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Set up hooks for various purposes.
	 *
	 * This method adds hooks for different purposes as needed.
	 *
	 * @since 0.33.0
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		$render_block_hook = sprintf( 'render_block_%s', self::BLOCK_NAME );

		add_filter( $render_block_hook, array( $this, 'apply_dropdown_attributes' ), 10, 2 );
		add_filter( $render_block_hook, array( $this, 'apply_select_mode_attributes' ), 10, 2 );
		add_filter( $render_block_hook, array( $this, 'generate_block_styles' ), 10, 2 );
	}

	/**
	 * Generate and add inline styles for the dropdown block.
	 *
	 * This method generates the necessary styles for the dropdown block and appends
	 * them to the block content. Styles include padding, colors, and hover effects
	 * for dropdown items. Additionally, it handles `hover`-based dropdown behavior.
	 *
	 * @since 0.33.0
	 *
	 * @param string               $block_content The original block content.
	 * @param array<string, mixed> $block         The parsed block data containing block attributes.
	 *
	 * @return string The modified block content with inline styles.
	 */
	public function generate_block_styles( string $block_content, array $block ): string {
		$attributes             = $block['attrs'] ?? array();
		$dropdown_id            = $attributes['dropdownId'] ?? '';
		$open_on                = $attributes['openOn'] ?? 'click';
		$item_padding           = $attributes['itemPadding'] ?? array(
			'top'    => 8,
			'right'  => 8,
			'bottom' => 8,
			'left'   => 8,
		);
		$item_text_color        = $attributes['itemTextColor'] ?? self::DEFAULT_COLOR_BLACK;
		$item_bg_color          = $attributes['itemBgColor'] ?? self::DEFAULT_COLOR_WHITE;
		$item_hover_text_color  = $attributes['itemHoverTextColor'] ?? self::DEFAULT_COLOR_BLACK;
		$item_hover_bg_color    = $attributes['itemHoverBgColor'] ?? self::DEFAULT_COLOR_LIGHT_GRAY;
		$item_divider_color     = $attributes['itemDividerColor'] ?? self::DEFAULT_COLOR_BLACK;
		$item_divider_thickness = $attributes['itemDividerThickness'] ?? 1;

		// Generate styles.
		$styles = sprintf(
			'
				#%1$s .wp-block-gatherpress-dropdown-item a {
					padding: %2$dpx %3$dpx %4$dpx %5$dpx;
					color: %6$s;
					background-color: %7$s;
				}
				#%1$s .wp-block-gatherpress-dropdown-item a:hover {
					color: %8$s;
					background-color: %9$s;
				}
				#%1$s .wp-block-gatherpress-dropdown-item:not(:first-child) {
					border-top: %10$dpx solid %11$s;
				}
			',
			esc_attr( $dropdown_id ),
			intval( $item_padding['top'] ),
			intval( $item_padding['right'] ),
			intval( $item_padding['bottom'] ),
			intval( $item_padding['left'] ),
			esc_attr( $item_text_color ),
			esc_attr( $item_bg_color ),
			esc_attr( $item_hover_text_color ),
			esc_attr( $item_hover_bg_color ),
			intval( $item_divider_thickness ),
			esc_attr( $item_divider_color )
		);

		// Show the menu on hover, unless it was just closed. Keyboard users open it with Enter or Space,
		// as in click mode.
		if ( 'hover' === $open_on ) {
			$styles .= sprintf(
				'
					.%1$s:not(.gatherpress--hover-dismissed):hover #%2$s {
						display: block;
					}
				',
				esc_attr( wp_get_block_default_classname( $block['blockName'] ) ),
				esc_attr( $dropdown_id )
			);
		}

		// Add styles to block content.
		$block_content = sprintf(
			'<style>%s</style>%s',
			$styles,
			$block_content
		);

		return $block_content;
	}

	/**
	 * Adds attributes to dropdown block elements when "Select Mode" is enabled.
	 *
	 * This method modifies the block content to set `data-dropdown-mode="select"`
	 * and adds the `gatherpress--is-disabled` class to the selected dropdown item.
	 *
	 * @since 0.33.0
	 *
	 * @param string               $block_content The original block content.
	 * @param array<string, mixed> $block         The parsed block data.
	 *
	 * @return string The modified block content with select mode attributes.
	 */
	public function apply_select_mode_attributes( string $block_content, array $block ): string {
		$tag            = new WP_HTML_Tag_Processor( $block_content );
		$attributes     = $block['attrs'] ?? array();
		$act_as_select  = $attributes['actAsSelect'] ?? false;
		$selected_index = $attributes['selectedIndex'] ?? 0;

		if ( $tag->next_tag() && $act_as_select ) {
			$tag->set_attribute( 'data-dropdown-mode', 'select' );
			$tag->next_tag(
				array(
					'tag_name'   => 'div',
					'attributes' => array( 'class' => 'wp-block-gatherpress-dropdown__menu' ),
				)
			);

			// Reset to the parent container and iterate through child items.
			$item_index = 0;
			while ( $tag->next_tag(
				array(
					'tag_name'   => 'div',
					'attributes' => array( 'class' => 'wp-block-gatherpress-dropdown-item' ),
				)
			) ) {
				// When select, all links must act like buttons.
				$tag->next_tag( array( 'tag_name' => 'a' ) );

				$tag->set_attribute( 'href', '#' );
				$tag->set_attribute( 'data-wp-interactive', 'gatherpress' );
				$tag->set_attribute( 'data-wp-on--click', 'actions.linkHandler' );
				$tag->set_attribute( 'tabindex', '0' );
				$tag->set_attribute( 'role', 'button' );

				// Check if the current item's index matches $select_index.
				if ( $item_index === (int) $selected_index ) {
					$existing_class = $tag->get_attribute( 'class' );
					$new_class      = $existing_class
						? $existing_class . ' gatherpress--is-disabled'
						: 'gatherpress--is-disabled';

					$tag->set_attribute( 'class', $new_class );
					$tag->set_attribute( 'tabindex', '-1' );
					$tag->set_attribute( 'aria-disabled', 'true' );

					break; // Exit the loop once the desired item is found.
				}

				++$item_index;
			}

			$block_content = $tag->get_updated_html();
		}

		return $block_content;
	}

	/**
	 * Modifies the dropdown block's attributes for interactivity.
	 *
	 * Dynamically updates the dropdown block's rendered content to include necessary
	 * attributes for improved functionality and interactivity.
	 *
	 * @since 0.33.0
	 *
	 * @param string               $block_content The HTML content of the block.
	 * @param array<string, mixed> $block         The parsed block data.
	 *
	 * @return string The modified block content with updated attributes.
	 */
	public function apply_dropdown_attributes( string $block_content, array $block ): string {
		$tag                       = new WP_HTML_Tag_Processor( $block_content );
		$attributes                = $block['attrs'] ?? array();
		$open_on                   = $attributes['openOn'] ?? 'click';
		$label_color               = $attributes['labelTextColor'] ?? self::DEFAULT_COLOR_BLACK;
		$dropdown_id               = $attributes['dropdownId'] ?? '';
		$dropdown_border_thickness = $attributes['dropdownBorderThickness'] ?? 1;
		$dropdown_border_color     = $attributes['dropdownBorderColor'] ?? self::DEFAULT_COLOR_BLACK;
		$dropdown_border_radius    = $attributes['dropdownBorderRadius'] ?? 8;
		$dropdown_z_index          = $attributes['dropdownZIndex'] ?? 1001;
		$dropdown_width            = $attributes['dropdownWidth'] ?? 240;

		// Hover shows the menu, so the trigger's expanded state follows the pointer.
		if ( 'hover' === $open_on && $tag->next_tag() ) {
			$tag->set_attribute( 'data-wp-interactive', 'gatherpress' );
			$tag->set_attribute( 'data-wp-on--mouseenter', 'actions.syncHoverExpanded' );
			$tag->set_attribute( 'data-wp-on--mouseleave', 'actions.syncHoverExpanded' );
		}

		if (
			$tag->next_tag(
				array(
					'tag_name'   => 'a',
					'attributes' => array(
						'class' => 'wp-block-gatherpress-dropdown__trigger',
					),
				),
			)
		) {
			$tag->set_attribute( 'data-wp-interactive', 'gatherpress' );
			$tag->set_attribute( 'role', 'button' );
			$tag->set_attribute( 'aria-controls', $dropdown_id );
			$tag->set_attribute( 'aria-expanded', 'false' );
			$tag->set_attribute( 'tabindex', '0' );
			$tag->set_attribute( 'data-wp-on--click', 'actions.toggleDropdown' );
			// The trigger is an anchor announced as a button; anchors only
			// activate on Enter, so Space must be wired up explicitly to
			// honor the ARIA button pattern.
			$tag->set_attribute( 'data-wp-on--keydown', 'actions.activateOnSpace' );

			if ( 'hover' === $open_on ) {
				// Escape hides a menu shown by hover, so it can be dismissed without moving the pointer.
				$tag->set_attribute( 'data-wp-on-document--keydown', 'actions.dismissHoverOnEscape' );
			}

			$existing_styles = $tag->get_attribute( 'style' );

			if ( ! empty( $label_color ) ) {
				$new_style     = sprintf( 'color: %s;', $label_color );
				$merged_styles = trim( $existing_styles . ' ' . $new_style );

				$tag->set_attribute( 'style', $merged_styles );
			}

			$block_content = $tag->get_updated_html();
		}

		if (
			$tag->next_tag(
				array(
					'tag_name'   => 'div',
					'attributes' => array(
						'class' => 'wp-block-gatherpress-dropdown__menu',
					),
				)
			)
		) {
			// No landmark role: the panel is a disclosure panel the trigger
			// points to with `aria-controls`. An unnamed `region` is no
			// landmark at all, and a named one would add a landmark for each
			// short list of links.
			$tag->set_attribute( 'id', $dropdown_id );

			$existing_styles = $tag->get_attribute( 'style' );
			$new_styles      = array(
				sprintf(
					'border: %dpx solid %s;',
					intval( $dropdown_border_thickness ),
					esc_attr( $dropdown_border_color )
				),
				sprintf(
					'border-radius: %dpx;',
					intval( $dropdown_border_radius )
				),
				sprintf(
					'z-index: %d;',
					intval( $dropdown_z_index )
				),
				sprintf(
					'width: %dpx;',
					intval( $dropdown_width )
				),
			);

			$merged_styles = trim( $existing_styles . ' ' . implode( ' ', $new_styles ) );

			$tag->set_attribute( 'style', $merged_styles );

			$block_content = $tag->get_updated_html();
		}

		return $block_content;
	}
}
