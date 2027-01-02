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

use GatherPress\Core\Assets;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Utility;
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
	 * Default item padding, in pixels, for each side.
	 *
	 * @since 0.37.3
	 * @var int
	 */
	const DEFAULT_ITEM_PADDING = 8;

	/**
	 * Query arg that opens a dropdown when the page loads.
	 *
	 * Its value is the key of the dropdown to open, from `get_dropdown_key()`.
	 *
	 * @since TBD
	 * @var string
	 */
	const OPEN_QUERY_ARG = 'gatherpress_dropdown';

	/**
	 * Dropdowns given a key so far in this request, counted per post.
	 *
	 * @since TBD
	 * @var array<int, int>
	 */
	private array $render_counts = array();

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
		// After `apply_dropdown_attributes()` at 10, which marks every trigger as closed.
		add_filter( $render_block_hook, array( $this, 'open_dropdown_without_javascript' ), 11, 2 );
		add_filter( Assets::CONFIG_FILTER, array( $this, 'add_script_config' ) );
	}

	/**
	 * Send the query arg that opens a dropdown to JavaScript.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $data The values sent so far.
	 *
	 * @return array<string, mixed> The values, with this one.
	 */
	public function add_script_config( array $data ): array {
		$data['dropdownQueryArg'] = self::OPEN_QUERY_ARG;

		return $data;
	}

	/**
	 * Get a color setting, or its default when the value is not a color.
	 *
	 * The colors are printed into CSS, where escaping for HTML does not stop a
	 * value from adding declarations or rules. So the whole value has to be a hex
	 * color, a keyword, or a color function with balanced parentheses. Theme
	 * palettes can hold any of these.
	 *
	 * @since 0.37.3
	 *
	 * @param array<string, mixed> $attributes    The block's attributes.
	 * @param string               $name          The color attribute's name.
	 * @param string               $default_color The color to use instead of a missing or invalid one.
	 *
	 * @return string The color.
	 */
	private function get_color( array $attributes, string $name, string $default_color ): string {
		$color     = $attributes[ $name ] ?? '';
		$functions = 'rgba?|hsla?|hwb|lab|lch|oklab|oklch|color|color-mix|light-dark|var';
		$pattern   = '/^(?:#[0-9a-f]{3,8}|[a-z]+|(?:' . $functions . ')(\((?:[\w\s.,%\/+#-]|(?1))*+\)))$/iD';

		// A url() is never a color, though a var() fallback could hold one.
		$is_color = is_string( $color )
			&& 1 === preg_match( $pattern, $color )
			&& ! str_contains( strtolower( $color ), 'url(' );

		return $is_color ? $color : $default_color;
	}

	/**
	 * Get the dropdown's ID, reduced to letters, digits, hyphens and underscores.
	 *
	 * It is used in CSS selectors as well as in the `id` and `aria-controls`
	 * attributes, which all have to match.
	 *
	 * @since 0.37.3
	 *
	 * @param array<string, mixed> $attributes The block's attributes.
	 *
	 * @return string The ID, or '' when there is none.
	 */
	private function get_dropdown_id( array $attributes ): string {
		$dropdown_id = $attributes['dropdownId'] ?? '';

		return is_string( $dropdown_id ) ? (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $dropdown_id ) : '';
	}

	/**
	 * Get a whole number of pixels from a saved number or text such as `8px`.
	 *
	 * @since 0.37.3
	 *
	 * @param mixed $value The saved value.
	 *
	 * @return int The pixels, or 0 when the value is not a number or text.
	 */
	private function to_pixels( mixed $value ): int {
		return is_int( $value ) || is_float( $value ) || is_string( $value ) ? intval( $value ) : 0;
	}

	/**
	 * Get the item padding, in pixels, for each side.
	 *
	 * The setting is saved as an object with a value for each side. When it is
	 * missing or not an array, every side gets the block's default of 8. A side
	 * that is missing or not a number gives 0, which is what the editor shows.
	 *
	 * @since 0.37.3
	 *
	 * @param array<string, mixed> $attributes The block's attributes.
	 *
	 * @return array{top: int, right: int, bottom: int, left: int} The padding for each side.
	 */
	private function get_item_padding( array $attributes ): array {
		$item_padding = $attributes['itemPadding'] ?? null;
		$side         = fn( string $name ): int => is_array( $item_padding )
			? $this->to_pixels( $item_padding[ $name ] ?? 0 )
			: self::DEFAULT_ITEM_PADDING;

		return array(
			'top'    => $side( 'top' ),
			'right'  => $side( 'right' ),
			'bottom' => $side( 'bottom' ),
			'left'   => $side( 'left' ),
		);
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
		$dropdown_id            = $this->get_dropdown_id( $attributes );
		$open_on                = $attributes['openOn'] ?? 'click';
		$item_padding           = $this->get_item_padding( $attributes );
		$item_text_color        = $this->get_color( $attributes, 'itemTextColor', self::DEFAULT_COLOR_BLACK );
		$item_bg_color          = $this->get_color( $attributes, 'itemBgColor', self::DEFAULT_COLOR_WHITE );
		$item_hover_text_color  = $this->get_color( $attributes, 'itemHoverTextColor', self::DEFAULT_COLOR_BLACK );
		$item_hover_bg_color    = $this->get_color( $attributes, 'itemHoverBgColor', self::DEFAULT_COLOR_LIGHT_GRAY );
		$item_divider_color     = $this->get_color( $attributes, 'itemDividerColor', self::DEFAULT_COLOR_BLACK );
		$item_divider_thickness = $this->to_pixels( $attributes['itemDividerThickness'] ?? 1 );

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
			$item_padding['top'],
			$item_padding['right'],
			$item_padding['bottom'],
			$item_padding['left'],
			esc_attr( $item_text_color ),
			esc_attr( $item_bg_color ),
			esc_attr( $item_hover_text_color ),
			esc_attr( $item_hover_bg_color ),
			$item_divider_thickness,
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
		$label_color               = $this->get_color( $attributes, 'labelTextColor', self::DEFAULT_COLOR_BLACK );
		$dropdown_id               = $this->get_dropdown_id( $attributes );
		$dropdown_border_thickness = $attributes['dropdownBorderThickness'] ?? 1;
		$dropdown_border_color     = $this->get_color( $attributes, 'dropdownBorderColor', self::DEFAULT_COLOR_BLACK );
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

			$new_style     = sprintf( 'color: %s;', $label_color );
			$merged_styles = trim( $existing_styles . ' ' . $new_style );

			$tag->set_attribute( 'style', $merged_styles );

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

	/**
	 * Lets the dropdown open and close when JavaScript is unavailable.
	 *
	 * Without JavaScript, the trigger reloads the page with `OPEN_QUERY_ARG`
	 * set to this dropdown's key, and the menu renders already open. The
	 * trigger then reloads the page without it. Both URLs end in the
	 * trigger's id, so the page lands on it and gives it focus. Both drop a
	 * failed RSVP's error and a magic link's confirmation, so each shows once.
	 * `nofollow` asks crawlers not to load the page once more for each dropdown.
	 * With JavaScript, the click handler cancels the navigation.
	 *
	 * The items of a select need JavaScript, so opening one would not help. A
	 * trigger that already links somewhere keeps its link.
	 *
	 * @since TBD
	 *
	 * @param string               $block_content The dropdown's HTML.
	 * @param array<string, mixed> $block         The parsed block data.
	 *
	 * @return string The HTML, with the trigger able to navigate.
	 */
	public function open_dropdown_without_javascript( string $block_content, array $block ): string {
		$tag = new WP_HTML_Tag_Processor( $block_content );

		if (
			! empty( $block['attrs']['actAsSelect'] )
			|| ! Utility::is_page_request()
			|| ! $tag->next_tag( array( 'class_name' => 'wp-block-gatherpress-dropdown__trigger' ) )
			|| '#' !== $tag->get_attribute( 'href' )
		) {
			return $block_content;
		}

		$key     = $this->get_dropdown_key( $block );
		$is_open = Utility::get_http_input( INPUT_GET, self::OPEN_QUERY_ARG ) === $key;
		$anchor  = sprintf( 'gatherpress-dropdown-%s', $key );
		$url     = Utility::get_current_url(
			array( self::OPEN_QUERY_ARG, Rsvp::ERROR_QUERY_ARG, Rsvp::CONFIRMED_QUERY_ARG )
		);

		if ( ! $is_open ) {
			$url = add_query_arg( self::OPEN_QUERY_ARG, $key, $url );
		}

		$tag->set_attribute( 'id', $anchor );
		$tag->set_attribute( 'href', sprintf( '%s#%s', $url, $anchor ) );
		$tag->set_attribute( 'rel', 'nofollow' );

		if ( $is_open ) {
			$tag->set_attribute( 'aria-expanded', 'true' );
			$tag->set_attribute( 'data-wp-init', 'callbacks.takeOverOpenedDropdown' );
			$tag->next_tag( array( 'class_name' => 'wp-block-gatherpress-dropdown__menu' ) );
			$tag->add_class( 'gatherpress--is-visible' );
		}

		return $tag->get_updated_html();
	}

	/**
	 * Gets a key for a dropdown that stays the same across page loads.
	 *
	 * The key is the post being rendered and the dropdown's position among
	 * that post's dropdowns in this request, as for a modal manager. The
	 * saved `dropdownId` would not do: every event in a Query Loop shares it.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $block The parsed block data.
	 *
	 * @return string The key, such as `42-1`.
	 */
	private function get_dropdown_key( array $block ): string {
		$post_id = Setup::get_instance()->get_post_id( $block );

		$this->render_counts[ $post_id ] = ( $this->render_counts[ $post_id ] ?? 0 ) + 1;

		return sprintf( '%d-%d', $post_id, $this->render_counts[ $post_id ] );
	}
}
